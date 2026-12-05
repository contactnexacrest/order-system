<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Config\Database;
use App\Helpers\Flash;
use App\Helpers\ReasonValidator;
use App\Helpers\SettingValueValidator;
use App\Helpers\View;
use App\Middleware\CsrfCheck;
use App\Repositories\AuditLogRepository;
use App\Repositories\CompanySettingsRepository;
use App\Repositories\LookupRepository;
use App\Repositories\UiTemplateRepository;
use App\Services\AuthService;
use App\Services\EmailService;
use App\Services\SuperAdminService;
use App\Services\ZohoBooksService;
use App\Services\ZohoGuard;
use App\Services\ZohoMailService;

final class SettingsController
{
    public function index(array $params): void
    {
        $settings = CompanySettingsRepository::all();
        $grouped = [];
        foreach ($settings as $row) {
            $grouped[$row['category']][] = $row;
        }
        if (!ZohoMailService::IN_USE) {
            unset($grouped['zoho']); // mail goes through Bluehost SMTP only (owner decision 2026-10-29)
        }
        // Owner points 5/8/9 (2 Nov 2026): edited on its own page with its own rules (/settings/document-cleanup).
        unset($grouped[\App\Controllers\DocumentCleanupController::CATEGORY]);
        unset($grouped[\App\Services\SopAccessService::SETTING_CATEGORY]); // D-266: switched on Admin › SOP access
        // D-280: testing mode is set on Admin › E-mail settings (one place only).
        if (isset($grouped['mail'])) {
            $grouped['mail'] = array_values(array_filter($grouped['mail'], static fn (array $r): bool => $r['setting_key'] !== 'email_testing_mode'));
        }
        // D-332: sections in the order of their plain titles.
        $grouped = \App\Helpers\SettingLabels::sortSections($grouped);
        $user = AuthService::currentUser();
        View::render('settings/index', [
            'grouped' => $grouped,
            // Settings redesign (5 Dec 2026, mockup s2): the same sections, grouped in tabs.
            'tabs' => \App\Helpers\SettingLabels::tabs($grouped),
            'zohoServer' => [
                'enabled' => ZohoGuard::integrationEnabled(),
                'environment' => ZohoGuard::environment(),
                'government' => ZohoGuard::governmentFeaturesAllowed(),
                'missing' => ZohoGuard::missingVariables(),
            ],
            'isSuperAdmin' => SuperAdminService::isEffective((int) $user['id']),
            // External QA report L-34: PHP's own post_max_size/
            // upload_max_filesize silently caps every upload below
            // whatever a file_upload_contexts row advertises, with no
            // warning anywhere that staff would ever see before a buyer
            // document/dispute evidence upload mysteriously failed.
            'uploadLimitWarning' => $this->uploadLimitWarning(),
            // 90-item backlog #31: rbi_purpose_code_advance/balance/freight
            // were plain free-text settings with no standard list — same
            // dropdown treatment as #43/#66/#51a, special-cased in the view
            // by setting_key since company_settings.value_type has no
            // 'select' variant (see the view's own comment for why this
            // was scoped as a 3-key special case rather than a new generic
            // settings field type).
            'rbiPurposeCodes' => LookupRepository::dropdownOptions('rbi_purpose_code'),
            // docs/schema.sql Section BQ — default_ui_template gets the same
            // by-setting_key dropdown special-case as the RBI codes above,
            // sourced from the active UI templates rather than a lookup list.
            'activeUiTemplates' => UiTemplateRepository::active(),
        ], 'layout/base');
    }

