<?php

declare(strict_types=1);

namespace App\Services;

/**
 * docs/schema.sql Section AI — the one chokepoint every outbound email in
 * the app should go through from here on (order-comment notifications now;
 * document sends and 2FA/reset emails can be migrated onto it the same
 * way). When company_settings.zoho_mail_enabled is on, this tries the
 * Zoho Mail API first; on ANY failure at all — bad/missing credentials, a
 * network error, a malformed response, anything — it falls straight
 * through to the existing SMTP path (EmailService) with no error ever
 * surfaced to the caller. Zoho is strictly an optional enhancement layer,
 * never something the app can be blocked by.
 */
final class MailSenderService
{
    /**
     * @param array<int, array{path:string, name:string}> $attachments
     * @return bool true if actually handed to a transport, false if only logged (dev fallback)
     */
    /**
     * Why the last send() call returned false: 'held' (Admin › E-mail settings
     * or testing mode — see EmailPolicy::holdReason()) or 'failed'; '' after a
     * successful send. Lets a caller word its message truthfully.
     */
    public static string $lastOutcome = '';

    public static function send(string $to, string $subject, string $body, array $attachments = [], bool $isSecurityEmail = false, ?string $kind = null, ?string $audience = null, ?string $docType = null, ?string $template = null): bool
    {
        // Owner decision D-280 (11 Nov 2026): the old master kill switch
        // (mail_sending_enabled) is replaced by Admin › E-mail settings — one
        // switch per e-mail kind and audience, MUST e-mails always on — and by
        // "Testing mode", which holds only buyer and supplier e-mails. Checked
        // here, the one chokepoint every business send passes through.
        self::$lastOutcome = '';
        // QA MTX-008: nothing leaves while sample data is being loaded.
        if (EmailService::suppressed($to, $subject)) {
            self::$lastOutcome = 'held';
            return false;
        }
        if ($kind !== null && $audience !== null) {
            $hold = EmailPolicy::holdReason($kind, $audience);
            if ($hold !== null) {
                // The body is logged too, so staff can send it themselves.
                error_log("[EMAIL NOT SENT — {$hold}] Kind: {$kind}/{$audience} | To: {$to} | Subject: {$subject} | Body: {$body}");
                self::$lastOutcome = 'held';
                return false;
            }
        }

        // QA-5 TM-08: resolved ONCE, here, before either transport is
        // chosen. Test Mode's redirect used to live only inside
        // EmailService's own send methods — the SMTP fallback path — so
        // turning Zoho on gave every outbound email a way around Test Mode
        // entirely, straight to the real buyer's inbox. Both transports
        // below now see the same, already-resolved address.
        $resolved = TestModeService::resolveEmailRecipient($to, $isSecurityEmail, $subject);
        if ($resolved === null) {
            // QA-5 TM-07: Test Mode is on and no test_email is configured —
            // never fall back to sending this to the real address, via
            // Zoho or SMTP.
            self::$lastOutcome = 'failed';
            return false;
        }
        // docs/schema.sql Section AS: chained immediately after Test Mode's
        // own resolution, for the same reason QA-5 TM-08 resolves Test Mode
        // here rather than inside each transport — both transports below
        // must see the same, already-resolved address and CC list.
        $resolved = MailRedirectService::resolveRecipient($resolved, $isSecurityEmail);
        // D-496: a buyer / supplier e-mail goes from its department's mailbox, Reply-To that mailbox and a copy only to it —
        // never to the company-wide copy list. Other e-mails keep the main From / Reply-To and the copy list.
        $route = $isSecurityEmail ? ['department' => null, 'from' => null, 'reply_to' => null, 'cc' => []]
            : MailRouting::route($kind, $docType, $template, $resolved);
        $cc = $route['department'] !== null ? $route['cc'] : MailRedirectService::ccList($isSecurityEmail);

        if (!$isSecurityEmail && ZohoMailService::isEnabled()) {
            try {
                if (ZohoMailService::send($resolved, $subject, $body, $attachments, $cc, $route['from'])) {
                    return true;
                }
                error_log('[ZOHO MAIL — send returned false, falling back to SMTP] To: ' . $resolved);
            } catch (\Throwable $e) {
                error_log('[ZOHO MAIL — exception, falling back to SMTP] ' . $e->getMessage());
            }
        }

        $ok = EmailService::deliverWithAttachments($resolved, $subject, $body, $attachments, $cc, $route['from'], $route['reply_to']);
        if (!$ok && $route['from'] !== null) {
            // D-496 safety net: the mail server refused to send as the department mailbox — send from the main address,
            // still with the department's Reply-To and copy, so the e-mail is never lost.
            error_log('[EMAIL — department From refused, sent from the main address] From: ' . $route['from'] . ' | To: ' . $resolved);
            $ok = EmailService::deliverWithAttachments($resolved, $subject, $body, $attachments, $cc, null, $route['reply_to']);
        }
        self::$lastOutcome = $ok ? '' : 'failed';
        return $ok;
    }
}
