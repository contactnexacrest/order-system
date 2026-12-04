<?php

declare(strict_types=1);

namespace App\Services;

use App\Config\Database;
use App\Repositories\AssociateEventRepository;
use App\Repositories\AssociateInvitationRepository;
use App\Repositories\AssociateRepository;
use App\Repositories\AuditLogRepository;

/**
 * Owner decision 1 Nov 2026 (AS-5): how a buyer an associate introduced
 * registers. The buyer fills in the quotation form themselves, with their
 * own details, through the associate's one-off link (/invite/{token}) or
 * personal code (?code=NXA-…), verifies their e-mail with a code and
 * confirms "X introduced us". Staff accept it; the first completed
 * registration of a company wins; the company then stays the associate's
 * for the protection months, however it comes back (guarantees 1–2).
 */
final class AssociateIntakeService
{
    public const SESSION_KEY = '_intake_verify_id';

    /**
     * Who introduced the buyer, from a link token or a personal code.
     *
     * Owner decision 4 Nov 2026 (A6): a buyer never sees an error caused by
     * an associate code or link. When the code or link cannot be applied —
     * unknown or mistyped, an old code staff blocked, a link that expired or
     * was used, an associate who is suspended or ended —
     * the buyer carries on as a direct buyer with no hint, and 'note' tells
     * staff on the intake review what was given and why it was not applied.
     * 'error' is kept for callers and is always null.
     * @return array{associate: ?array, invitation: ?array, error: null, note: ?string}
     */
    public static function introducer(?string $code, ?string $token): array
    {
        $code = trim((string) $code);
        $token = trim((string) $token);
        $none = static fn (string $note): array => ['associate' => null, 'invitation' => null, 'error' => null, 'note' => mb_substr($note, 0, 500)];
        if ($token !== '') {
            $given = 'Invitation link ' . mb_substr($token, 0, 12) . '…';
            $inv = AssociateInvitationRepository::findByToken($token);
            if ($inv === null || $inv['kind'] !== 'client_link') {
                return $none("{$given} given but not applied: the link is not valid.");
            }
            $a = AssociateRepository::find((int) $inv['associate_id']);
            $who = $a !== null ? " (associate {$a['name']})" : '';
            if (!AssociateInvitationRepository::isUsable($inv)) {
                return $none("{$given}{$who} given but not applied: the link expired or was already used.");
            }
            $why = self::notActiveReason($a);
            if ($why !== null) {
                return $none("{$given}{$who} given but not applied: {$why}.");
            }
            return ['associate' => $a, 'invitation' => $inv, 'error' => null, 'note' => null];
        }
        if ($code !== '') {
            $given = 'Associate code ' . mb_substr(AssociateCodeService::normalise($code), 0, 40);
            if (!AssociateCodeService::isValid($code)) {
                return $none("{$given} given but not applied: the code is not valid (mistyped?).");
            }
            $a = AssociateCodeService::resolve($code);
            if ($a === null) {
                $old = AssociateRepository::findByRetiredCode(AssociateCodeService::normalise($code));
                return $none($old !== null
                    ? "{$given} given but not applied: it is an old code of associate {$old['name']} that NexaCrest blocked."
                    : "{$given} given but not applied: no associate has this code.");
            }
            $why = self::notActiveReason($a);
            if ($why !== null) {
                return $none("{$given} (associate {$a['name']}) given but not applied: {$why}.");
            }
            return ['associate' => $a, 'invitation' => null, 'error' => null, 'note' => null, 'code' => AssociateCodeService::normalise($code)];
        }
        return ['associate' => null, 'invitation' => null, 'error' => null, 'note' => null];
    }

    /** Why an associate cannot bring a new client right now, or null when they can. */
    private static function notActiveReason(?array $a): ?string
    {
        if ($a === null) {
            return 'the associate no longer exists';
        }
        if ($a['status'] === 'invited') { // D-459: his code and links work once his signed agreement is accepted
            return 'the associate is not active yet';
        }
        if ($a['status'] !== 'active') {
            return 'the associate is ' . str_replace('_', ' ', (string) $a['status']);
        }
        return null;
    }

    /** A6: keeps on the submission what code/link the buyer gave and why it was not applied. */
    public static function recordNote(int $submissionId, ?string $note): void
    {
        if ($note === null || $note === '') {
            return;
        }
        Database::connection()->prepare('UPDATE client_intake_submissions SET associate_note = :n WHERE id = :id')->execute(['n' => $note, 'id' => $submissionId]);
    }

