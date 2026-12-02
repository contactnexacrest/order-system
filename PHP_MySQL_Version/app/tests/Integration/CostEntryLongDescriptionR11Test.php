<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Config\Database;
use App\Repositories\IncentiveRepository;
use App\Tests\Support\DbTestCase;

/**
 * QA Round 11, R11-N06: the associate commission cost line (D-212 description + one D-440 clause per line below the
 * associate's lowest price) can pass 255 characters; locking the order's incentive must still save it in full.
 * Node twin: tests/integration/costEntryLongDescriptionR11.test.js.
 */
final class CostEntryLongDescriptionR11Test extends DbTestCase
{
    public function testTheColumnIsText(): void
    {
        $type = Database::connection()->query("SELECT DATA_TYPE FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'order_cost_entries' AND column_name = 'description'")->fetchColumn();
        self::assertSame('text', strtolower((string) $type));
    }

    public function testALongAssociateDescriptionIsSavedInFull(): void
    {
        $orderId = $this->createTestOrder($this->createTestClient());
        $user = $this->createTestUser('Managing Director');
        $text = str_repeat('Associate commission, line 2 approved below the associate\'s lowest price: USD 812.40 less; ', 5);
        self::assertGreaterThan(255, mb_strlen($text));
        $id = IncentiveRepository::addCostEntry($orderId, 'associate', $text, 1000.0, date('Y-m-d'), $user);
        self::assertSame($text, Database::connection()->query('SELECT description FROM order_cost_entries WHERE id = ' . (int) $id)->fetchColumn());
    }
}
