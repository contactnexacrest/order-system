<?php

declare(strict_types=1);

namespace App\Services;

use App\Config\Database;
use App\Repositories\AssociateEventRepository;
use App\Repositories\AssociateInvitationRepository;
use App\Repositories\AuditLogRepository;
use App\Repositories\NotificationRepository;

/**
 * Owner decision D-463 (4 Dec 2026): an associate is never stuck watching his client in a list. Every entry under
 * "My buyer registration links and codes used" shows what is happening, and he can act: resend the confirmation e-mail,
 * correct the buyer's e-mail, send a new link, and ask NexaCrest (remind / look again / help). Every action is logged and
 * staff are told; the buyer never sees an error (D-246). Node twin: src/services/associateClientHelp.js.
 */
final class AssociateClientHelp
{
    /** Minutes between two confirmation e-mails, and how many resends after the first. */
    public const RESEND_MINUTES = 10;
    public const MAX_RESENDS = 5;
    /** Asks per entry per day. */
    public const MAX_ASKS_PER_DAY = 3;

    public const ASK_REASONS = [
        'remind' => 'Please remind — no reply yet',
        'look_again' => 'Please look at this request again',
        'help' => 'Please help with this client',
    ];

    /** The request (client_intake_submissions row) behind an entry, if any. */
    public static function submissionFor(array $inv): ?array
    {
        if (empty($inv['submission_id'])) {
            return null;
        }
        $stmt = Database::connection()->prepare('SELECT * FROM client_intake_submissions WHERE id = :id');
        $stmt->execute(['id' => (int) $inv['submission_id']]);
        return $stmt->fetch() ?: null;
    }

    /**
     * What the associate sees on an entry and what he can do.
     * @return array{label: string, detail: ?string, actions: list<string>}
     */
    public static function state(array $inv): array
    {
        $s = self::submissionFor($inv);
        $actions = ['ask'];
        if ($s !== null) {
            if ($s['status'] === 'converted') {
                return ['label' => 'Accepted — your client', 'detail' => null, 'actions' => $actions];
            }
            if ($s['status'] === 'rejected') {
                return ['label' => 'Not accepted', 'detail' => (string) ($s['rejection_reason'] ?? ''), 'actions' => $actions];
            }
            $unconfirmed = empty($s['email_verified_at']) && empty($s['staff_checked_at']);
            if ($unconfirmed) {
                array_unshift($actions, 'resend', 'email');
            }
            return ['label' => 'Request received — NexaCrest is preparing the quotation',
                'detail' => $unconfirmed ? 'The buyer has not clicked the confirmation link in our e-mail yet (sent to ' . $s['email'] . '). That does not stop anything.' : null,
                'actions' => $actions];
        }
        $usable = AssociateInvitationRepository::isUsable($inv);
        if (in_array($inv['status'], ['expired', 'cancelled', 'not_accepted'], true) || ($inv['kind'] === 'client_link' && !$usable)) {
            array_unshift($actions, 'new_link');
            return ['label' => $inv['status'] === 'cancelled' ? 'Link cancelled' : 'Link expired — not used', 'detail' => null, 'actions' => $actions];
        }
        return ['label' => $inv['status'] === 'opened' ? 'The buyer opened the link — request not sent yet' : 'Link sent — not used yet', 'detail' => null, 'actions' => $actions];
    }

    /** The entry if it is his, else null. */
    private static function own(array $a, int $invId): ?array
    {
        $inv = AssociateInvitationRepository::find($invId);
        return $inv !== null && (int) $inv['associate_id'] === (int) $a['id'] ? $inv : null;
    }

    private static function tellStaff(array $a, string $message): void
    {
        NotificationRepository::notifyRouted(\App\Repositories\PermissionRepository::usersWithPermission('manage_associates'), StaffRouting::forAssociate($a),
            'associate_client_help', null, mb_substr($message, 0, 500));
    }

    /** Resends the one-click confirmation e-mail to the buyer. @return array{0: bool, 1: string} [ok, message] */
    public static function resendConfirmation(array $a, int $invId): array
    {
        $inv = self::own($a, $invId);
        $s = $inv !== null ? self::submissionFor($inv) : null;
        if ($s === null || $s['status'] !== 'pending' || !in_array('resend', self::state($inv)['actions'], true)) {
            return [false, 'There is nothing to resend for this entry.'];
        }
        if ((int) $s['confirm_sent_count'] > self::MAX_RESENDS) {
            return [false, 'The confirmation e-mail was already sent ' . (int) $s['confirm_sent_count'] . ' times. Please check the buyer\'s e-mail address, or ask NexaCrest.'];
        }
        if (!empty($s['confirm_sent_at']) && strtotime((string) $s['confirm_sent_at']) > time() - self::RESEND_MINUTES * 60) {
            return [false, 'The confirmation e-mail was sent less than ' . self::RESEND_MINUTES . ' minutes ago — please wait a little before sending it again.'];
        }
        AssociateIntakeService::sendConfirmLink((int) $s['id'], (string) $s['email']);
        AssociateEventRepository::add((int) $a['id'], 'client_help', "You resent the confirmation e-mail to {$s['company_legal_name']} ({$s['email']}).", null, null, $invId, null, false);
        AuditLogRepository::log(null, 'ASSOCIATE_RESENT_BUYER_CONFIRMATION', 'client_intake_submissions', (int) $s['id'], 'email', null, (string) $s['email']);
        return [true, 'The confirmation e-mail was sent again to ' . $s['email'] . '.'];
    }

