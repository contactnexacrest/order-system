<?php

declare(strict_types=1);

namespace App\Services;

use App\Config\Database;
use App\Config\Env;
use App\Helpers\Dates;
use App\Repositories\AssociateEventRepository;
use App\Repositories\AssociateInvitationRepository;
use App\Repositories\AuditLogRepository;

/**
 * D-483 (owner 4 Dec 2026: "we must need to see the links he generated ... and if needed we can extend the expiry or
 * expire sooner"; mockups docs/mockups/2026-12-04-d483-staff-buyer-links approved): on the staff associate page, every
 * buyer registration link with the status he sees, his question to NexaCrest, Copy link (the same link), Change expiry
 * (tomorrow to 90 days from today) and End this link now — each with a reason, audited, and a portal notice to him.
 * Node twin: services/associateStaffLinks.js.
 */
final class AssociateStaffLinks
{
    public const MAX_DAYS = 90;

    /** @return list<array<string,mixed>> */
    public static function rows(array $a): array
    {
        $rows = [];
        $asked = self::latestAsks((int) $a['id']);
        foreach (AssociateInvitationRepository::forAssociate((int) $a['id']) as $inv) {
            if ($inv['kind'] !== 'client_link') {
                continue;
            }
            $st = AssociateClientHelp::state($inv);
            $used = !empty($inv['submission_id']) || !in_array($inv['status'], ['created', 'opened', 'expired'], true);
            $rows[] = [
                'id' => (int) $inv['id'], 'created' => Dates::short(substr((string) $inv['created_at'], 0, 10)),
                'company' => (string) $inv['company_name'], 'country' => (string) ($inv['country'] ?? ''), 'email' => (string) ($inv['buyer_email'] ?? ''),
                'status' => (string) $st['label'], 'detail' => $st['detail'] ?? null,
                'expires' => $inv['expires_at'] ? Dates::short(substr((string) $inv['expires_at'], 0, 10)) : '—',
                'expires_on' => $inv['expires_at'] ? substr((string) $inv['expires_at'], 0, 10) : '',
                'url' => rtrim((string) Env::get('APP_URL', ''), '/') . '/invite/' . $inv['token'],
                'changeable' => !$used, 'endable' => AssociateInvitationRepository::isUsable($inv),
                'asked' => !$used || $inv['status'] === 'registered' ? ($asked[(int) $inv['id']] ?? null) : null,
            ];
        }
        return $rows;
    }

    /** @return array<int,string> invitation id => "Please help with this client — 04 Dec 2026" (his latest question) */
    private static function latestAsks(int $associateId): array
    {
        $stmt = Database::connection()->prepare("SELECT l.entity_id, l.new_value, l.created_at FROM audit_log l JOIN associate_invitations i ON i.id = l.entity_id
            WHERE l.action_type = 'ASSOCIATE_ASKED_ABOUT_CLIENT' AND l.entity_type = 'associate_invitations' AND i.associate_id = :a ORDER BY l.id");
        $stmt->execute(['a' => $associateId]);
        $out = [];
        foreach ($stmt->fetchAll() as $r) {
            $out[(int) $r['entity_id']] = (AssociateClientHelp::ASK_REASONS[(string) $r['new_value']] ?? 'Asked NexaCrest') . ' — ' . Dates::short(substr((string) $r['created_at'], 0, 10));
        }
        return $out;
    }

    private static function find(array $a, int $invId): ?array
    {
        $inv = AssociateInvitationRepository::find($invId);
        return $inv !== null && (int) $inv['associate_id'] === (int) $a['id'] && $inv['kind'] === 'client_link' ? $inv : null;
    }

    private static function reasonError(string $reason): ?string
    {
        return mb_strlen($reason) < 10 || mb_strlen($reason) > 300 ? 'Say why (10 to 300 characters).' : null;
    }

    /** @return array{0: bool, 1: string} */
    public static function changeExpiry(array $a, int $invId, string $date, string $reason, int $userId): array
    {
        $inv = self::find($a, $invId);
        $reason = trim($reason);
        if ($inv === null) {
            return [false, 'Link not found.'];
        }
        if (!empty($inv['submission_id']) || !in_array($inv['status'], ['created', 'opened', 'expired'], true)) {
            return [false, 'This link was already used — nothing to change.'];
        }
        $today = date('Y-m-d');
        $max = date('Y-m-d', strtotime('+' . self::MAX_DAYS . ' days'));
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || strtotime($date) === false || $date <= $today || $date > $max) {
            return [false, 'Choose a date from tomorrow to ' . Dates::short($max) . ' (' . self::MAX_DAYS . ' days from today).'];
        }
        if (($e = self::reasonError($reason)) !== null) {
            return [false, $e];
        }
        $old = $inv['expires_at'] ? substr((string) $inv['expires_at'], 0, 10) : null;
        AssociateInvitationRepository::setStatus($invId, $inv['status'] === 'expired' ? 'created' : (string) $inv['status'], ['expires_at' => $date . ' 23:59:59']);
        AuditLogRepository::log($userId, 'ASSOCIATE_LINK_EXPIRY_CHANGED', 'associate_invitations', $invId, 'expires_at', $old, $date, $reason);
        AssociateEventRepository::add((int) $a['id'], 'link_changed', "NexaCrest changed your link for {$inv['company_name']}: it now works until " . Dates::short($date) . ". Reason: {$reason}", null, null, $invId, $userId, true);
        return [true, "The link for {$inv['company_name']} now works until " . Dates::short($date) . '. The associate is told in their portal.'];
    }

    /** @return array{0: bool, 1: string} */
    public static function end(array $a, int $invId, string $reason, int $userId): array
    {
        $inv = self::find($a, $invId);
        $reason = trim($reason);
        if ($inv === null) {
            return [false, 'Link not found.'];
        }
        if (!AssociateInvitationRepository::isUsable($inv)) {
            return [false, 'This link no longer works — nothing to end.'];
        }
        if (($e = self::reasonError($reason)) !== null) {
            return [false, $e];
        }
        AssociateInvitationRepository::setStatus($invId, 'cancelled');
        AuditLogRepository::log($userId, 'ASSOCIATE_LINK_ENDED', 'associate_invitations', $invId, 'status', (string) $inv['status'], 'cancelled', $reason);
        AssociateEventRepository::add((int) $a['id'], 'link_cancelled', "NexaCrest ended your link for {$inv['company_name']} — it no longer works. Reason: {$reason} If the buyer still needs a link, create a new one.", null, null, $invId, $userId, true);
        return [true, "The link for {$inv['company_name']} is ended — it no longer works. The associate is told in their portal."];
    }
}
