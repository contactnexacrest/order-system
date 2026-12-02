<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Config\Database;
use App\Services\PurchasingService;
use App\Tests\Support\DbTestCase;

/**
 * Owner decision D-448 (2 Dec 2026, QA R11-N09): when no purchase price limit can be worked out for the order line
 * (here a hand-typed line), the award waits for the MD / ED like one above the limit. A requirement not tied to a
 * line is unchanged. Node twin: tests/integration/purchaseNoLimitD448.test.js.
 */
final class PurchaseNoLimitD448Test extends DbTestCase
{
    public function testNoLimitForTheLineMeansMdEdApproval(): void
    {
        $orderId = $this->createTestOrder($this->createTestClient());
        $pdo = Database::connection();
        $pdo->prepare("INSERT INTO order_products (order_id, line_no, description, quantity, unit, unit_price, fob_value) VALUES (?, 1, 'Hand-typed line', 10, 'pcs', 100, 1000)")->execute([$orderId]);
        $line = (int) $pdo->lastInsertId();
        self::assertSame(['limit' => null, 'above' => true, 'no_limit' => true], PurchasingService::priceLimitCheck(['order_product_id' => $line], 250000.0));
        self::assertSame(['limit' => null, 'above' => false, 'no_limit' => false], PurchasingService::priceLimitCheck(['order_product_id' => null], 250000.0));
    }
}
