<?php

declare(strict_types=1);

namespace App\Services;

use App\Config\Database;
use App\Config\Env;
use App\Repositories\AssociateEventRepository;
use App\Repositories\AssociateInvitationRepository;
use App\Repositories\AssociateRepository;
use App\Repositories\AuditLogRepository;
use App\Repositories\IncentiveRepository;

/**
 * Owner decision 1 Nov 2026 ("AS all as recommended"): the associate's
 * portal access, the link between a client and the associate who brought it
 * (with its 12-month lock and the buyer's own confirmation), and the notices
 * and e-mails that keep the associate informed.
 */
final class AssociateService
{
    public static function protectionMonths(): int
    {
        // D-245 P3: a buyer registration lasts this long; with no order from the buyer by then it lapses.
        $v = (int) (IncentiveRepository::settings()['associate_protection_months'] ?? 6);
        return $v > 0 ? $v : 6;
    }

    /**
     * QA Round 8 (R8-N01): what the associate is told about where payments
     * go while new bank details are pending or were not accepted — the
     * verified account only when there is one in use today.
     */
    public static function bankPaymentsSentence(int $associateId): string
    {
        $usable = \App\Repositories\AssociateBankRepository::usable($associateId);
        return $usable !== null
            ? 'Payments keep going to your verified account (••••' . $usable['account_last4'] . ').'
            : 'No payment can be made until new bank details are verified.';
    }

    /** A reason typed by staff, without the full stops and spaces at its end (the e-mail adds its own). */
    public static function cleanReason(string $reason): string
    {
        return rtrim(trim($reason), ". \t\n\r\0\x0B");
    }

    /** D-293: the wait before a CHANGED account is used (a first account: BankDetailsCheck::waitDays(true)). */
    public static function bankWaitDays(): int
    {
        return BankDetailsCheck::waitDays(false);
    }

    public static function tdsPct(): float
    {
        return (float) (IncentiveRepository::settings()['associate_tds_pct'] ?? 2.0);
    }

    /** A notice in the associate's portal and, where useful, an e-mail. */
    public static function notify(array $associate, string $event, string $message, ?int $clientId = null, ?int $orderId = null, ?int $invitationId = null, ?int $userId = null, bool $email = true): bool
    {
        // D-261: amounts (and the commission %) only where the associate's access level shows them.
        if (!empty($associate['id'])) {
            $message = AssociateAccess::maskNotice($associate, $message);
        }
        AssociateEventRepository::add((int) $associate['id'], $event, $message, $clientId, $orderId, $invitationId, $userId, true);
        if ($email && !empty($associate['email'])) {
            // D-280: each event's row in Admin › E-mail settings (bank details changed is a MUST alert).
            $kind = EmailPolicy::kindForAssociateEvent($event);
            $extra = $kind === 'bank_details_changed' && stripos($message, 'if you did not') === false
                ? "\n\nIf this wasn't you, tell us at once: reply to this e-mail or call your NexaCrest relationship manager."
                : '';
            [$subject, $body] = AssociateBrands::email($associate, 'NexaCrest associate portal — ' . self::subjectFor($event), // D-431
                "Hello {$associate['name']},\n\n{$message}{$extra}\n\nSee the details in your associate portal: " . rtrim((string) Env::get('APP_URL', ''), '/') . "/associate\n\nNexaCrest International Private Limited");
            return EmailService::sendPlainText((string) $associate['email'], $subject, $body, false, $kind, 'associate');
        }
        return false;
    }

    /** D-282: the permanent associate login page (shown on the associate page and in the invite e-mail). */
    /** The portal login page; D-431: an associate with a brand gets the brand's own login address. */
    public static function loginUrl(?array $associate = null): string
    {
        $brand = AssociateBrands::forAssociate($associate);
        return rtrim((string) Env::get('APP_URL', ''), '/') . '/associate/login' . ($brand !== null ? '/' . $brand['code'] : '');
    }

    /** D-280: whether the last invitePortal() e-mail really went out. */
    public static bool $lastInviteSent = false;

