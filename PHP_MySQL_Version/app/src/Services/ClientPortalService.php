<?php

declare(strict_types=1);

namespace App\Services;

use App\Config\Env;
use App\Repositories\AuditLogRepository;
use App\Repositories\ClientLoginRepository;
use App\Repositories\ClientPasswordResetTokenRepository;
use App\Repositories\ClientRepository;
use App\Repositories\EmailTemplateRepository;
use App\Repositories\LoginAttemptRepository;

/**
 * Client portal auth — a structurally separate surface from staff/`users`
 * sessions (its own session key, its own login table). No client can log
 * in until ClientLoginRepository has a row for them, and that row is only
 * ever created here, called from the Stage 3 advance-cleared gate. A
 * client with more than one order does not get provisioned twice —
 * whichever order clears its advance first triggers it, and every
 * subsequent order's documents are simply visible under the same login.
 */
final class ClientPortalService
{
    /**
     * QA Round 6, R6-N24: why the buyer cannot report a payment on this order
     * yet (or any more) — null when they can. Nothing is owed before a
     * Proforma Invoice has been issued, nor on a cancelled or lost order.
     * Used by the portal and by the e-mailed buyer link.
     */
    public static function paymentReportRefusal(array $order): ?string
    {
        if (in_array($order['status'] ?? '', ['cancelled', 'lost'], true)) {
            return ($order['status'] === 'lost' ? 'This order did not go ahead' : 'This order was cancelled') . ', so there is no payment to tell us about.';
        }
        $stmt = \App\Config\Database::connection()->prepare(
            "SELECT 1 FROM documents d JOIN document_types dt ON dt.id = d.document_type_id
             WHERE d.order_id = :order_id AND dt.code = 'PI' AND d.status IN ('approved', 'sent', 'superseded') LIMIT 1"
        );
        $stmt->execute(['order_id' => (int) $order['id']]);
        return $stmt->fetchColumn() ? null : 'You can tell us about a payment after we send you the proforma invoice for this order.';
    }

    private const SESSION_CLIENT_ID = '_client_portal_client_id';
    // docs/schema.sql Section AV — set only when the current client-portal
    // session was started by staff (impersonate()), not a real client
    // password login. Holds the staff user's id, both to show "you are
    // viewing as staff" in the portal and to audit-log who ends up acting.
    private const SESSION_IMPERSONATED_BY = '_client_portal_impersonated_by_staff_id';

    /**
     * QA ACC-10: a fingerprint of the password this session logged in with.
     * A password change or a staff reset changes the stored hash, so every
     * other session of that client ends on its next request (as staff
     * sessions do through users.session_version).
     */
    private const SESSION_PASSWORD_FP = '_client_portal_password_fp';

    public static function passwordFingerprint(string $passwordHash): string
    {
        return hash('sha256', $passwordHash);
    }

    /** Whether this session's password is still the client's current one (a session from before the check is accepted and pinned). */
    public static function sessionPasswordStillCurrent(string $currentHash): bool
    {
        $fp = self::passwordFingerprint($currentHash);
        if (!isset($_SESSION[self::SESSION_PASSWORD_FP])) {
            $_SESSION[self::SESSION_PASSWORD_FP] = $fp;
            return true;
        }
        return hash_equals((string) $_SESSION[self::SESSION_PASSWORD_FP], $fp);
    }

    // CP-07: a fixed dummy hash so password_verify() always runs real
    // bcrypt work, even for an email with no client_logins row — otherwise
    // the timing difference alone could tell an attacker an account exists.
    private const DUMMY_PASSWORD_HASH = '$2y$12$XkZEWJ9OTUrQ7pC.e9pnpO1LA.XHdoTUKJahoxDBHKjd8rQTbId22';

    /**
     * Called from OrderController::clearAdvancePayment().
     * @return string 'provisioned' | 'already_provisioned' | 'no_email_on_file'
     *         — the caller surfaces 'no_email_on_file' to staff, since a
     *         client with no email can never receive their login otherwise,
     *         and that must not fail silently.
     */
    public static function provisionIfNeeded(int $clientId, int $orderId): string
    {
        if (ClientLoginRepository::findByClientId($clientId)) {
            return 'already_provisioned';
        }

        $client = ClientRepository::find($clientId);
        if (!$client || empty($client['email'])) {
            return 'no_email_on_file';
        }

        // Random password the client will never actually see or use —
        // force_password_change (default 1) means the very first thing
        // they do is set their own via the emailed link below, mirroring
        // the staff admin-created-account pattern.
        $randomPassword = bin2hex(random_bytes(16));
        ClientLoginRepository::create($clientId, password_hash($randomPassword, PASSWORD_DEFAULT), $orderId);
        // Logged against the triggering order (not the client) so the
        // Notification Routing Plan's order-scoped recipient resolution
        // (that order's own assignees) can actually find it.
        AuditLogRepository::log(null, 'CLIENT_PORTAL_PROVISIONED', 'orders', $orderId, null, null, null, "Client portal provisioned — advance cleared");

        self::$lastInvite = self::sendSetPasswordEmail($clientId, $client['email'], $client['company_legal_name']);

        return 'provisioned';
    }