    /**
     * External QA report L-34: this server's own PHP post_max_size/
     * upload_max_filesize silently cap every upload below whatever a
     * file_upload_contexts row advertises as its allowed maximum — a
     * buyer document/dispute evidence upload that's well within the
     * app's own stated limit can still fail with the generic
     * "File too large" page (CsrfCheck), with nothing on this page ever
     * telling staff why. post_max_size also bounds the whole request
     * (file + every other form field), so the EFFECTIVE server limit is
     * whichever of the two ini settings is smaller.
     */
    private function uploadLimitWarning(): ?string
    {
        $postMax = CsrfCheck::iniSizeToBytes((string) ini_get('post_max_size'));
        $uploadMax = CsrfCheck::iniSizeToBytes((string) ini_get('upload_max_filesize'));
        $candidates = array_filter([$postMax, $uploadMax], static fn (int $v): bool => $v > 0);
        if ($candidates === []) {
            return null; // both unlimited (0) — nothing to warn about
        }
        $effectiveBytes = min($candidates);

        $largestConfigured = (int) (Database::connection()->query('SELECT MAX(max_size_bytes) FROM file_upload_contexts')->fetchColumn() ?: 0);
        if ($largestConfigured <= $effectiveBytes) {
            return null;
        }

        $effectiveMb = round($effectiveBytes / 1048576, 1);
        $configuredMb = round($largestConfigured / 1048576, 1);
        return "This server's PHP upload limit (post_max_size / upload_max_filesize) is only {$effectiveMb} MB, but at least one upload type here is configured to allow files up to {$configuredMb} MB — any upload above {$effectiveMb} MB will fail with a generic \"File too large\" page. Ask your hosting provider to raise post_max_size and upload_max_filesize to at least {$configuredMb} MB, or lower that upload type's own limit to match.";
    }