    /**
     * D-280: the staff message after a set-password link was made — "e-mailed" only
     * when it was; the link itself is shown under it with a Copy button.
     */
    public static function inviteOutcome(string $email): string
    {
        return self::$lastInviteSent
            ? "The \"set your password\" e-mail was sent to {$email}. If they did not get it, copy this link and send it yourself (WhatsApp etc.) — valid 72 hours, works once."
            : "The \"set your password\" e-mail could NOT be sent to {$email} — copy this link and send it yourself (WhatsApp etc.) — valid 72 hours, works once.";
    }

    private static function subjectFor(string $event): string
    {
        return [
            'client_accepted' => 'your client is registered', 'client_not_accepted' => 'a registration was not accepted',
            'direct_contact' => 'your client contacted us', 'order_created' => 'new order from your client',
            'commission_earned' => 'commission earned', 'payout_paid' => 'commission paid', 'payout_held' => 'commission on hold',
            'clawback' => 'commission adjustment', 'bank_changed' => 'your bank details changed', 'bank_rejected' => 'your new bank details were not accepted', 'link_changed' => 'a client link changed',
            'lock_ending' => 'your client registration ends soon', 'registration_lapsed' => 'a client is no longer linked to you', 'agreement_ending' => 'agreement ending soon', 'portal_invite' => 'your portal login link',
            'document_accepted' => 'your document was accepted', 'document_rejected' => 'please upload a document again', 'code_changed' => 'your personal code changed', 'price_ready' => 'your price is ready',
            'agreement_to_sign' => 'your agreement is ready to sign', 'agreement_signed_both' => 'your agreement is signed by both parties', 'status_changed' => 'your account status changed',
        ][$event] ?? 'update';
    }

    /** Sends (or resends) the set-password link and switches the portal on; makes the personal code if there is none. */
    public static function invitePortal(int $associateId, int $userId): string
    {
        $a = AssociateRepository::find($associateId);
        if ($a === null || empty($a['email'])) {
            throw new \RuntimeException('Enter the associate\'s e-mail first — it is their portal login.');
        }
        AssociateRepository::setFields($associateId, ['portal_enabled' => 1]);
        if (empty($a['personal_code'])) {
            AssociateCodeService::issue($associateId, (string) $a['name']);
        }
        $raw = AssociatePortalService::issueToken($associateId, 'set_password', 72 * 60);
        $link = rtrim((string) Env::get('APP_URL', ''), '/') . '/associate/set-password/' . $raw;
        // D-280: a set-password invite is a MUST e-mail (access-critical) — never held.
        // D-282: it also gives the permanent login page, for every later visit.
        [$subject, $body] = AssociateBrands::email($a, 'Your NexaCrest associate portal', self::inviteBody($a, $link)); // D-431
        self::$lastInviteSent = EmailService::sendPlainText((string) $a['email'], $subject, $body, false, 'set_password_invite', 'associate');
        AuditLogRepository::log($userId, 'ASSOCIATE_PORTAL_INVITED', 'associates', $associateId, null, null, (string) $a['email'],
            self::$lastInviteSent ? 'Set-password link e-mailed' : 'Set-password link NOT e-mailed — shown to staff to send');
        AssociateEventRepository::add($associateId, 'portal_invite', (self::$lastInviteSent ? 'Set-password link e-mailed to ' : 'Set-password link made for ') . $a['email'] . '.', null, null, null, $userId, false);
        return $link;
    }

    /** D-282: the invite e-mail text (set-password link, valid 72 hours, once; and the permanent login page). */
    public static function inviteBody(array $a, string $link): string
    {
        return "Hello {$a['name']},\n\nNexaCrest has opened your associate portal. There you can see the clients you introduced, their orders and stages, your commission and payments, and invite new clients.\n\n"
            . "Set your password within 72 hours (the link works once):\n{$link}\n\nYour login e-mail: {$a['email']}\n\n"
            . "After that, log in any time at:\n" . self::loginUrl($a) . "\n(Forgot your password later? Use \"Forgot password?\" on that page.)\n\nNexaCrest International Private Limited";
    }