    /** Ties a new submission to the associate (not yet confirmed) and e-mails the buyer a 6-digit code. Returns the code. */
    public static function attach(int $submissionId, array $associate, ?array $invitation, string $company, string $country, string $email, bool $confirmed, ?string $website, ?string $code = null): string
    {
        // A buyer registration link was already taken for this registration (claimLink); a personal code gets a row of its own,
        // remembering which code the buyer used ("came via", D-254).
        $invId = $invitation !== null ? (int) $invitation['id'] : AssociateInvitationRepository::createForCode((int) $associate['id'], $company, $country, $code);
        Database::connection()->prepare(
            'UPDATE client_intake_submissions SET associate_id = :a, associate_invitation_id = :i, introduction_confirmed = :c, website = :w WHERE id = :id'
        )->execute(['a' => $associate['id'], 'i' => $invId, 'c' => $confirmed ? 1 : 0, 'w' => $website, 'id' => $submissionId]);
        if ($invitation === null) {
            AssociateInvitationRepository::setStatus($invId, 'opened', ['submission_id' => $submissionId]);
        }
        // D-463 (owner 4 Dec 2026): no code — the request counts at once; the e-mail carries a one-click confirm link.
        AssociateInvitationRepository::setStatus($invId, 'registered');
        AssociateEventRepository::add((int) $associate['id'], 'registered_client',
            "{$company} sent a quotation request through your " . ($invitation === null ? 'personal code' : 'link') . '. NexaCrest is preparing the quotation.',
            null, null, $invId, null, true);
        return self::sendConfirmLink($submissionId, $email);
    }

    /**
     * D-463: e-mails the buyer a one-click "Yes, this is my request" link (it never expires; nothing waits for it).
     * Returns the raw token (shown on screen in local dev only).
     */
    public static function sendConfirmLink(int $submissionId, string $email): string
    {
        $token = bin2hex(random_bytes(24));
        Database::connection()->prepare('UPDATE client_intake_submissions SET email_confirm_token_hash = :h, confirm_sent_count = confirm_sent_count + 1, confirm_sent_at = NOW() WHERE id = :id')
            ->execute(['h' => hash('sha256', $token), 'id' => $submissionId]);
        $url = rtrim((string) \App\Config\Env::get('APP_URL', ''), '/') . '/quotation-details/confirm/' . $token;
        EmailService::sendPlainText($email, 'NexaCrest — we received your quotation request',
            "Hello,\n\nThank you — we have received your quotation request and are preparing your quotation.\n\nPlease confirm it is your request with one click:\n{$url}\n\nNexaCrest International Private Limited", true, 'quote_verification_code', 'buyer');
        return $token;
    }

    /** D-463: the buyer clicked the confirm link. Returns the submission, or null for an unknown link. */
    public static function confirmByLink(string $token): ?array
    {
        if (!preg_match('/^[0-9a-f]{48}$/', $token)) {
            return null;
        }
        $stmt = Database::connection()->prepare('SELECT * FROM client_intake_submissions WHERE email_confirm_token_hash = :h LIMIT 1');
        $stmt->execute(['h' => hash('sha256', $token)]);
        $s = $stmt->fetch();
        if (!$s) {
            return null;
        }
        if (empty($s['email_verified_at'])) {
            // An e-mail the associate changed is still checked by staff (D-463): the click is noted but does not count as verified.
            if ((int) ($s['email_changed_by_associate'] ?? 0) === 1) {
                AuditLogRepository::log(null, 'CLIENT_INTAKE_LINK_CLICKED_AFTER_ASSOCIATE_CHANGE', 'client_intake_submissions', (int) $s['id']);
            } else {
                Database::connection()->prepare('UPDATE client_intake_submissions SET email_verified_at = NOW() WHERE id = :id')->execute(['id' => (int) $s['id']]);
                AuditLogRepository::log(null, 'CLIENT_INTAKE_EMAIL_VERIFIED', 'client_intake_submissions', (int) $s['id'], 'email_verified_at', null, 'link');
            }
        }
        return $s;
    }

