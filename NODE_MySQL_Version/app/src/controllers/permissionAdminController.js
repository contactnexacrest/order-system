'use strict';

const { todayIst } = require('../helpers/dbDateTime');

const flash = require('../helpers/flash');
const recordCheck = require('../helpers/recordCheck');
const { scalarString } = require('../helpers/input');
const auditLogRepository = require('../repositories/auditLogRepository');
const permissionRepository = require('../repositories/permissionRepository');
const grantGuard = require('../services/grantGuard');
const roleRepository = require('../repositories/roleRepository');
const userRepository = require('../repositories/userRepository');
const lookupRepository = require('../repositories/lookupRepository');

/**
 * Admin\PermissionAdminController — the Roles & Permissions screen.
 * Covers: the per-user grant-only permission override (original scope),
 * full role CRUD (create/rename/delete a role — delete blocked for the
 * system role and for any role still assigned to a user), full permission
 * CRUD (create/rename/delete a permission definition — delete blocked for
 * a system permission, i.e. one of the ~25 keys the app's own routes
 * check by string literal, and for any permission still granted to a
 * role or user), and editing which permissions a role has (role_permissions)
 * — previously the matrix was read-only by design; that's the actual gap
 * this closes.
 */

const MIN_REASON_LENGTH = 10;
const PERMISSION_KEY_PATTERN = /^[a-z][a-z0-9_]*$/;

async function index(req, res) {
  const [roleMatrix, allPermissions, allUsers, roles, overrides] = await Promise.all([
    permissionRepository.roleMatrix(),
    permissionRepository.all(),
    userRepository.listAllForAdmin(),
    lookupRepository.roles(),
    permissionRepository.activeGrantOverrides(),
  ]);
  res.renderView('permission_admin/index', {
    roleMatrix, allPermissions, allUsers, roles, overrides, minReasonLength: MIN_REASON_LENGTH, today: todayIst(),
    // App redesign (5 Dec 2026, mockup a11): "Who can do what" can show one role's column (?matrix_role=<role name>).
    matrixRole: typeof req.query.matrix_role === 'string' ? req.query.matrix_role.trim() : '',
  }, 'layout/base');
}

/** 'YYYY-MM-DD' that is a real calendar date. */
function isRealDate(value) {
  const m = /^(\d{4})-(\d{2})-(\d{2})$/.exec(value);
  if (!m) return false;
  const d = new Date(Date.UTC(Number(m[1]), Number(m[2]) - 1, Number(m[3])));
  return d.getUTCFullYear() === Number(m[1]) && d.getUTCMonth() === Number(m[2]) - 1 && d.getUTCDate() === Number(m[3]);
}

async function grantOverride(req, res) {
  const user = req.user;
  const userId = parseInt(req.body.user_id, 10) || 0;
  const permissionId = parseInt(req.body.permission_id, 10) || 0;
  const reason = String(req.body.reason || '').trim();

  if (userId <= 0 || permissionId <= 0) {
    flash.set(req, 'error', 'Pick a user and a permission.');
    res.redirect('/admin/permissions#perm-extras');
    return;
  }
  if (reason.length < MIN_REASON_LENGTH) {
    flash.set(req, 'error', `Reason must be at least ${MIN_REASON_LENGTH} characters — describe why this extra permission is needed.`);
    res.redirect('/admin/permissions#perm-extras');
    return;
  }

  // Owner decision D-214: a personal exception may carry an end date ("Until"); from the day after, it no longer applies.
  const expiresAt = String((req.body && req.body.expires_at) || '').trim() || null;
  if (expiresAt !== null && (!isRealDate(expiresAt) || expiresAt < todayIst())) {
    flash.set(req, 'error', 'The "Until" date must be today or later (or leave it empty for no end date).');
    res.redirect('/admin/permissions#perm-extras');
    return;
  }

  // Owner decision 1 Nov 2026 (A-8): no personal exception for yourself, and none you do not hold.
  const permission = await permissionRepository.find(permissionId);
  if (!permission) {
    flash.set(req, 'error', 'Pick a user and a permission.');
    res.redirect('/admin/permissions#perm-extras');
    return;
  }
  if (userId === Number(user.id) && !req.isSuperAdmin) {
    flash.set(req, 'error', 'You cannot give yourself an extra permission. Ask another administrator.');
    res.redirect('/admin/permissions#perm-extras');
    return;
  }
  if (grantGuard.firstNotHeld(req, [permission.permission_key]) !== null) {
    flash.set(req, 'error', await grantGuard.notHeldMessage(permission.permission_key));
    res.redirect('/admin/permissions#perm-extras');
    return;
  }

  const id = await permissionRepository.grantOverride(userId, permissionId, user.id, reason, expiresAt);
  await auditLogRepository.log(user.id, 'USER_PERMISSION_GRANTED', 'user_permissions', id, 'permission_id', null, String(permissionId) + (expiresAt !== null ? ` until ${expiresAt}` : ''), reason);
  flash.set(req, 'success', 'Extra permission granted.');
  res.redirect('/admin/permissions#perm-extras');
}