    /**
     * Links a client to the associate who brought it: the buyer's own
     * registration (through a link or the personal code) or a staff link.
     * The 12-month lock starts now.
     */
    public static function linkClient(int $clientId, int $associateId, string $source, ?int $invitationId, ?string $registeredOn, ?int $userId): void
    {
        $lockUntil = date('Y-m-d', strtotime('+' . self::protectionMonths() . ' months'));
        Database::connection()->prepare('UPDATE clients SET associate_id = :a, associate_registered_on = :d, associate_locked_until = :l, associate_source = :s, associate_invitation_id = :i WHERE id = :id')
            ->execute(['a' => $associateId, 'd' => $registeredOn ?? date('Y-m-d'), 'l' => $lockUntil, 's' => $source, 'i' => $invitationId, 'id' => $clientId]);
        // D-450: an Option 2 associate's client gets the rate card in force on his registration day (it never changes after).
        $a = AssociateRepository::find($associateId);
        if (AssociateRateCard::isRateCard($a)) {
            AssociateRateCard::stampClient($clientId, $a, $registeredOn ?? date('Y-m-d'));
        }
    }

    /**
     * Owner decision 1 Nov 2026 (guarantee 3): a client's associate is changed or removed only with a written
     * reason; the associate is told at once. D-411 (24 Nov 2026): by the MD, the ED and people with
     * "Manage associate rules" (until then the MD only).
     */
    public static function canChangeLink(array $user): bool
    {
        if (SuperAdminService::isEffective((int) $user['id'])) {
            return true;
        }
        return AssociateRules::canManage($user);
    }

    /**
     * Called when an order is created: links the order to the client's associate and
     * tells them. D-245 P3: the commission level shown is provisional — it is fixed
     * on the order when its Proforma Invoice is issued (AssociateCommission::fixLevelAtPi).
     */
    public static function onOrderCreated(int $orderId): void
    {
        $order = Database::connection()->prepare('SELECT o.id, o.client_id, o.order_reference, o.status, o.is_test_data, o.is_sample_data, c.associate_id, c.company_legal_name FROM orders o JOIN clients c ON c.id = o.client_id WHERE o.id = :id');
        $order->execute(['id' => $orderId]);
        $o = $order->fetch();
        if (!$o || empty($o['associate_id'])) {
            return;
        }
        $a = AssociateRepository::find((int) $o['associate_id']);
        if ($a === null) {
            return;
        }
        [$level] = (int) ($a['no_commission'] ?? 0) === 1 ? [null] : AssociateCommission::levelForAssociate($a, $orderId);
        Database::connection()->prepare('UPDATE orders SET associate_id = :a, associate_rate_pct = :r, associate_rate_source = :s WHERE id = :id')
            ->execute(['a' => $a['id'], 'r' => $level !== null && $level['kind'] === 'pct' ? $level['value'] : null,
                's' => $level === null ? 'none' : (AssociateRateCard::isRateCard($a) ? 'rate_card' : (($a['commission_mode'] ?? 'ladder') === 'fixed' ? 'fixed' : 'ladder')), 'id' => $orderId]);
        if ((int) $o['is_test_data'] === 1 || (int) $o['is_sample_data'] === 1) {
            return;
        }
        self::notify($a, 'order_created', "New order {$o['order_reference']} from your client {$o['company_legal_name']}. "
            . ($level === null ? 'No commission applies to it.' : 'Your commission rate for now is ' . AssociateCommission::rateLabel($level) . '. It becomes final when we send the buyer the proforma invoice.'), (int) $o['client_id'], $orderId);
    }