    public function update(array $params): void
    {
        $user = AuthService::currentUser();
        $submitted = $_POST['settings'] ?? [];
        $reason = trim((string) ($_POST['reason'] ?? ''));
        $unlocked = $_POST['unlocked'] ?? []; // { [setting_key]: '1' } — set only by the explicit unlock gesture
        // D-349: the second step of an MD name / title change ("Save and apply" / "Save setting only")
        // replays the submission kept in the session; every check below runs again on it.
        $mdChoice = $params['md_sync_choice'] ?? null;
        if ($mdChoice !== null) {
            $submitted = $params['settings'] ?? [];
            $reason = trim((string) ($params['reason'] ?? ''));
            $unlocked = $params['unlocked'] ?? [];
        }

        if (!is_array($submitted)) {
            Flash::set('error', 'Malformed submission.');
            header('Location: /settings');
            return;
        }

        $all = CompanySettingsRepository::all();
        $byKey = [];
        foreach ($all as $row) {
            $byKey[$row['setting_key']] = $row;
        }

        // First pass: find what actually changed, without writing anything
        // yet — a reason is only mandatory when there's something to
        // justify (Section 13: "EVERY SUCH EDIT: Reason text: mandatory").
        $toApply = [];
        foreach ($submitted as $key => $newValue) {
            if (!isset($byKey[$key])) {
                continue; // unknown key submitted — ignore rather than trust client input
            }
            if ($byKey[$key]['category'] === DocumentCleanupController::CATEGORY) {
                continue; // saved only through /settings/document-cleanup, with its own allowed values
            }
            if ($byKey[$key]['category'] === \App\Services\SopAccessService::SETTING_CATEGORY) {
                continue; // D-266: saved only through /admin/sop-access
            }
            $oldValue = $byKey[$key]['setting_value'];
            $newValue = trim((string) $newValue);
            // Owner decision 1 Nov 2026 (C-14): a secret's field is shown empty — left empty, the stored value stays.
            if (\App\Helpers\SecretSetting::isSecret((string) $key) && $newValue === '') {
                continue;
            }
            if ($oldValue !== $newValue) {
                $toApply[$key] = ['old' => $oldValue, 'new' => $newValue, 'id' => (int) $byKey[$key]['id']];
            }
        }

        if (empty($toApply)) {
            Flash::set('success', 'No changes were made.');
            header('Location: /settings');
            return;
        }

        if ($error = ReasonValidator::check($reason)) {
            Flash::set('error', $error);
            header('Location: /settings');
            return;
        }

        // QA-5 SET-02: company_settings.value_type was defined in the
        // schema but never actually enforced — any string could be saved
        // into a 'number' setting like session_timeout_minutes, parsing to
        // garbage everywhere it's later read. Same fail-closed contract as
        // the protected-field check below: one bad value fails the whole
        // submission.
        $valueErrors = [];
        foreach ($toApply as $key => $change) {
            $error = SettingValueValidator::check($byKey[$key]['value_type'], $change['new'], (string) $key); // D-283: key ranges
            if ($error !== null) {
                $valueErrors[] = "{$key} {$error}";
            }
        }
        if (!empty($valueErrors)) {
            Flash::set('error', 'Invalid value(s) — nothing was saved: ' . implode('; ', $valueErrors));
            header('Location: /settings');
            return;
        }

        // 90-item backlog #33: storage_base_path is rendered readonly in
        // the view (see settings/index.php) since changing it has zero
        // effect on the app — the real path only ever comes from .env.
        // Enforced here too, same fail-closed contract as the checks
        // below, so a crafted POST can't bypass the client-side readonly
        // and write a value into company_settings that looks live but
        // silently isn't.
        if (isset($toApply['storage_base_path'])) {
            Flash::set('error', 'storage_base_path is read-only here and has no effect on the app — change STORAGE_BASE_PATH in .env instead. Nothing was saved.');
            header('Location: /settings');
            return;
        }

        // docs/schema.sql Section BQ — unlike the freely-trusted RBI-code/
        // lead_time_display_unit dropdowns, this setting has wider blast
        // radius (it's what every user with no personal preference actually
        // sees), so a submitted value that isn't among the currently-active
        // template keys is rejected outright rather than silently saved.
        if (isset($toApply['default_ui_template'])) {
            $activeKeys = array_column(UiTemplateRepository::active(), 'template_key');
            if (!in_array($toApply['default_ui_template']['new'], $activeKeys, true)) {
                Flash::set('error', 'default_ui_template must be one of the currently active UI templates. Nothing was saved.');
                header('Location: /settings');
                return;
            }
        }

        // Server-side enforcement of the unlock gesture — independent of
        // the client-side UI, which can be bypassed. A protected field
        // changed without its unlock flag present fails the whole
        // submission (nothing partial is saved), same fail-closed
        // behavior as a missing reason.
        $blockedProtected = [];
        foreach ($toApply as $key => $change) {
            if ($byKey[$key]['is_protected'] && ($unlocked[$key] ?? null) !== '1') {
                $blockedProtected[] = $key;
            }
        }
        if (!empty($blockedProtected)) {
            Flash::set('error', 'Protected field(s) must be unlocked before editing (' . implode(', ', $blockedProtected) . ') — nothing was saved.');
            header('Location: /settings');
            return;
        }

        // docs/schema.sql Section AS: requires_super_admin fields (the mail
        // redirect CC list) refuse the edit outright for anyone who isn't
        // an effective Super Admin — no unlock gesture can override this,
        // unlike is_protected above.
        $blockedSuperAdmin = [];
        if (!SuperAdminService::isEffective((int) $user['id'])) {
            foreach ($toApply as $key => $change) {
                if ($byKey[$key]['requires_super_admin']) {
                    $blockedSuperAdmin[] = $key;
                }
            }
        }
        if (!empty($blockedSuperAdmin)) {
            Flash::set('error', 'Only a Super Admin can change: ' . implode(', ', $blockedSuperAdmin) . ' — nothing was saved.');
            header('Location: /settings');
            return;
        }

        // D-349: an MD name / title change first shows what else still carries the old value
        // (open orders, draft documents) and asks "Save and apply" or "Save setting only".
        $mdChanges = \App\Services\MdNameSyncService::onlyMdKeys($toApply);
        if ($mdChanges !== [] && $mdChoice === null) {
            $_SESSION['md_sync_pending'] = [
                'settings' => $submitted, 'reason' => $reason, 'unlocked' => $unlocked,
                'changes' => $mdChanges, 'at' => time(),
            ];
            header('Location: /settings/md-change');
            return;
        }

        foreach ($toApply as $key => $change) {
            CompanySettingsRepository::set($key, $change['new'], (int) $user['id']);
            if ($byKey[$key]['is_protected']) {
                AuditLogRepository::log((int) $user['id'], 'PROTECTED_FIELD_UNLOCKED', 'company_settings', $change['id'], $key, null, null, $reason);
            }
            AuditLogRepository::log(
                (int) $user['id'],
                'FIELD_EDIT',
                'company_settings',
                $change['id'],
                $key,
                \App\Helpers\SecretSetting::isSecret((string) $key) ? \App\Helpers\SecretSetting::forAudit($change['old']) : $change['old'],
                \App\Helpers\SecretSetting::isSecret((string) $key) ? \App\Helpers\SecretSetting::forAudit($change['new']) : $change['new'],
                $reason
            );
        }

        $message = count($toApply) . ' setting(s) updated.';
        if ($mdChanges !== [] && $mdChoice === 'apply') {
            $done = \App\Services\MdNameSyncService::apply($mdChanges, (int) $user['id'], $reason, !empty($params['apply_orders']), !empty($params['apply_documents']));
            $message .= " Applied to {$done['orders']} open order(s) and {$done['documents']} draft / in-review document(s).";
        } elseif ($mdChanges !== []) {
            $message .= ' Open orders and draft documents were left as they are.';
        }
        Flash::set('success', $message);
        header('Location: /settings');
    }