    /** D-463: staff accept without the buyer's click after their own check (phone / e-mail reply), with a note. */
    public static function recordStaffCheck(int $submissionId, string $note, int $userId): ?string
    {
        $note = trim($note);
        if (mb_strlen($note) < 10 || mb_strlen($note) > 300) {
            return 'Say how you confirmed the buyer (10 to 300 characters), e.g. "Called +44 20 … and spoke to the buyer".';
        }
        Database::connection()->prepare('UPDATE client_intake_submissions SET staff_checked_by = :u, staff_checked_at = NOW(), staff_check_note = :n WHERE id = :id')
            ->execute(['u' => $userId, 'n' => $note, 'id' => $submissionId]);
        AuditLogRepository::log($userId, 'CLIENT_INTAKE_STAFF_CHECKED', 'client_intake_submissions', $submissionId, 'staff_check_note', null, $note);
        return null;
    }

    /** D-463: true when an associate's buyer still needs the staff check before acceptance. */
    public static function needsStaffCheck(array $s): bool
    {
        return !empty($s['associate_id']) && (empty($s['email_verified_at']) || (int) ($s['email_changed_by_associate'] ?? 0) === 1) && empty($s['staff_checked_at']);
    }

    /** QA Round 8, R8-N04: the message when a one-off link was already used by another registration. */
    public const LINK_USED = 'This invitation link has expired or was already used. Ask the person who sent it for a new one, or send your request without it.';

    public static function sendEmailCode(int $submissionId, string $email): string
    {
        $code = (string) random_int(100000, 999999);
        Database::connection()->prepare('UPDATE client_intake_submissions SET email_code_hash = :h, email_code_expires_at = DATE_ADD(NOW(), INTERVAL 30 MINUTE) WHERE id = :id')
            ->execute(['h' => hash('sha256', $code), 'id' => $submissionId]);
        EmailService::sendPlainText($email, 'NexaCrest — your verification code',
            "Hello,\n\nYour code to confirm your quotation request with NexaCrest: {$code}\n\nIt is valid for 30 minutes.\n\nNexaCrest International Private Limited", true, 'quote_verification_code', 'buyer'); // QA batch 3 MAIL-13: a one-time code is security mail
        return $code;
    }

    public static function submission(int $id): ?array
    {
        $stmt = Database::connection()->prepare('SELECT s.*, a.name AS associate_name FROM client_intake_submissions s LEFT JOIN associates a ON a.id = s.associate_id WHERE s.id = :id');
        $stmt->execute(['id' => $id]);
        return $stmt->fetch() ?: null;
    }

    /**
     * The buyer's e-mail code and their answer to "X introduced us".
     * @return string|null an error, or null when verified
     */
    public static function verify(int $submissionId, string $code, bool $confirmed): ?string
    {
        $s = self::submission($submissionId);
        if ($s === null || $s['status'] !== 'pending' || empty($s['associate_id'])) {
            return 'This request cannot be confirmed any more.';
        }
        if (!empty($s['email_verified_at'])) {
            return null;
        }
        if (empty($s['email_code_hash']) || strtotime((string) $s['email_code_expires_at']) < time()) {
            return 'The code has expired — we sent you a new one.';
        }
        if (!hash_equals((string) $s['email_code_hash'], hash('sha256', trim($code)))) {
            return 'That code is not correct.';
        }
        $pdo = Database::connection();
        $pdo->prepare('UPDATE client_intake_submissions SET email_verified_at = NOW(), email_code_hash = NULL, introduction_confirmed = :c WHERE id = :id')
            ->execute(['c' => $confirmed ? 1 : 0, 'id' => $submissionId]);
        $a = AssociateRepository::find((int) $s['associate_id']);
        if (!empty($s['associate_invitation_id'])) {
            AssociateInvitationRepository::setStatus((int) $s['associate_invitation_id'], 'registered');
        }
        if ($a !== null) {
            AssociateEventRepository::add((int) $a['id'], $confirmed ? 'registered_client' : 'not_confirmed',
                $confirmed ? "{$s['company_legal_name']} registered through your " . (empty($s['associate_invitation_id']) || (AssociateInvitationRepository::find((int) $s['associate_invitation_id'])['kind'] ?? '') === 'personal_code' ? 'personal code' : 'link') . ' and confirmed you introduced them. NexaCrest will now check the registration.'
                    : "{$s['company_legal_name']} registered through your link or code but did not confirm that you introduced them.",
                null, null, !empty($s['associate_invitation_id']) ? (int) $s['associate_invitation_id'] : null, null, true);
        }
        AuditLogRepository::log(null, 'CLIENT_INTAKE_EMAIL_VERIFIED', 'client_intake_submissions', $submissionId, 'introduction_confirmed', null, $confirmed ? '1' : '0');
        return null;
    }