async function removeOverride(req, res) {
  const user = req.user;
  const id = parseInt(req.params.id, 10) || 0;
  if (await recordCheck.missing(req, res, 'user_permissions', id, '/admin/permissions', 'extra permission')) return;
  // The affected user's own id is only readable off this row before it's
  // deleted — captured into the audit row (entity_id is this grant row's
  // own id, which no longer resolves once it's gone).
  const override = await permissionRepository.findOverride(id);
  await permissionRepository.removeGrantOverride(id);
  await auditLogRepository.log(user.id, 'USER_PERMISSION_REVOKED', 'user_permissions', id, 'user_id', override ? String(override.user_id) : null, null);
  flash.set(req, 'success', 'Extra permission removed.');
  res.redirect('/admin/permissions');
}

// --- Role CRUD ---

async function roleCreate(req, res) {
  const user = req.user;
  const name = scalarString(req.body.name);
  const description = String(req.body.description || '').trim() || null;

  if (name === '') {
    flash.set(req, 'error', 'Role name is required.');
    res.redirect('/admin/permissions');
    return;
  }
  if (await roleRepository.findByName(name)) {
    flash.set(req, 'error', `A role named "${name}" already exists.`);
    res.redirect('/admin/permissions');
    return;
  }

  const id = await roleRepository.create(name, description);
  await auditLogRepository.log(user.id, 'ROLE_CREATED', 'roles', id, 'name', null, name);
  flash.set(req, 'success', `Role "${name}" created — give it permissions from the matrix below, then assign it to users from Users.`);
  res.redirect('/admin/permissions');
}

async function roleEditForm(req, res) {
  const roleId = parseInt(req.params.id, 10);
  const role = await roleRepository.find(roleId);
  if (!role) {
    flash.set(req, 'error', 'Role not found.');
    res.redirect('/admin/permissions');
    return;
  }
  res.renderView('permission_admin/role_edit', { role }, 'layout/base');
}

async function roleUpdate(req, res) {
  const user = req.user;
  const roleId = parseInt(req.params.id, 10);
  const role = await roleRepository.find(roleId);
  if (!role) {
    flash.set(req, 'error', 'Role not found.');
    res.redirect('/admin/permissions');
    return;
  }

  const name = scalarString(req.body.name);
  const description = String(req.body.description || '').trim() || null;
  if (name === '') {
    flash.set(req, 'error', 'Role name is required.');
    res.redirect(`/admin/roles/${roleId}/edit`);
    return;
  }
  const existing = await roleRepository.findByName(name);
  if (existing && existing.id !== roleId) {
    flash.set(req, 'error', `A role named "${name}" already exists.`);
    res.redirect(`/admin/roles/${roleId}/edit`);
    return;
  }

  await roleRepository.update(roleId, name, description);
  if (name !== role.name) {
    await auditLogRepository.log(user.id, 'ROLE_UPDATED', 'roles', roleId, 'name', role.name, name);
  }
  flash.set(req, 'success', `Role "${name}" updated.`);
  res.redirect('/admin/permissions');
}

