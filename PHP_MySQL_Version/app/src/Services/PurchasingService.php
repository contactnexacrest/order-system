<?php

declare(strict_types=1);

namespace App\Services;

/**
 * Owner decision D-214 (2026-10-31), phase 3: approval limits. An award
 * above the approval limit of the designation the person is working as
 * waits for someone with "Approve purchases" whose own limit covers it
 * (no limit set = any amount); nobody approves their own award unless the
 * maker-checker rule allows it. Port: purchasingService.js.
 */
final class PurchasingService
{
    /** The award's value: unit price × quantity, with GST. */
    public static function awardValue(array $quote, float $quantity): float
    {
        return round((float) $quote['unit_price_inr'] * $quantity * (1 + (float) $quote['gst_percent'] / 100), 2);
    }

    /** The approval limit of the designation this person is working as; null = none set (no limit). */
    /**
     * The approval limit (null = no limit). QA Round 7, R7-N01: the limit
     * applies whatever the department state. The designation the person is
     * working as this session (or previewing) decides; with none chosen,
     * the designation(s) tied to their own role (the lowest limit). No limit
     * set means "any amount" only at director level; below that, and for a
     * role with no designation, it fails closed (0 = nothing self-approves),
     * except for Admin / Super Admin.
     */
    public static function limitFor(int $userId): ?float
    {
        // QA ACC-14: same order as effectiveRoleId — a preview wins over the membership.
        $m = ActiveDepartmentService::preview() ?? ActiveDepartmentService::current($userId);
        if ($m !== null) {
            return self::designationLimit($m);
        }
        $user = \App\Repositories\UserRepository::findById($userId);
        if ($user === null) {
            return 0.0;
        }
        $stmt = \App\Config\Database::connection()->prepare(
            'SELECT dd.level, dd.approval_limit_inr FROM department_designations dd WHERE dd.role_id = :r AND dd.is_active = 1'
        );
        $stmt->execute(['r' => (int) ($user['role_id'] ?? 0)]);
        $limits = array_map(static fn (array $dd): ?float => self::designationLimit($dd), $stmt->fetchAll(\PDO::FETCH_ASSOC));
        if ($limits === []) {
            $role = $user['role_id'] !== null ? \App\Repositories\RoleRepository::find((int) $user['role_id']) : null;
            return !empty($user['is_super_admin']) || ($role['name'] ?? null) === 'Admin' ? null : 0.0;
        }
        $numeric = array_filter($limits, static fn (?float $l): bool => $l !== null);
        return $numeric === [] ? null : min($numeric);
    }

    /** A designation's limit: its own figure; none set = any amount for a director, nothing below that. */
    private static function designationLimit(array $dd): ?float
    {
        if ($dd['approval_limit_inr'] !== null) {
            return (float) $dd['approval_limit_inr'];
        }
        return ($dd['level'] ?? null) === 'director' ? null : 0.0;
    }

    public static function needsApproval(int $userId, float $value): bool
    {
        $limit = self::limitFor($userId);
        return $limit !== null && $value > $limit;
    }

    /**
     * D-441 point 7(b): the price limit of a requirement linked to an order line (₹ per unit) and whether a quote's price
     * is above it. Procurement never sees the limit — only "above the limit".
     *
     * @return array{limit: ?float, above: bool}
     */
    public static function priceLimitCheck(array $requirement, float $unitPriceInr): array
    {
        if (empty($requirement['order_product_id'])) {
            return ['limit' => null, 'above' => false, 'no_limit' => false];
        }
        $limit = OrderLinePricing::purchaseLimitInr((int) $requirement['order_product_id']);
        // D-448 (2 Dec 2026, QA R11-N09): no limit could be worked out for the order line → it waits for MD / ED as if above.
        if ($limit === null) {
            return ['limit' => null, 'above' => true, 'no_limit' => true];
        }
        return ['limit' => $limit, 'above' => $unitPriceInr > $limit + 0.004, 'no_limit' => false];
    }

    /** @return string|null why this person may not approve this award, or null when they may */
    public static function approvalRefusal(int $userId, ?int $roleId, array $requirement, float $value): ?string
    {
        // D-441 point 7(b): an award above the price limit is approved only by someone who sees the limit (MD / ED).
        if ((int) ($requirement['above_price_limit'] ?? 0) === 1) {
            return PermissionService::can($userId, $roleId, 'see_purchase_limits') ? null
                : 'This award is above the price limit for this order — the MD / ED (See purchase limits) must approve it.';
        }
        if (!PermissionService::can($userId, $roleId, 'approve_purchases')) {
            return 'Approving a purchase needs the "Approve purchases" permission.';
        }
        $limit = self::limitFor($userId);
        if ($limit !== null && $value > $limit) {
            return 'This award (₹' . \App\Helpers\MoneyFormat::indian($value, 2) . ') is above your approval limit of ₹' . \App\Helpers\MoneyFormat::indian($limit, 2) . ' — a higher approver must approve it.';
        }
        if ((int) $requirement['awarded_by'] === $userId && !MakerCheckerGuard::selfApprovalAllowed('purchase_award', $userId)) {
            return 'You awarded this purchase, so someone else must approve it.';
        }
        return null;
    }
}