    /**
     * D-280: the set-password link of the last invite and whether its e-mail went
     * out — staff see the link with a Copy button either way.
     *
     * @var array{link:string, sent:bool}|null
     */
    public static ?array $lastInvite = null;

    /** D-280: the staff message after a portal was opened — "e-mailed" only when it was. */
    public static function inviteOutcome(): string
    {
        if (self::$lastInvite === null) {
            return '';
        }
        return self::$lastInvite['sent']
            ? ' The client was e-mailed a link to set their portal password (valid 72 hours, works once). If they did not get it, copy the link below and send it yourself.'
            : ' The portal invite e-mail could NOT be sent — copy the set-password link below and send it to the client yourself (valid 72 hours, works once).';
    }

    /** D-282: the permanent client login page address (shown on the client page and in the invite). */
    public static function loginUrl(): string
    {
        return rtrim((string) Env::get('APP_URL', ''), '/') . '/client/login';
    }

    /** @return array{link:string, sent:bool} */
    private static function sendSetPasswordEmail(int $clientId, string $email, string $companyName): array
    {
        $rawToken = bin2hex(random_bytes(32));
        $tokenHash = hash('sha256', $rawToken);
        $expiresAt = date('Y-m-d H:i:s', time() + (72 * 3600)); // longer than the staff 45-minute window — a client may not check email immediately
        ClientPasswordResetTokenRepository::create($clientId, $tokenHash, $expiresAt, null);

        $setUrl = rtrim(Env::get('APP_URL', ''), '/') . '/client/set-password/' . $rawToken;

        // 90-item backlog #37: admin-editable (Admin > Settings > Email
        // Templates) — this exact original wording is the fallback.
        // D-282: {login_link} — the permanent login page, for every later visit.
        $rendered = EmailTemplateRepository::renderOrDefault(
            'client_portal_invite',
            ['{set_password_link}' => $setUrl, '{email}' => $email, '{login_link}' => self::loginUrl()],
            'Your NexaCrest order portal access',
            "Hello,\n\n"
                . "Thank you — we have received your advance payment.\n\n"
                . "You can now sign in at any time to follow your order and download your documents: the quotation, the proforma invoice and every document we send you from now on.\n\n"
                . "To set up your login, open this link within 72 hours (it works once):\n{set_password_link}\n\n"
                . "Your login email will be: {email}\n\n"
                . "After that, log in any time at:\n{login_link}\n\n"
                . "NexaCrest International Private Limited"
        );

        // D-280: a set-password invite is a MUST e-mail (access-critical) — never held.
        $sent = EmailService::sendPlainText($email, $rendered['subject'], $rendered['body'], false, 'set_password_invite', 'buyer');
        return ['link' => $setUrl, 'sent' => $sent];
    }

    /**
     * D-282: staff "Send set-password link" on the client page — a new 72-hour,
     * one-use link to the client's login e-mail (the forgot-password wording).
     * Returns the link (shown to staff with a Copy button) and whether it was e-mailed.
     *
     * @return array{link:string, sent:bool, email:string}
     */
    public static function sendSetPasswordLink(int $clientId, int $staffUserId): array
    {
        $login = ClientLoginRepository::findByClientId($clientId);
        $client = ClientRepository::find($clientId);
        if ($login === null || $client === null) {
            throw new \RuntimeException('This client has no portal account yet — it is created automatically when the first advance payment clears.');
        }
        $email = trim((string) ($client['email'] ?? ''));
        if ($email === '') {
            throw new \RuntimeException('This client has no e-mail on file — add one to the client record first.');
        }
        $rawToken = bin2hex(random_bytes(32));
        ClientPasswordResetTokenRepository::create($clientId, hash('sha256', $rawToken), date('Y-m-d H:i:s', time() + 72 * 3600), null);
        $link = rtrim((string) Env::get('APP_URL', ''), '/') . '/client/set-password/' . $rawToken;
        $rendered = EmailTemplateRepository::renderOrDefault(
            'client_portal_password_reset',
            ['{email}' => $email, '{reset_link}' => $link, '{login_link}' => self::loginUrl()],
            'Reset your NexaCrest order portal password',
            "Hello,\n\n"
                . "Someone asked to reset the password of your NexaCrest buyer account ({email}).\n\n"
                . "To set a new password, open this link within 72 hours:\n{reset_link}\n\n"
                . "If you didn't request this, you can ignore this email — your password will not be changed."
        );
        $sent = EmailService::sendPlainText($email, $rendered['subject'], $rendered['body'], false, 'forgot_password', 'buyer');
        AuditLogRepository::log($staffUserId, 'CLIENT_SET_PASSWORD_LINK_SENT', 'clients', $clientId, null, null, $email, $sent ? 'E-mailed' : 'Not e-mailed — link shown to staff');
        return ['link' => $link, 'sent' => $sent, 'email' => $email];
    }

