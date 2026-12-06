<?php

declare(strict_types=1);

namespace App\Services;

use App\Repositories\UserRepository;

/**
 * D-514 (owner 6 Dec 2026, "approve and build it"): the images that sign
 * for the company are protected.
 *  - A protected founder account's (MD / ED) own signature and designation
 *    seal can be uploaded or removed only by that person.
 *  - The company seal and the fallback signature (Settings › Documents ›
 *    Assets) can be replaced or deleted only by a protected founder account.
 * Admin and System Administrator keep everything else (logo, watermark,
 * other people's signatures). Same rule in Node: services/founderAssetGuard.js.
 */
final class FounderAssetGuard
{
    public const OWN_ONLY_MESSAGE = 'This is a protected founder account — only they can change their own signature or seal.';
    public const COMPANY_MESSAGE = 'Only the Managing Director or the Executive Director can change the company seal or the fallback signature.';

    /** Company asset types only a founder may replace or delete. */
    public const FOUNDER_ONLY_TYPES = ['seal', 'signature'];

    /** @param array<string,mixed>|null $actor */
    public static function canChangeUserImages(?array $actor, int $targetUserId): bool
    {
        $target = UserRepository::findById($targetUserId);
        if ($target === null || (int) ($target['is_protected_account'] ?? 0) !== 1) {
            return true;
        }
        return $actor !== null && (int) $actor['id'] === $targetUserId;
    }

    /** @param array<string,mixed>|null $actor */
    public static function canChangeCompanyAsset(?array $actor, string $assetType): bool
    {
        if (!in_array($assetType, self::FOUNDER_ONLY_TYPES, true)) {
            return true;
        }
        return $actor !== null && (int) ($actor['is_protected_account'] ?? 0) === 1;
    }
}
