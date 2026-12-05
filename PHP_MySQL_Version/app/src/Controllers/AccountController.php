<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Helpers\Flash;
use App\Helpers\View;
use App\Repositories\AuditLogRepository;
use App\Repositories\UiTemplateRepository;
use App\Repositories\UserRepository;
use App\Services\AuthService;
use App\Services\PasswordPolicyService;

/** docs/schema.sql Section AI — self-service staff account page (email signature, self-service password change — a natural home for other self-service settings later). */
final class AccountController
{
    public function edit(array $params): void
    {
        $user = UserRepository::findById((int) AuthService::currentUser()['id']);
        View::render('account/edit', [
            'user' => $user,
            'activeUiTemplates' => UiTemplateRepository::active(),
            // D-265: emergency backup codes, only for Super Admin / company-settings holders.
            'backupEligible' => \App\Services\BackupCodeService::eligible((int) $user['id']),
            'backupRemaining' => \App\Services\BackupCodeService::remaining((int) $user['id']),
        ], 'layout/base');
    }

    /** D-283: forget every computer remembered for my login code. */
    public function forgetComputers(array $params): void
    {
        $userId = (int) AuthService::currentUser()['id'];
        $n = \App\Services\RememberBrowserService::forgetAll($userId);
        \App\Repositories\AuditLogRepository::log($userId, 'LOGIN_BROWSERS_FORGOTTEN', 'users', $userId, null, (string) $n, '0', 'By the user (My Account)');
        Flash::set('success', $n === 1 ? '1 remembered computer forgotten.' : "{$n} remembered computers forgotten.");
        header('Location: /account#remembered-computers');
    }

    /** D-265: a new set of 10 backup codes (the old set stops working), shown once. Needs the current password. */
    public function generateBackupCodes(array $params): void
    {
        $userId = (int) AuthService::currentUser()['id'];
        if (!\App\Services\BackupCodeService::eligible($userId)) {
            http_response_code(403);
            echo 'Backup codes are only for the accounts that run the company.';
            return;
        }
        $user = UserRepository::findById($userId);
        if (!$user || !password_verify((string) ($_POST['current_password'] ?? ''), (string) $user['password_hash'])) {
            Flash::set('error', 'Current password is incorrect.');
            header('Location: /account#backup-codes');
            return;
        }
        $codes = \App\Services\BackupCodeService::generate($userId);
        header('Cache-Control: no-store');
        View::render('account/backup_codes', ['codes' => $codes], 'layout/base');
    }

    public function updateSignature(array $params): void
    {
        $userId = (int) AuthService::currentUser()['id'];
        $signature = trim((string) ($_POST['email_signature'] ?? ''));
        UserRepository::updateSignature($userId, $signature !== '' ? $signature : null);
        // External QA report N-08: this action never reached the audit
        // log, so it never notified anyone either.
        AuditLogRepository::log($userId, 'ACCOUNT_SIGNATURE_UPDATED', 'users', $userId, 'email_signature', null, null);
        Flash::set('success', 'Signature saved — it will be used on every email you send through the system from now on.');
        header('Location: /account#account-signature');
    }

    /** User-reported batch item 20 — the per-user opt-in/out for action-notification emails. */
    public function updateNotificationPreference(array $params): void
    {
        $userId = (int) AuthService::currentUser()['id'];
        $enabled = !empty($_POST['email_action_notifications_enabled']);
        UserRepository::updateNotificationPreference($userId, $enabled);
        // External QA report N-08: this action never reached the audit
        // log, so it never notified anyone either.
        AuditLogRepository::log($userId, 'ACCOUNT_NOTIFICATION_PREFERENCE_UPDATED', 'users', $userId, 'email_action_notifications_enabled', null, (string) (int) $enabled);
        Flash::set('success', 'Notification preference saved.');
        header('Location: /account#account-notifications');
    }

    /** docs/schema.sql Section BQ — self-service pick of which UI template to see; empty value clears the preference back to "follow the company default." */
    public function updateUiTemplate(array $params): void
    {
        $userId = (int) AuthService::currentUser()['id'];
        $raw = trim((string) ($_POST['ui_template_preference_id'] ?? ''));
        if ($raw === '') {
            UserRepository::updateUiTemplatePreference($userId, null);
            // External QA report N-08: this action never reached the
            // audit log, so it never notified anyone either.
            AuditLogRepository::log($userId, 'ACCOUNT_UI_TEMPLATE_PREFERENCE_UPDATED', 'users', $userId, 'ui_template_preference_id', null, null);
            Flash::set('success', 'UI template preference cleared — you will now follow the company default.');
            header('Location: /account#account-look');
            return;
        }
        $templateId = (int) $raw;
        $template = UiTemplateRepository::findById($templateId);
        if (!$template || (int) $template['is_active'] !== 1) {
            Flash::set('error', 'That template is not available. Nothing was saved.');
            header('Location: /account#account-look');
            return;
        }
        UserRepository::updateUiTemplatePreference($userId, $templateId);
        AuditLogRepository::log($userId, 'ACCOUNT_UI_TEMPLATE_PREFERENCE_UPDATED', 'users', $userId, 'ui_template_preference_id', null, (string) $templateId);
        Flash::set('success', 'UI template preference saved.');
        header('Location: /account#account-look');
    }

    /**
     * 90-item backlog #26: a voluntary, logged-in self-service password
     * change — previously the only ways a staff user's password could
     * change were the forced-at-first-login flow and the logged-out
     * forgot-password email flow, with no option for an already-logged-in
     * user who simply wants to change it. Mirrors
     * ClientPortalController::changePassword()'s exact pattern (current
     * password re-verified, then PasswordPolicyService, then match check).
     */
    public function updatePassword(array $params): void
    {
        $userId = (int) AuthService::currentUser()['id'];
        $current = (string) ($_POST['current_password'] ?? '');
        $new = (string) ($_POST['new_password'] ?? '');
        $confirm = (string) ($_POST['confirm_password'] ?? '');

        $user = UserRepository::findById($userId);
        if (!$user || !password_verify($current, $user['password_hash'])) {
            Flash::set('error', 'Current password is incorrect.');
            header('Location: /account#change-password');
            return;
        }
        $policyError = PasswordPolicyService::validate($new);
        if ($policyError !== null) {
            Flash::set('error', $policyError);
            header('Location: /account#change-password');
            return;
        }
        if ($new !== $confirm) {
            Flash::set('error', 'New passwords do not match.');
            header('Location: /account#change-password');
            return;
        }

        AuthService::changePassword($userId, $new);
        Flash::set('success', 'Password updated.');
        header('Location: /account#change-password');
    }
}