    /** D-349: the "Apply it to:" step after an MD name / title change in Settings › Company. */
    public function mdChangeForm(array $params): void
    {
        $pending = self::pendingMdChange();
        if ($pending === null) {
            Flash::set('error', 'There is no Managing Director name or title change waiting to be saved. Make the change again.');
            header('Location: /settings');
            return;
        }
        View::render('settings/md_change', [
            'changes' => $pending['changes'],
            'preview' => \App\Services\MdNameSyncService::preview($pending['changes']),
        ], 'layout/base');
    }

    /** D-349: "Save and apply" / "Save setting only" — saves the kept submission (all checks run again). */
    public function mdChangeSave(array $params): void
    {
        $pending = self::pendingMdChange();
        unset($_SESSION['md_sync_pending']);
        $choice = (string) ($_GET['choice'] ?? $_POST['choice'] ?? '');
        if ($pending === null || !in_array($choice, ['apply', 'setting_only'], true)) {
            Flash::set('error', 'Nothing was saved: the change was no longer waiting, or no choice was made. Make the change again.');
            header('Location: /settings');
            return;
        }
        $this->update([
            'md_sync_choice' => $choice,
            'settings' => $pending['settings'],
            'reason' => $pending['reason'],
            'unlocked' => $pending['unlocked'],
            'apply_orders' => !empty($_POST['apply_orders']),
            'apply_documents' => !empty($_POST['apply_documents']),
        ]);
    }

    /** The waiting MD change (30 minutes at most), or null. */
    private static function pendingMdChange(): ?array
    {
        $p = $_SESSION['md_sync_pending'] ?? null;
        if (!is_array($p) || (int) ($p['at'] ?? 0) < time() - 1800 || !is_array($p['settings'] ?? null)) {
            return null;
        }
        return $p;
    }