    /**
     * After an associate payout is paid: the claw-back lines due for the same
     * associate (up to this month) are settled by deduction, and the associate
     * is told the amount, TDS and bank reference (owner rule D-212).
     */
    public static function onPayoutPaid(int $payoutId, int $userId): void
    {
        $p = IncentiveRepository::findPayout($payoutId);
        if ($p === null || $p['payee_kind'] !== 'associate') {
            return;
        }
        Database::connection()->prepare(
            "UPDATE incentive_payouts SET status = 'paid', paid_on = :d, paid_inr = amount_inr, paid_by = :u, paid_via = :via, paid_reference = :ref
              WHERE associate_id = :a AND payee_kind = 'associate' AND clawback_of_payout_id IS NOT NULL AND status = 'due' AND incentive_month <= :m"
        )->execute(['d' => $p['paid_on'], 'u' => $userId, 'via' => $p['paid_via'], 'ref' => 'Deducted from payout no. ' . $payoutId, 'a' => $p['associate_id'], 'm' => $p['incentive_month']]);
        $a = AssociateRepository::find((int) $p['associate_id']);
        $order = \App\Repositories\OrderRepository::find((int) $p['order_id']);
        if ($a !== null) {
            // Owner decision 2 Nov 2026 (D-235): gross, TDS (section and rate) and net.
            // D-330: plain words — what was paid, when, the bank reference; then the tax deducted and the GST.
            self::notify($a, 'payout_paid', 'We have paid your commission for order ' . ($order['order_reference'] ?? $p['order_id']) . ': INR ' . number_format((float) $p['paid_inr'], 2)
                . ', on ' . \App\Helpers\Dates::short((string) $p['paid_on']) . (!empty($p['paid_reference']) ? ', bank reference ' . $p['paid_reference'] : '') . '.'
                . ((float) ($p['tds_inr'] ?? 0) > 0 ? ' Before tax it was INR ' . number_format((float) $p['paid_inr'] + (float) $p['tds_inr'], 2) . '; we deducted INR ' . number_format((float) $p['tds_inr'], 2)
                    . ' tax (TDS' . (!empty($p['tds_section']) ? ', Income Tax Act section ' . $p['tds_section'] : '') . (!empty($p['tds_rate']) ? ', ' . AssociateTds::pct((float) $p['tds_rate']) : '') . ').' : '')
                . ((float) ($p['gst_inr'] ?? 0) > 0 ? ' We also paid GST of INR ' . number_format((float) $p['gst_inr'], 2) . ' on your tax invoice.' : ''), null, (int) $p['order_id'], null, $userId);
        }
    }

    /** Daily: protection and agreement reminders (30 and 7 days), expired links. */
    public static function dailyReminders(?string $today = null): int
    {
        $today ??= date('Y-m-d');
        AssociateInvitationRepository::expireOld();
        // D-245 P3: registrations past their period with no order from the buyer lapse (unlinked, associate told).
        $sent = AssociateCommission::lapseRegistrations($today);
        foreach ([30, 7] as $days) {
            $day = date('Y-m-d', strtotime("{$today} +{$days} days"));
            $stmt = Database::connection()->prepare(
                "SELECT c.id, c.company_legal_name, c.associate_id, c.associate_locked_until FROM clients c
                  WHERE c.associate_id IS NOT NULL AND c.associate_locked_until = :d
                    AND NOT EXISTS (SELECT 1 FROM orders o WHERE o.client_id = c.id AND o.status NOT IN ('cancelled', 'lost'))"
            );
            $stmt->execute(['d' => $day]);
            foreach ($stmt->fetchAll() as $c) {
                $a = AssociateRepository::find((int) $c['associate_id']);
                if ($a !== null && !AssociateEventRepository::hasEvent((int) $a['id'], "lock_ending_{$days}", (int) $c['id'], null)) {
                    self::notify($a, 'lock_ending', "{$c['company_legal_name']} stays your client only until " . \App\Helpers\Dates::short((string) $c['associate_locked_until']) . " ({$days} days from now). They have not ordered yet. If you need more time, ask your relationship manager.", (int) $c['id']);
                    AssociateEventRepository::add((int) $a['id'], "lock_ending_{$days}", "Reminder sent ({$days} days).", (int) $c['id'], null, null, null, false);
                    $sent++;
                }
            }
            $stmt = Database::connection()->prepare("SELECT * FROM associates WHERE agreement_ends_on = :d AND status = 'active'");
            $stmt->execute(['d' => $day]);
            foreach ($stmt->fetchAll() as $a) {
                if (!AssociateEventRepository::hasEvent((int) $a['id'], "agreement_ending_{$days}", null, null)) {
                    self::notify($a, 'agreement_ending', "Your associate agreement ends on " . \App\Helpers\Dates::short($day) . " ({$days} days). Your relationship manager will contact you about renewal.");
                    AssociateEventRepository::add((int) $a['id'], "agreement_ending_{$days}", "Reminder sent ({$days} days).", null, null, null, null, false);
                    $sent++;
                }
            }
        }
        return $sent;
    }
}