    /**
     * Guarantee 2: a buyer who comes back without the associate is still
     * recognised. Notifies the associate and staff; returns the matched
     * client (with associate) or null.
     */
    public static function directContactCheck(int $submissionId, array $data): ?array
    {
        $match = AssociateMatchService::associatedClient($data['company_legal_name'] ?? null, $data['vat_eori_tax_no'] ?? null, $data['email'] ?? null, $data['phone'] ?? null);
        if ($match === null) {
            return null;
        }
        $a = AssociateRepository::find((int) $match['associate_id']);
        if ($a !== null) {
            AssociateService::notify($a, 'direct_contact', "Your client {$match['company_legal_name']} sent us a new enquiry directly. It stays your client; NexaCrest has noted it.", (int) $match['id']);
        }
        AuditLogRepository::log(null, 'ASSOCIATE_DIRECT_CONTACT', 'client_intake_submissions', $submissionId, 'associate_id', null, (string) $match['associate_id']);
        return $match;
    }

    /**
     * What staff see on the review queue for a submission: who introduced
     * it, whether the buyer verified and confirmed, warnings, and an
     * associate client it matches.
     * @return array{associate: ?string, verified: bool, confirmed: bool, flags: list<string>, matched: ?array}
     */
    public static function reviewInfo(array $s): array
    {
        $flags = [];
        $a = !empty($s['associate_id']) ? AssociateRepository::find((int) $s['associate_id']) : null;
        if ($a !== null) {
            $flags = AssociateMatchService::contactFlags($a, $s['email'] ?? null, $s['phone'] ?? null, $s['website'] ?? null);
            if ((int) ($s['email_changed_by_associate'] ?? 0) === 1 && empty($s['staff_checked_at'])) {
                $flags[] = 'The associate changed the buyer\'s e-mail — confirm the buyer yourself before accepting.';
            } elseif (empty($s['email_verified_at']) && empty($s['staff_checked_at'])) {
                $flags[] = 'The buyer has not clicked the confirm link yet — you can still accept after confirming the buyer yourself.';
            } elseif (!empty($s['staff_checked_at'])) {
                $flags[] = 'Confirmed by staff: ' . (string) $s['staff_check_note'];
            } elseif ((int) $s['introduction_confirmed'] !== 1) {
                $flags[] = 'The buyer did not confirm that this associate introduced them — accepting does not link them.';
            }
        }
        // QA Round 8, R8-N04: a link made for one company, used by another.
        $inv = !empty($s['associate_invitation_id']) ? AssociateInvitationRepository::find((int) $s['associate_invitation_id']) : null;
        if ($inv !== null && $inv['kind'] === 'client_link' && AssociateMatchService::normaliseName((string) $inv['company_name']) !== AssociateMatchService::normaliseName((string) ($s['company_legal_name'] ?? ''))) {
            $flags[] = "The associate made this link for {$inv['company_name']}, but the buyer registered as " . ($s['company_legal_name'] ?? '') . '.';
        }
        // A6: a code or link the buyer gave that was not applied — staff decide.
        if (!empty($s['associate_note'])) {
            $flags[] = (string) $s['associate_note'];
        }
        $matched = AssociateMatchService::associatedClient($s['company_legal_name'] ?? null, $s['vat_eori_tax_no'] ?? null, $s['email'] ?? null, $s['phone'] ?? null);
        if ($matched !== null) {
            $flags[] = "Same company as {$matched['company_legal_name']}, already the client of associate {$matched['associate_name']}.";
        }
        return ['associate' => $a['name'] ?? null, 'verified' => !empty($s['email_verified_at']), 'confirmed' => (int) ($s['introduction_confirmed'] ?? 0) === 1, 'flags' => $flags, 'matched' => $matched];
    }

    /**
     * Before staff accept: an associate-referred submission must be verified,
     * and the earliest completed registration of the same company goes first.
     * @return string|null the reason it cannot be accepted yet
     */
    public static function acceptBlocker(array $s): ?string
    {
        if (empty($s['associate_id'])) {
            return null;
        }
        if (self::needsStaffCheck($s)) {
            return 'The buyer has not clicked the confirm link yet — tick "I confirmed this buyer by phone / e-mail reply" and say how, then accept.';
        }
        // D-463: between two associates the request submitted first counts.
        $stmt = Database::connection()->prepare(
            "SELECT id, company_legal_name, vat_eori_tax_no, email, phone, associate_id FROM client_intake_submissions
              WHERE status = 'pending' AND id <> :id AND associate_id IS NOT NULL AND (submitted_at < :v OR (submitted_at = :v2 AND id < :id2))"
        );
        $stmt->execute(['id' => $s['id'], 'v' => $s['submitted_at'], 'v2' => $s['submitted_at'], 'id2' => $s['id']]);
        foreach ($stmt->fetchAll() as $o) {
            if ((int) $o['associate_id'] !== (int) $s['associate_id'] && AssociateMatchService::sameCompany($s['company_legal_name'], $s['vat_eori_tax_no'], $s['email'], $s['phone'], $o['company_legal_name'], $o['vat_eori_tax_no'], $o['email'], $o['phone'])) {
                return 'Another associate\'s request for the same company was sent earlier (request no. ' . $o['id'] . ') — the first request counts, so decide that one first.';
            }
        }
        return null;
    }