    public static function attemptLogin(string $email, string $password): array
    {
        $ip = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
        $login = ClientLoginRepository::findByEmail($email);

        // CP-07: the password is checked BEFORE anything about account
        // state (exists / disabled / locked) is revealed — see
        // AuthService::attemptLogin()'s identical staff-side fix.
        $passwordCorrect = password_verify($password, $login['password_hash'] ?? self::DUMMY_PASSWORD_HASH) && $login !== null;

        if (!$passwordCorrect) {
            if ($login) {
                ClientLoginRepository::incrementFailedLogins((int) $login['client_id']);
                if ((int) $login['failed_login_count'] + 1 >= 5) {
                    $until = date('Y-m-d H:i:s', time() + (15 * 60));
                    ClientLoginRepository::lockUntil((int) $login['client_id'], $until);
                }
            }
            LoginAttemptRepository::record(null, $email, $ip, false);
            return ['status' => 'invalid_credentials'];
        }

        // Password confirmed correct — safe to reveal real account state now.
        if (!$login['client_is_active'] || !$login['is_active']) {
            LoginAttemptRepository::record(null, $email, $ip, false);
            return ['status' => 'account_disabled'];
        }
        if ($login['locked_until'] && strtotime($login['locked_until']) > time()) {
            return ['status' => 'locked_out', 'locked_until' => $login['locked_until']];
        }

        ClientLoginRepository::resetFailedLogins((int) $login['client_id']);
        // D-463 (owner 4 Dec 2026): a device where he already entered a code is remembered — no code again there.
        if (OutsideDeviceService::isRemembered('client', (int) $login['client_id'], (string) $login['password_hash'])) {
            LoginAttemptRepository::record(null, $email, $ip, true);
            return self::signIn((int) $login['client_id'], ClientLoginRepository::findByClientId((int) $login['client_id']) ?? $login, 'remembered device');
        }
        // Owner decision D-265 (7 Nov 2026): a buyer, too, enters a 6-digit code e-mailed
        // to their login address at every sign-in. Staff "Log in as this client" is unaffected.
        if (!TwoFactorService::claimCodeSend('client', (int) $login['client_id'])) {
            AuditLogRepository::log(null, 'CLIENT_LOGIN_CODE_LIMIT_REACHED', 'clients', (int) $login['client_id']); // HNT-L04
            return ['status' => 'too_many_codes'];
        }
        $devCode = TwoFactorService::issueCodeFor((int) $login['client_id'], 'email', (string) $login['client_email'], 'client');
        return ['status' => 'requires_code', 'dev_code' => $devCode];
    }

    /** D-265 step 2: the e-mailed code. Signs the buyer in when it matches. */
    public static function completeLogin(string $code): array
    {
        $clientId = TwoFactorService::pendingUserId('client');
        if (!$clientId) {
            return ['status' => 'no_pending'];
        }
        if (!TwoFactorService::verify($code, 'client')) {
            AuditLogRepository::log(null, 'CLIENT_LOGIN_CODE_FAILED', 'clients', $clientId);
            return ['status' => TwoFactorService::pendingUserId('client') ? 'invalid_code' : 'no_pending'];
        }
        $login = ClientLoginRepository::findByClientId($clientId);
        if ($login === null || !$login['is_active']) {
            return ['status' => 'no_pending'];
        }
        TwoFactorService::resetCodeSends('client', $clientId); // HNT-L04
        // D-463: this device is remembered from now on, and the buyer is told about the new device.
        if (OutsideDeviceService::remember('client', $clientId, (string) $login['password_hash']) !== '') {
            $__c = ClientRepository::find($clientId) ?? [];
            OutsideDeviceService::newDeviceNotice('client', (string) ($__c['email'] ?? ''), (string) ($__c['company_legal_name'] ?? 'there'));
        }
        return self::signIn($clientId, $login, null);
    }