async function roleDelete(req, res) {
  const user = req.user;
  const roleId = parseInt(req.params.id, 10);
  const role = await roleRepository.find(roleId);
  if (!role) {
    flash.set(req, 'error', 'Role not found.');
    res.redirect('/admin/permissions');
    return;
  }
  if (parseInt(role.is_system_role, 10) === 1) {
    flash.set(req, 'error', `"${role.name}" is a system role and can never be deleted.`);
    res.redirect('/admin/permissions');
    return;
  }
  const usersOnRole = await roleRepository.userCount(roleId);
  if (usersOnRole > 0) {
    flash.set(req, 'error', `Can't delete "${role.name}" — ${usersOnRole} user(s) still have this role. Reassign them first (Users → Edit).`);
    res.redirect('/admin/permissions');
    return;
  }

  await roleRepository.deleteRole(roleId);
  await auditLogRepository.log(user.id, 'ROLE_DELETED', 'roles', roleId, 'name', role.name, null);
  flash.set(req, 'success', `Role "${role.name}" deleted.`);
  res.redirect('/admin/permissions');
}

// --- Edit which permissions a role has (the matrix, made editable) ---

async function rolePermissionsForm(req, res) {
  const roleId = parseInt(req.params.id, 10);
  const role = await roleRepository.find(roleId);
  if (!role) {
    flash.set(req, 'error', 'Role not found.');
    res.redirect('/admin/permissions');
    return;
  }
  const [allPermissions, enabledIds] = await Promise.all([
    permissionRepository.all(),
    permissionRepository.enabledForRole(roleId),
  ]);
  res.renderView('permission_admin/role_permissions', { role, allPermissions, enabledIds }, 'layout/base');
}

async function rolePermissionsUpdate(req, res) {
  const user = req.user;
  const roleId = parseInt(req.params.id, 10);
  const role = await roleRepository.find(roleId);
  if (!role) {
    flash.set(req, 'error', 'Role not found.');
    res.redirect('/admin/permissions');
    return;
  }
  const permissionIds = [].concat(req.body.permission_ids || []).map((v) => parseInt(v, 10)).filter((v) => v > 0);

  // External QA report L-37: saving with nothing ticked used to silently
  // strip EVERY permission from the role — including the system Admin
  // role itself — with no confirmation, no reason, and no record of what
  // was actually removed (the audit entry only ever logged the new COUNT,
  // never which permissions changed). A role that genuinely shouldn't
  // exist anymore has its own protected delete flow (roleDelete(), blocked
  // for system roles and any role still assigned to a user) — this form
  // is for adjusting a role's grants, never for emptying it out.
  if (permissionIds.length === 0) {
    flash.set(
      req,
      'error',
      `Refused: that would remove every permission from "${role.name}", including its own ability to log in and work. Select at least one permission, or delete the role instead (Admin → Roles) if it should no longer exist.`
    );
    res.redirect(`/admin/roles/${roleId}/permissions`);
    return;
  }

  const allPermissions = await permissionRepository.all();
  const permissionKeysById = {};
  for (const p of allPermissions) {
    permissionKeysById[p.id] = p.permission_key;
  }
  const keysFor = (ids) => ids.map((id) => permissionKeysById[id]).filter(Boolean).sort().join(', ');
  const beforeIds = (await permissionRepository.enabledForRole(roleId)).map(Number);
  const beforeKeys = keysFor(beforeIds);
  const afterKeys = keysFor(permissionIds);

  // Owner decision 1 Nov 2026 (A-8): nobody edits the permissions of a role they work under,
  // and nobody adds a permission they do not hold themselves (removing one is always allowed).
  if ((await grantGuard.ownRoleIds(req)).includes(roleId) && !req.isSuperAdmin) {
    flash.set(req, 'error', `You cannot change the permissions of "${role.name}": it is a role you work under. Ask another administrator.`);
    res.redirect(`/admin/roles/${roleId}/permissions`);
    return;
  }
  const added = permissionIds.filter((id) => !beforeIds.includes(id)).map((id) => permissionKeysById[id]).filter(Boolean);
  const missing = grantGuard.firstNotHeld(req, added);
  if (missing !== null) {
    flash.set(req, 'error', `${await grantGuard.notHeldMessage(missing)} Nothing was changed.`);
    res.redirect(`/admin/roles/${roleId}/permissions`);
    return;
  }

  await permissionRepository.setForRole(roleId, permissionIds);
  await auditLogRepository.log(user.id, 'ROLE_PERMISSIONS_UPDATED', 'roles', roleId, 'permissions', beforeKeys, afterKeys);
  flash.set(req, 'success', `Permissions updated for "${role.name}".`);
  res.redirect('/admin/permissions');
}

// --- Permission definition CRUD ---

