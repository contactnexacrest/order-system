<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Config\Database;

/** Owner decision 1 Nov 2026 (AS-5): an associate's invitations — one-off client links and buyers who came through the personal code. */
final class AssociateInvitationRepository
{
    public const STATUSES = ['created' => 'Link created', 'opened' => 'Opened', 'registered' => 'Registered', 'accepted' => 'Accepted — your client',
        'not_accepted' => 'Not accepted', 'expired' => 'Expired', 'cancelled' => 'Cancelled'];
    public const LINK_DAYS = 30;

    /** D-485: $buyerEmail — optional, the buyer's e-mail the associate gave, for NexaCrest only (never e-mailed automatically). */
    public static function createLink(int $associateId, string $company, string $country, ?string $buyerEmail = null): array
    {
        $pdo = Database::connection();
        $token = bin2hex(random_bytes(16));
        $pdo->prepare("INSERT INTO associate_invitations (associate_id, kind, token, company_name, country, buyer_email, status, expires_at)
                       VALUES (:a, 'client_link', :t, :c, :k, :e, 'created', DATE_ADD(NOW(), INTERVAL " . self::LINK_DAYS . " DAY))")
            ->execute(['a' => $associateId, 't' => $token, 'c' => $company, 'k' => $country, 'e' => $buyerEmail !== null && trim($buyerEmail) !== '' ? trim($buyerEmail) : null]);
        return ['id' => (int) $pdo->lastInsertId(), 'token' => $token];
    }

    /** D-480: an open link (not used, not cancelled, not expired) this associate already made for this company, if any. */
    public static function openLinkFor(int $associateId, string $company): ?array
    {
        $stmt = Database::connection()->prepare("SELECT * FROM associate_invitations WHERE associate_id = :a AND kind = 'client_link'
            AND status IN ('created', 'opened') AND expires_at > NOW() AND LOWER(TRIM(company_name)) = LOWER(TRIM(:c)) ORDER BY id DESC LIMIT 1");
        $stmt->execute(['a' => $associateId, 'c' => $company]);
        return $stmt->fetch() ?: null;
    }

    /** A buyer who registered through the personal code gets a row of their own, so it shows like any invitation. */
    public static function createForCode(int $associateId, string $company, string $country, ?string $code = null): int
    {
        $pdo = Database::connection();
        $pdo->prepare("INSERT INTO associate_invitations (associate_id, kind, company_name, country, status, code_used) VALUES (:a, 'personal_code', :c, :k, 'opened', :code)")
            ->execute(['a' => $associateId, 'c' => $company, 'k' => $country, 'code' => $code]);
        return (int) $pdo->lastInsertId();
    }

    public static function find(int $id): ?array
    {
        $stmt = Database::connection()->prepare('SELECT * FROM associate_invitations WHERE id = :id');
        $stmt->execute(['id' => $id]);
        return $stmt->fetch() ?: null;
    }

    public static function findByToken(string $token): ?array
    {
        if (!preg_match('/^[a-f0-9]{32}$/', $token)) {
            return null;
        }
        $stmt = Database::connection()->prepare('SELECT * FROM associate_invitations WHERE token = :t');
        $stmt->execute(['t' => $token]);
        return $stmt->fetch() ?: null;
    }

    /** A link that can still be used: created / opened, not past its date. */
    public static function isUsable(array $inv): bool
    {
        // QA Round 8, R8-N04: one registration per link — a link a buyer already submitted through is used.
        return in_array($inv['status'], ['created', 'opened'], true) && empty($inv['submission_id'])
            && ($inv['expires_at'] === null || strtotime((string) $inv['expires_at']) > time());
    }

    /**
     * QA Round 8, R8-N04: takes a one-off link for this registration, at once
     * and only if no other registration took it first (two buyers submitting
     * through the same link at the same moment: only one wins).
     */
    public static function claim(int $id, int $submissionId): bool
    {
        $stmt = Database::connection()->prepare(
            "UPDATE associate_invitations SET submission_id = :s, status = 'opened', opened_at = COALESCE(opened_at, NOW())
              WHERE id = :id AND submission_id IS NULL AND status IN ('created', 'opened') AND (expires_at IS NULL OR expires_at > NOW())"
        );
        $stmt->execute(['s' => $submissionId, 'id' => $id]);
        return $stmt->rowCount() === 1;
    }

    public static function setStatus(int $id, string $status, array $extra = []): void
    {
        $sets = ['status = :s'];
        $params = ['s' => $status, 'id' => $id];
        foreach ($extra as $k => $v) {
            $sets[] = "{$k} = :{$k}";
            $params[$k] = $v;
        }
        if (in_array($status, ['accepted', 'not_accepted'], true)) {
            $sets[] = 'decided_at = NOW()';
        }
        if ($status === 'opened') {
            $sets[] = 'opened_at = COALESCE(opened_at, NOW())';
        }
        Database::connection()->prepare('UPDATE associate_invitations SET ' . implode(', ', $sets) . ' WHERE id = :id')->execute($params);
    }

    /** Links past their 30 days become "expired". */
    public static function expireOld(): int
    {
        $stmt = Database::connection()->prepare("UPDATE associate_invitations SET status = 'expired' WHERE status IN ('created', 'opened') AND kind = 'client_link' AND expires_at < NOW()");
        $stmt->execute();
        return $stmt->rowCount();
    }

    /** @return list<array<string,mixed>> */
    public static function forAssociate(int $associateId): array
    {
        self::expireOld();
        $stmt = Database::connection()->prepare('SELECT * FROM associate_invitations WHERE associate_id = :a ORDER BY id DESC');
        $stmt->execute(['a' => $associateId]);
        return $stmt->fetchAll();
    }
}