    /** Signs the buyer in (after the code, or on a remembered device — D-463). */
    private static function signIn(int $clientId, array $login, ?string $how): array
    {
        session_regenerate_id(true);
        // 90-item backlog #6: session_regenerate_id() only rotates the
        // session ID — unlike Node's req.session.regenerate(), it leaves
        // every other $_SESSION key completely untouched. A staff member
        // who started impersonating a client and never clicked "End
        // impersonation" (stale tab/cookie) left SESSION_IMPERSONATED_BY
        // set; if that same session then completed a genuine password
        // login, isImpersonating() would wrongly keep reporting true for
        // what is now a real client session — showing the impersonation
        // banner to the actual client, skipping ClientAuth's normal
        // is_active re-check on every request (that check is bypassed
        // while "impersonating"), and routing "End impersonation" into a
        // staff-only admin URL the client can't reach. A real login must
        // always start a clean, non-impersonated identity.
        unset($_SESSION[self::SESSION_IMPERSONATED_BY]);
        $_SESSION[self::SESSION_CLIENT_ID] = $clientId;
        $_SESSION['_client_last_activity_ts'] = time(); // D-283: the idle clock starts now
        $_SESSION[self::SESSION_PASSWORD_FP] = self::passwordFingerprint((string) $login['password_hash']);
        ClientLoginRepository::updateLastLogin($clientId);
        AuditLogRepository::log(null, 'CLIENT_LOGIN_SUCCESS', 'clients', $clientId, null, null, null, $how);

        return ['status' => 'ok', 'force_password_change' => (bool) $login['force_password_change']];
    }

    public static function currentClientId(): ?int
    {
        return $_SESSION[self::SESSION_CLIENT_ID] ?? null;
    }

    public static function currentClient(): ?array
    {
        $id = self::currentClientId();
        return $id ? ClientRepository::find($id) : null;
    }

    public static function logout(): void
    {
        $clientId = self::currentClientId();
        if ($clientId) {
            AuditLogRepository::log(null, 'CLIENT_LOGOUT', 'clients', $clientId);
        }
        unset($_SESSION[self::SESSION_CLIENT_ID], $_SESSION[self::SESSION_IMPERSONATED_BY]);
        session_regenerate_id(true);
    }

    /**
     * docs/schema.sql Section AV — a staff-initiated client-portal session,
     * for a client who cannot use the portal themselves (no email, not
     * tech-comfortable, or an order still short of Stage 3 so no
     * client_logins row exists at all yet). Deliberately does NOT touch
     * client_logins — this is a separate channel into the portal, not a
     * stand-in for the client's own password login, and ClientAuth's
     * per-request checks are relaxed accordingly while impersonating (see
     * that class). Call-site (ClientController::impersonate()) is
     * responsible for checking client_impersonation_enabled,
     * clients.allow_staff_impersonation, and the impersonate_client
     * permission before this is ever called — this method itself only
     * requires the client to exist and be active.
     */
    public static function startImpersonation(int $staffUserId, int $clientId): void
    {
        session_regenerate_id(true);
        $_SESSION[self::SESSION_CLIENT_ID] = $clientId;
        $_SESSION[self::SESSION_IMPERSONATED_BY] = $staffUserId;
        $_SESSION['_client_last_activity_ts'] = time(); // D-283
        AuditLogRepository::log($staffUserId, 'CLIENT_IMPERSONATION_STARTED', 'clients', $clientId);
    }

    /**
     * Ends an impersonated session and returns the client id that was
     * being impersonated (for the caller's redirect), or null if the
     * current session wasn't actually impersonating anyone.
     */
    public static function endImpersonation(): ?int
    {
        $staffUserId = self::impersonatedByStaffId();
        if ($staffUserId === null) {
            return null;
        }
        $clientId = self::currentClientId();
        if ($clientId !== null) {
            AuditLogRepository::log($staffUserId, 'CLIENT_IMPERSONATION_ENDED', 'clients', $clientId);
        }
        unset($_SESSION[self::SESSION_CLIENT_ID], $_SESSION[self::SESSION_IMPERSONATED_BY]);
        session_regenerate_id(true);
        return $clientId;
    }

    public static function isImpersonating(): bool
    {
        return self::impersonatedByStaffId() !== null;
    }

    public static function impersonatedByStaffId(): ?int
    {
        return $_SESSION[self::SESSION_IMPERSONATED_BY] ?? null;
    }

    public static function changePassword(int $clientId, string $newPassword): void
    {
        $hash = password_hash($newPassword, PASSWORD_DEFAULT);
        ClientLoginRepository::updatePassword($clientId, $hash, false);
        // QA ACC-10: this session (the one changing it) stays signed in; others end.
        if (self::currentClientId() === $clientId) {
            $_SESSION[self::SESSION_PASSWORD_FP] = self::passwordFingerprint($hash);
        }
        AuditLogRepository::log(null, 'CLIENT_PASSWORD_CHANGED', 'clients', $clientId);
    }
}