async function permissionCreate(req, res) {
  const user = req.user;
  const permissionKey = String(req.body.permission_key || '').trim().toLowerCase();
  const name = scalarString(req.body.name);
  const description = String(req.body.description || '').trim() || null;
  const category = String(req.body.category || '').trim() || null;

  if (permissionKey === '' || name === '') {
    flash.set(req, 'error', 'Permission key and name are required.');
    res.redirect('/admin/permissions#perm-definitions');
    return;
  }
  if (!PERMISSION_KEY_PATTERN.test(permissionKey)) {
    flash.set(req, 'error', 'Permission key must be lowercase letters, digits, and underscores only, starting with a letter (e.g. "manage_widgets").');
    res.redirect('/admin/permissions#perm-definitions');
    return;
  }
  if (await permissionRepository.findByKey(permissionKey)) {
    flash.set(req, 'error', `A permission with the key "${permissionKey}" already exists.`);
    res.redirect('/admin/permissions#perm-definitions');
    return;
  }

  const id = await permissionRepository.create(permissionKey, name, description, category);
  await auditLogRepository.log(user.id, 'PERMISSION_CREATED', 'permissions', id, 'permission_key', null, permissionKey);
  flash.set(req, 'success', `Permission "${name}" created. It won't do anything until a developer adds a check for "${permissionKey}" in code — grant it to a role from the matrix below in the meantime.`);
  res.redirect('/admin/permissions#perm-definitions');
}

async function permissionEditForm(req, res) {
  const permissionId = parseInt(req.params.id, 10);
  const permission = await permissionRepository.find(permissionId);
  if (!permission) {
    flash.set(req, 'error', 'Permission not found.');
    res.redirect('/admin/permissions#perm-definitions');
    return;
  }
  res.renderView('permission_admin/permission_edit', { permission }, 'layout/base');
}

async function permissionUpdate(req, res) {
  const user = req.user;
  const permissionId = parseInt(req.params.id, 10);
  const permission = await permissionRepository.find(permissionId);
  if (!permission) {
    flash.set(req, 'error', 'Permission not found.');
    res.redirect('/admin/permissions#perm-definitions');
    return;
  }

  const name = scalarString(req.body.name);
  const description = String(req.body.description || '').trim() || null;
  const category = String(req.body.category || '').trim() || null;
  if (name === '') {
    flash.set(req, 'error', 'Permission name is required.');
    res.redirect(`/admin/permission-definitions/${permissionId}/edit`);
    return;
  }

  await permissionRepository.update(permissionId, name, description, category);
  if (name !== permission.name) {
    await auditLogRepository.log(user.id, 'PERMISSION_UPDATED', 'permissions', permissionId, 'name', permission.name, name);
  }
  flash.set(req, 'success', `Permission "${name}" updated.`);
  res.redirect('/admin/permissions#perm-definitions');
}

async function permissionDelete(req, res) {
  const user = req.user;
  const permissionId = parseInt(req.params.id, 10);
  const permission = await permissionRepository.find(permissionId);
  if (!permission) {
    flash.set(req, 'error', 'Permission not found.');
    res.redirect('/admin/permissions#perm-definitions');
    return;
  }
  if (parseInt(permission.is_system_permission, 10) === 1) {
    flash.set(req, 'error', `"${permission.name}" is a system permission the application code depends on and can never be deleted.`);
    res.redirect('/admin/permissions#perm-definitions');
    return;
  }
  const usage = await permissionRepository.usageCount(permissionId);
  if (usage > 0) {
    flash.set(req, 'error', `Can't delete "${permission.name}" — it's still granted to ${usage} role/user override(s). Remove those grants first.`);
    res.redirect('/admin/permissions#perm-definitions');
    return;
  }

  await permissionRepository.deletePermission(permissionId);
  await auditLogRepository.log(user.id, 'PERMISSION_DELETED', 'permissions', permissionId, 'permission_key', permission.permission_key, null);
  flash.set(req, 'success', `Permission "${permission.name}" deleted.`);
  res.redirect('/admin/permissions');
}

module.exports = {
  index, grantOverride, removeOverride,
  roleCreate, roleEditForm, roleUpdate, roleDelete,
  rolePermissionsForm, rolePermissionsUpdate,
  permissionCreate, permissionEditForm, permissionUpdate, permissionDelete,
};