    /** After the client is created from the submission: links the associate (or tells them why not). Returns a note for staff. */
    public static function onAccepted(array $s, int $clientId, int $userId): ?string
    {
        if (empty($s['associate_id'])) {
            return null;
        }
        $a = AssociateRepository::find((int) $s['associate_id']);
        if ($a === null) {
            return null;
        }
        $invId = !empty($s['associate_invitation_id']) ? (int) $s['associate_invitation_id'] : null;
        $inv = $invId !== null ? AssociateInvitationRepository::find($invId) : null;
        // QA Round 8, R8-N04: a link belongs to the one registration that took it.
        if ($inv !== null && (int) ($inv['submission_id'] ?? 0) !== (int) $s['id']) {
            return 'Not linked to the associate: their invitation link was used by another registration.';
        }
        $already = AssociateMatchService::associatedClient($s['company_legal_name'], $s['vat_eori_tax_no'], $s['email'], $s['phone']);
        if ($already !== null && (int) $already['id'] !== $clientId && (int) $already['associate_id'] !== (int) $a['id']) {
            if ($invId !== null) {
                AssociateInvitationRepository::setStatus($invId, 'not_accepted', ['client_id' => $clientId]);
            }
            AssociateService::notify($a, 'client_not_accepted', "{$s['company_legal_name']} was already registered as another associate's client, so it is not linked to you.", null, null, $invId, $userId);
            return 'Not linked to the associate: the company is already another associate\'s client.';
        }
        if ((int) $s['introduction_confirmed'] !== 1) {
            if ($invId !== null) {
                AssociateInvitationRepository::setStatus($invId, 'not_accepted', ['client_id' => $clientId]);
            }
            AssociateService::notify($a, 'client_not_accepted', "{$s['company_legal_name']} did not confirm that you introduced them, so it is not linked to you. Talk to your relationship manager if this is wrong.", null, null, $invId, $userId);
            return 'Not linked to the associate: the buyer did not confirm the introduction.';
        }
        $source = ($inv['kind'] ?? 'personal_code') === 'client_link' ? 'link' : 'code';
        AssociateService::linkClient($clientId, (int) $a['id'], $source, $invId, date('Y-m-d'), $userId);
        if ($invId !== null) {
            AssociateInvitationRepository::setStatus($invId, 'accepted', ['client_id' => $clientId]);
        }
        AuditLogRepository::log($userId, 'ASSOCIATE_CLIENT_LINKED', 'clients', $clientId, 'associate_id', null, (string) $a['id']);
        $until = date('Y-m-d', strtotime('+' . AssociateService::protectionMonths() . ' months'));
        AssociateService::notify($a, 'client_accepted', "{$s['company_legal_name']} is now registered as your client. Once they place an order, they stay your client while your agreement runs; if they place no order by " . \App\Helpers\Dates::short($until)
            . ', the registration ends. You can see them in the portal (My clients).', $clientId, null, $invId, $userId);
        return "Linked to associate {$a['name']} — protected until " . \App\Helpers\Dates::short($until) . '.';
    }

    public static function onRejected(array $s, string $reason, int $userId): void
    {
        if (empty($s['associate_id'])) {
            return;
        }
        $a = AssociateRepository::find((int) $s['associate_id']);
        if (!empty($s['associate_invitation_id'])) {
            AssociateInvitationRepository::setStatus((int) $s['associate_invitation_id'], 'not_accepted');
        }
        if ($a !== null) {
            AssociateService::notify($a, 'client_not_accepted', "The registration of {$s['company_legal_name']} was not accepted: {$reason}", null, null, !empty($s['associate_invitation_id']) ? (int) $s['associate_invitation_id'] : null, $userId);
        }
    }
}
