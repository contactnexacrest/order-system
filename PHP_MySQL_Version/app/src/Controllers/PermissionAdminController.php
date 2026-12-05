<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Helpers\Flash;
use App\Helpers\Input;
use App\Helpers\View;
use App\Repositories\AuditLogRepository;
use App\Repositories\LookupRepository;
use App\Repositories\PermissionRepository;
use App\Repositories\RoleRepository;
use App\Repositories\UserRepository;
use App\Services\AuthService;

/**
 * The Roles & Permissions screen. Covers: the per-user grant-only
 * permission override (original scope — see PermissionRepository::
 * grantOverride()/removeGrantOverride(), which only ever ADD an extra
 * permission, never take one away), full role CRUD (create/rename/delete
 * a role — delete blocked for the system role and for any role still
 * assigned to a user), full permission CRUD (create/rename/delete a
 * permission definition — delete blocked for a system permission, i.e.
 * one of the ~25 keys the app's own routes check by string literal, and
 * for any permission still granted to a role or user), and editing which
 * permissions a role has (role_permissions) — previously the matrix was
 * read-only by design; that's the actual gap this closes.
 */
final class PermissionAdminController
{
    private const MIN_REASON_LENGTH = 10;
    private const PERMISSION_KEY_PATTERN = '/^[a-z][a-z0-9_]*$/';

    public function index(array $params): void
    {
        View::render('permission_admin/index', [
            'roleMatrix' => PermissionRepository::roleMatrix(),
            'allPermissions' => PermissionRepository::all(),
            'allUsers' => UserRepository::listAllForAdmin(),
            'roles' => LookupRepository::roles(),
            'overrides' => PermissionRepository::activeGrantOverrides(),
            'minReasonLength' => self::MIN_REASON_LENGTH,
            // App redesign (5 Dec 2026, mockup a11): "Who can do what" can show one role's column (?matrix_role=<role name>).
            'matrixRole' => is_string($_GET['matrix_role'] ?? null) ? trim($_GET['matrix_role']) : '',
        ], 'layout/base');
    }

    public function grantOverride(array $params): void
    {
        $user = AuthService::currentUser();
        $userId = (int) ($_POST['user_id'] ?? 0);
        $permissionId = (int) ($_POST['permission_id'] ?? 0);
        $reason = trim((string) ($_POST['reason'] ?? ''));

        if ($userId <= 0 || $permissionId <= 0) {
            Flash::set('error', 'Pick a user and a permission.');
            header('Location: /admin/permissions#perm-extras');
            return;
        }
        if (mb_strlen($reason) < self::MIN_REASON_LENGTH) {
            Flash::set('error', 'Reason must be at least ' . self::MIN_REASON_LENGTH . ' characters — describe why this extra permission is needed.');
            header('Location: /admin/permissions#perm-extras');
            return;
        }

        // Owner decision D-214: a personal exception may carry an end date ("Until"); from the day after, it no longer applies.
        $expiresAt = trim((string) ($_POST['expires_at'] ?? '')) ?: null;
        if ($expiresAt !== null && (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $expiresAt, $m) !== 1 || !checkdate((int) $m[2], (int) $m[3], (int) $m[1]) || $expiresAt < date('Y-m-d'))) {
            Flash::set('error', 'The "Until" date must be today or later (or leave it empty for no end date).');
            header('Location: /admin/permissions#perm-extras');
            return;
        }

        // Owner decision 1 Nov 2026 (A-8): no personal exception for yourself, and none you do not hold.
        $permission = PermissionRepository::find($permissionId);
        if ($permission === null) {
            Flash::set('error', 'Pick a user and a permission.');
            header('Location: /admin/permissions#perm-extras');
            return;
        }
        if ($userId === (int) $user['id'] && !\App\Services\GrantGuard::isSuperAdmin($user)) {
            Flash::set('error', 'You cannot give yourself an extra permission. Ask another administrator.');
            header('Location: /admin/permissions#perm-extras');
            return;
        }
        if (\App\Services\GrantGuard::firstNotHeld($user, [(string) $permission['permission_key']]) !== null) {
            Flash::set('error', \App\Services\GrantGuard::notHeldMessage((string) $permission['permission_key']));
            header('Location: /admin/permissions#perm-extras');
            return;
        }