    /** Corrects the buyer's e-mail on a pending request; staff then confirm the buyer themselves. @return array{0: bool, 1: string} */
    public static function correctBuyerEmail(array $a, int $invId, string $email): array
    {
        $inv = self::own($a, $invId);
        $s = $inv !== null ? self::submissionFor($inv) : null;
        $email = strtolower(trim($email));
        if ($s === null || $s['status'] !== 'pending' || !in_array('email', self::state($inv)['actions'], true)) {
            return [false, 'The e-mail can only be corrected while the request waits for the buyer\'s confirmation.'];
        }
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($email) > 190) {
            return [false, 'Enter the buyer\'s e-mail address, e.g. purchase@buyer-company.com.'];
        }
        if ($email === strtolower((string) $s['email'])) {
            return [false, 'That is already the e-mail on the request.'];
        }
        Database::connection()->prepare('UPDATE client_intake_submissions SET email = :e, email_changed_by_associate = 1, email_verified_at = NULL WHERE id = :id')
            ->execute(['e' => $email, 'id' => (int) $s['id']]);
        AssociateIntakeService::sendConfirmLink((int) $s['id'], $email);
        AuditLogRepository::log(null, 'ASSOCIATE_CHANGED_BUYER_EMAIL', 'client_intake_submissions', (int) $s['id'], 'email', (string) $s['email'], $email, 'Changed by associate ' . $a['name']);
        AssociateEventRepository::add((int) $a['id'], 'client_help', "You corrected the e-mail of {$s['company_legal_name']} to {$email}; we sent the confirmation e-mail there.", null, null, $invId, null, false);
        self::tellStaff($a, "Associate {$a['name']} corrected the buyer's e-mail on the quotation request of {$s['company_legal_name']} ({$s['email']} → {$email}). Please confirm the buyer before accepting.");
        return [true, 'Saved — the confirmation e-mail went to ' . $email . '. NexaCrest will also check the buyer.'];
    }

    /** Makes a new buyer registration link for the same company (for an expired or cancelled one). @return array{0: bool, 1: string, 2: ?string} [ok, message, link] */
    public static function newLink(array $a, int $invId): array
    {
        $inv = self::own($a, $invId);
        if ($inv === null || !in_array('new_link', self::state($inv)['actions'], true)) {
            return [false, 'A new link is only needed when the old one expired or was cancelled.', null];
        }
        if ($a['status'] !== 'active') {
            return [false, 'You can invite clients once your account is active.', null];
        }
        $new = AssociateInvitationRepository::createLink((int) $a['id'], (string) $inv['company_name'], (string) ($inv['country'] ?? ''));
        AssociateEventRepository::add((int) $a['id'], 'link_created', "New buyer registration link created for {$inv['company_name']} (the earlier one had expired or was cancelled).", null, null, (int) $new['id'], null, false);
        return [true, "A new buyer registration link for {$inv['company_name']} is ready — copy it below and send it to your buyer.",
            rtrim((string) \App\Config\Env::get('APP_URL', ''), '/') . '/invite/' . $new['token']];
    }

    /** Asks NexaCrest about this client: a message to his relationship manager, tied to the entry. @return array{0: bool, 1: string} */
    public static function ask(array $a, int $invId, string $reason, string $note): array
    {
        $inv = self::own($a, $invId);
        $note = trim($note);
        if ($inv === null) {
            return [false, 'Entry not found.'];
        }
        if (!isset(self::ASK_REASONS[$reason])) {
            return [false, 'Choose what you need from NexaCrest.'];
        }
        if (mb_strlen($note) > 1000) {
            return [false, 'The note can be up to 1,000 characters.'];
        }
        $stmt = Database::connection()->prepare("SELECT COUNT(*) FROM audit_log WHERE action_type = 'ASSOCIATE_ASKED_ABOUT_CLIENT' AND entity_type = 'associate_invitations' AND entity_id = :i AND created_at > DATE_SUB(NOW(), INTERVAL 1 DAY)");
        $stmt->execute(['i' => $invId]);
        if ((int) $stmt->fetchColumn() >= self::MAX_ASKS_PER_DAY) {
            return [false, 'You already asked about this client ' . self::MAX_ASKS_PER_DAY . ' times today — your relationship manager will reply in Messages.'];
        }
        $body = 'About ' . $inv['company_name'] . ': ' . self::ASK_REASONS[$reason] . '.' . ($note !== '' ? ' ' . $note : '');
        AssociateEventRepository::addMessage((int) $a['id'], true, null, $body);
        foreach (StaffRouting::forAssociate($a) as $uid) {
            NotificationRepository::create($uid, null, 'associate_message', null, mb_substr(($reason === 'remind' ? 'URGENT — ' : '') . "Associate {$a['name']}: {$body}", 0, 500));
        }
        AuditLogRepository::log(null, 'ASSOCIATE_ASKED_ABOUT_CLIENT', 'associate_invitations', $invId, 'reason', null, $reason, $note !== '' ? mb_substr($note, 0, 300) : null);
        return [true, 'Sent to your relationship manager — the reply comes in Messages.'];
    }
}