    /**
     * docs/schema.sql Section AI — calls ZohoMailService directly (never
     * through MailSenderService's fallback) so a real Zoho error surfaces
     * here instead of silently succeeding via SMTP, which would be
     * useless for actually verifying the Zoho credentials just entered.
     */
    public function testZohoEmail(array $params): void
    {
        $user = AuthService::currentUser();
        if (!ZohoMailService::IN_USE) {
            Flash::set('error', 'Zoho Mail is not used by this application — all mail goes through the SMTP server in .env (Bluehost).');
            header('Location: /settings');
            return;
        }
        $to = trim((string) ($_POST['test_to'] ?? ''));
        if ($to === '' || !filter_var($to, FILTER_VALIDATE_EMAIL)) {
            Flash::set('error', 'Enter a valid email address to send the test to.');
            header('Location: /settings');
            return;
        }

        try {
            ZohoMailService::send(
                $to,
                'NexaCrest — Zoho Mail test',
                "This is a test email sent from the NexaCrest order system's Zoho Mail integration.\n\nIf you received this, the connection is working.\n\nSent by {$user['name']}."
            );
            Flash::set('success', "Test email sent via Zoho Mail to {$to}.");
            // External QA report N-08: this action never reached the
            // audit log, so it never notified anyone either.
            AuditLogRepository::log((int) $user['id'], 'SETTINGS_TEST_ZOHO_EMAIL_SENT', 'company_settings', null, null, null, $to);
        } catch (\Throwable $e) {
            Flash::set('error', 'Zoho test send failed: ' . $e->getMessage());
        }
        header('Location: /settings');
    }

    /**
     * Zoho integration Stage 1 (2026-10-29) — the "Test Books connection"
     * button: logs in to Zoho Books with the saved zoho_books_* settings
     * and reports the organisation, the deposit account and any currency
     * Books has not turned on. Reads only; creates nothing in Zoho.
     */
    public function testZohoBooks(array $params): void
    {
        $user = AuthService::currentUser();
        try {
            $result = ZohoBooksService::testConnection();
            $message = "Connected to Zoho Books: {$result['organization']}. Payments are deposited into {$result['deposit_account']}.";
            if ($result['missing_currencies'] !== []) {
                $message .= ' Turn on these currencies in Zoho Books -> Settings -> Currencies: ' . implode(', ', $result['missing_currencies']) . '.';
            }
            Flash::set($result['missing_currencies'] === [] ? 'success' : 'warning', $message);
            AuditLogRepository::log((int) $user['id'], 'SETTINGS_TEST_ZOHO_BOOKS_CONNECTED', 'company_settings', null, null, null, $result['organization']);
        } catch (\Throwable $e) {
            Flash::set('error', 'Zoho Books connection failed: ' . $e->getMessage());
        }
        header('Location: /settings');
    }

    /**
     * docs/schema.sql Section AS — calls EmailService::sendTestEmail()
     * directly (never through MailSenderService's Zoho-first fallback, and
     * never through Test Mode/Mail Redirect) so a real SMTP error surfaces
     * here instead of silently logging, which would be useless for
     * actually verifying the SMTP_* .env credentials just configured.
     */
    public function testSmtpEmail(array $params): void
    {
        $user = AuthService::currentUser();
        $to = trim((string) ($_POST['test_to'] ?? ''));
        if ($to === '' || !filter_var($to, FILTER_VALIDATE_EMAIL)) {
            Flash::set('error', 'Enter a valid email address to send the test to.');
            header('Location: /settings');
            return;
        }

        try {
            EmailService::sendTestEmail(
                $to,
                'NexaCrest — SMTP test',
                "This is a test email sent from the NexaCrest order system's SMTP connection.\n\nIf you received this, the connection is working.\n\nSent by {$user['name']}."
            );
            Flash::set('success', "Test email sent via SMTP to {$to}.");
            // External QA report N-08: this action never reached the
            // audit log, so it never notified anyone either.
            AuditLogRepository::log((int) $user['id'], 'SETTINGS_TEST_SMTP_EMAIL_SENT', 'company_settings', null, null, null, $to);
        } catch (\Throwable $e) {
            Flash::set('error', 'SMTP test send failed: ' . $e->getMessage());
        }
        header('Location: /settings');
    }
}