        $id = PermissionRepository::grantOverride($userId, $permissionId, (int) $user['id'], $reason, $expiresAt);
        AuditLogRepository::log((int) $user['id'], 'USER_PERMISSION_GRANTED', 'user_permissions', $id, 'permission_id', null, (string) $permissionId . ($expiresAt !== null ? " until {$expiresAt}" : ''), $reason);
        Flash::set('success', 'Extra permission granted.');
        header('Location: /admin/permissions#perm-extras');
    }

    public function removeOverride(array $params): void
    {
        $user = AuthService::currentUser();
        $id = (int) ($params['id'] ?? 0);
        if (\App\Helpers\RecordCheck::missing('user_permissions', $id, '/admin/permissions', 'extra permission')) {
            return;
        }
        // The affected user's own id is only readable off this row before
        // it's deleted — captured into the audit row (entity_id is this
        // grant row's own id, which no longer resolves once it's gone).
        $override = PermissionRepository::findOverride($id);
        PermissionRepository::removeGrantOverride($id);
        AuditLogRepository::log((int) $user['id'], 'USER_PERMISSION_REVOKED', 'user_permissions', $id, 'user_id', $override !== null ? (string) $override['user_id'] : null, null);
        Flash::set('success', 'Extra permission removed.');
        header('Location: /admin/permissions#perm-extras');
    }

    // --- Role CRUD ---

    public function roleCreate(array $params): void
    {
        $user = AuthService::currentUser();
        $name = Input::scalarString($_POST['name'] ?? '');
        $description = trim((string) ($_POST['description'] ?? '')) ?: null;

        if ($name === '') {
            Flash::set('error', 'Role name is required.');
            header('Location: /admin/permissions');
            return;
        }
        if (RoleRepository::findByName($name)) {
            Flash::set('error', "A role named \"{$name}\" already exists.");
            header('Location: /admin/permissions');
            return;
        }

        $id = RoleRepository::create($name, $description);
        AuditLogRepository::log((int) $user['id'], 'ROLE_CREATED', 'roles', $id, 'name', null, $name);
        Flash::set('success', "Role \"{$name}\" created — give it permissions from the matrix below, then assign it to users from Users.");
        header('Location: /admin/permissions');
    }

    public function roleEditForm(array $params): void
    {
        $roleId = (int) $params['id'];
        $role = RoleRepository::find($roleId);
        if (!$role) {
            Flash::set('error', 'Role not found.');
            header('Location: /admin/permissions');
            return;
        }
        View::render('permission_admin/role_edit', ['role' => $role], 'layout/base');
    }

    public function roleUpdate(array $params): void
    {
        $user = AuthService::currentUser();
        $roleId = (int) $params['id'];
        $role = RoleRepository::find($roleId);
        if (!$role) {
            Flash::set('error', 'Role not found.');
            header('Location: /admin/permissions');
            return;
        }

        $name = Input::scalarString($_POST['name'] ?? '');
        $description = trim((string) ($_POST['description'] ?? '')) ?: null;
        if ($name === '') {
            Flash::set('error', 'Role name is required.');
            header("Location: /admin/roles/{$roleId}/edit");
            return;
        }
        $existing = RoleRepository::findByName($name);
        if ($existing && (int) $existing['id'] !== $roleId) {
            Flash::set('error', "A role named \"{$name}\" already exists.");
            header("Location: /admin/roles/{$roleId}/edit");
            return;
        }

        RoleRepository::update($roleId, $name, $description);
        if ($name !== $role['name']) {
            AuditLogRepository::log((int) $user['id'], 'ROLE_UPDATED', 'roles', $roleId, 'name', $role['name'], $name);
        }
        Flash::set('success', "Role \"{$name}\" updated.");
        header('Location: /admin/permissions');
    }

    public function roleDelete(array $params): void
    {
        $user = AuthService::currentUser();
        $roleId = (int) $params['id'];
        $role = RoleRepository::find($roleId);
        if (!$role) {
            Flash::set('error', 'Role not found.');
            header('Location: /admin/permissions');
            return;
        }
        if ((int) $role['is_system_role'] === 1) {
            Flash::set('error', "\"{$role['name']}\" is a system role and can never be deleted.");
            header('Location: /admin/permissions');
            return;
        }
        $usersOnRole = RoleRepository::userCount($roleId);
        if ($usersOnRole > 0) {
            Flash::set('error', "Can't delete \"{$role['name']}\" — {$usersOnRole} user(s) still have this role. Reassign them first (Users → Edit).");
            header('Location: /admin/permissions');
            return;
        }

        RoleRepository::delete($roleId);
        AuditLogRepository::log((int) $user['id'], 'ROLE_DELETED', 'roles', $roleId, 'name', $role['name'], null);
        Flash::set('success', "Role \"{$role['name']}\" deleted.");
        header('Location: /admin/permissions');
    }

    // --- Edit which permissions a role has (the matrix, made editable) ---

    public function rolePermissionsForm(array $params): void
    {
        $roleId = (int) $params['id'];
        $role = RoleRepository::find($roleId);
        if (!$role) {
            Flash::set('error', 'Role not found.');
            header('Location: /admin/permissions');
            return;
        }
        View::render('permission_admin/role_permissions', [
            'role' => $role,
            'allPermissions' => PermissionRepository::all(),
            'enabledIds' => PermissionRepository::enabledForRole($roleId),
        ], 'layout/base');
    }

    public function rolePermissionsUpdate(array $params): void
    {
        $user = AuthService::currentUser();
        $roleId = (int) $params['id'];
        $role = RoleRepository::find($roleId);
        if (!$role) {
            Flash::set('error', 'Role not found.');
            header('Location: /admin/permissions');
            return;
        }
        $permissionIds = array_values(array_filter(array_map(
            static fn($v): int => (int) $v,
            (array) ($_POST['permission_ids'] ?? [])
        ), static fn(int $v): bool => $v > 0));

        // External QA report L-37: saving with nothing ticked used to
        // silently strip EVERY permission from the role — including the
        // system Admin role itself — with no confirmation, no reason, and
        // no record of what was actually removed (the audit entry only
        // ever logged the new COUNT, never which permissions changed).
        // A role that genuinely shouldn't exist anymore has its own
        // protected delete flow (roleDelete(), blocked for system roles
        // and any role still assigned to a user) — this form is for
        // adjusting a role's grants, never for emptying it out.
        if (empty($permissionIds)) {
            Flash::set('error', "Refused: that would remove every permission from \"{$role['name']}\", including its own ability to log in and work. Select at least one permission, or delete the role instead (Admin \u{2192} Roles) if it should no longer exist.");
            header("Location: /admin/roles/{$roleId}/permissions");
            return;
        }

        $permissionKeysById = array_column(PermissionRepository::all(), 'permission_key', 'id');
        $keysFor = static function (array $ids) use ($permissionKeysById): string {
            $keys = array_values(array_intersect_key($permissionKeysById, array_flip($ids)));
            sort($keys);
            return implode(', ', $keys);
        };
        $beforeIds = PermissionRepository::enabledForRole($roleId);
        $beforeKeys = $keysFor($beforeIds);
        $afterKeys = $keysFor($permissionIds);

        // Owner decision 1 Nov 2026 (A-8): nobody edits the permissions of a role they work under,
        // and nobody adds a permission they do not hold themselves (removing one is always allowed).
        if (in_array($roleId, \App\Services\GrantGuard::ownRoleIds($user), true) && !\App\Services\GrantGuard::isSuperAdmin($user)) {
            Flash::set('error', "You cannot change the permissions of \"{$role['name']}\": it is a role you work under. Ask another administrator.");
            header("Location: /admin/roles/{$roleId}/permissions");
            return;
        }
        $added = array_values(array_intersect_key($permissionKeysById, array_flip(array_diff($permissionIds, $beforeIds))));
        $missing = \App\Services\GrantGuard::firstNotHeld($user, $added);
        if ($missing !== null) {
            Flash::set('error', \App\Services\GrantGuard::notHeldMessage($missing) . ' Nothing was changed.');
            header("Location: /admin/roles/{$roleId}/permissions");
            return;
        }

        PermissionRepository::setForRole($roleId, $permissionIds);
        AuditLogRepository::log((int) $user['id'], 'ROLE_PERMISSIONS_UPDATED', 'roles', $roleId, 'permissions', $beforeKeys, $afterKeys);
        Flash::set('success', "Permissions updated for \"{$role['name']}\".");
        header('Location: /admin/permissions');
    }

    // --- Permission definition CRUD ---

    public function permissionCreate(array $params): void
    {
        $user = AuthService::currentUser();
        $permissionKey = strtolower(trim((string) ($_POST['permission_key'] ?? '')));
        $name = Input::scalarString($_POST['name'] ?? '');
        $description = trim((string) ($_POST['description'] ?? '')) ?: null;
        $category = trim((string) ($_POST['category'] ?? '')) ?: null;

        if ($permissionKey === '' || $name === '') {
            Flash::set('error', 'Permission key and name are required.');
            header('Location: /admin/permissions#perm-definitions');
            return;
        }
        if (!preg_match(self::PERMISSION_KEY_PATTERN, $permissionKey)) {
            Flash::set('error', 'Permission key must be lowercase letters, digits, and underscores only, starting with a letter (e.g. "manage_widgets").');
            header('Location: /admin/permissions#perm-definitions');
            return;
        }
        if (PermissionRepository::findByKey($permissionKey)) {
            Flash::set('error', "A permission with the key \"{$permissionKey}\" already exists.");
            header('Location: /admin/permissions#perm-definitions');
            return;
        }

        $id = PermissionRepository::create($permissionKey, $name, $description, $category);
        AuditLogRepository::log((int) $user['id'], 'PERMISSION_CREATED', 'permissions', $id, 'permission_key', null, $permissionKey);
        Flash::set('success', "Permission \"{$name}\" created. It won't do anything until a developer adds a check for \"{$permissionKey}\" in code — grant it to a role from the matrix below in the meantime.");
        header('Location: /admin/permissions#perm-definitions');
    }

    public function permissionEditForm(array $params): void
    {
        $permissionId = (int) $params['id'];
        $permission = PermissionRepository::find($permissionId);
        if (!$permission) {
            Flash::set('error', 'Permission not found.');
            header('Location: /admin/permissions#perm-definitions');
            return;
        }
        View::render('permission_admin/permission_edit', ['permission' => $permission], 'layout/base');
    }

    public function permissionUpdate(array $params): void
    {
        $user = AuthService::currentUser();
        $permissionId = (int) $params['id'];
        $permission = PermissionRepository::find($permissionId);
        if (!$permission) {
            Flash::set('error', 'Permission not found.');
            header('Location: /admin/permissions#perm-definitions');
            return;
        }

        $name = Input::scalarString($_POST['name'] ?? '');
        $description = trim((string) ($_POST['description'] ?? '')) ?: null;
        $category = trim((string) ($_POST['category'] ?? '')) ?: null;
        if ($name === '') {
            Flash::set('error', 'Permission name is required.');
            header("Location: /admin/permission-definitions/{$permissionId}/edit");
            return;
        }

        PermissionRepository::update($permissionId, $name, $description, $category);
        if ($name !== $permission['name']) {
            AuditLogRepository::log((int) $user['id'], 'PERMISSION_UPDATED', 'permissions', $permissionId, 'name', $permission['name'], $name);
        }
        Flash::set('success', "Permission \"{$name}\" updated.");
        header('Location: /admin/permissions#perm-definitions');
    }

    public function permissionDelete(array $params): void
    {
        $user = AuthService::currentUser();
        $permissionId = (int) $params['id'];
        $permission = PermissionRepository::find($permissionId);
        if (!$permission) {
            Flash::set('error', 'Permission not found.');
            header('Location: /admin/permissions#perm-definitions');
            return;
        }
        if ((int) $permission['is_system_permission'] === 1) {
            Flash::set('error', "\"{$permission['name']}\" is a system permission the application code depends on and can never be deleted.");
            header('Location: /admin/permissions#perm-definitions');
            return;
        }
        $usage = PermissionRepository::usageCount($permissionId);
        if ($usage > 0) {
            Flash::set('error', "Can't delete \"{$permission['name']}\" — it's still granted to {$usage} role/user override(s). Remove those grants first.");
            header('Location: /admin/permissions#perm-definitions');
            return;
        }

        PermissionRepository::deletePermission($permissionId);
        AuditLogRepository::log((int) $user['id'], 'PERMISSION_DELETED', 'permissions', $permissionId, 'permission_key', $permission['permission_key'], null);
        Flash::set('success', "Permission \"{$permission['name']}\" deleted.");
        header('Location: /admin/permissions#perm-definitions');
    }
}
