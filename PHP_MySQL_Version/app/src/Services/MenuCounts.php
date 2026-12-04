<?php

declare(strict_types=1);

namespace App\Services;

use App\Config\Database;

/**
 * D-487 (owner 4 Dec 2026: "we should get the numbers … quotation request has 4 numbers, but when we click on clients we
 * totally missed we got quotation requests"; "as we are showing on the left column, no need of right sections"): what
 * waits on the Orders, Associates and Products bars — each left-menu section shows the total of its bar's counts.
 * Node twin: services/menuCounts.js.
 */
final class MenuCounts
{
    private static function one(string $sql): int
    {
        return (int) Database::connection()->query($sql)->fetchColumn();
    }

    /** Reorder requests the buyer sent, not yet approved or rejected. */
    public static function reorderPending(): int
    {
        return self::one("SELECT COUNT(*) FROM order_reorder_requests rr JOIN orders o ON o.id = rr.source_order_id WHERE rr.status = 'pending'" . DivisionService::sql('o.division_id'));
    }

    /** Disputes not resolved yet. */
    public static function disputesOpen(): int
    {
        return self::one("SELECT COUNT(*) FROM disputes d JOIN orders o ON o.id = d.order_id WHERE d.status <> 'Resolved'" . DivisionService::sql('o.division_id'));
    }

    /** Complaints nobody has acknowledged yet. */
    public static function complaintsOpen(): int
    {
        return self::one("SELECT COUNT(*) FROM order_complaints oc JOIN orders o ON o.id = oc.order_id WHERE oc.status = 'open'" . DivisionService::sql('o.division_id'));
    }

    /** Associates' price requests waiting for a price. */
    public static function priceRequestsPending(): int
    {
        return self::one("SELECT COUNT(*) FROM price_requests WHERE status = 'pending'");
    }
}
