<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * QA Round 11 re-test of R10-N03: order expenses, cost entries and product misc charges (DECIMAL(14,2)) refuse an
 * amount above 999,999,999,999.99 with a plain message instead of a database error, and the browser stops it first.
 * Node twin: amountRangeR10N03.test.js.
 */
final class AmountRangeR10N03Test extends TestCase
{
    private const MSG = 'The amount is too large — the most allowed is 999,999,999,999.99.';

    public function testServerAndBrowserChecks(): void
    {
        $root = dirname(__DIR__, 2);
        foreach (['OrderExpenseController', 'OrderFinancialsController', 'ProductController'] as $c) {
            $src = (string) file_get_contents($root . "/src/Controllers/{$c}.php");
            self::assertStringContainsString('999999999999.99', $src, $c);
            self::assertStringContainsString(self::MSG, $src, $c);
        }
        $order = (string) file_get_contents($root . '/views/orders/show.php');
        self::assertStringContainsString('min="0.01" max="999999999999.99" name="amount_inr"', $order);
        self::assertStringContainsString('name="amount_inr" required data-max-decimals="2" data-max-value="999999999999.99"', $order);
        self::assertStringContainsString('max="999999999999.99" name="amount" placeholder="Amount"', (string) file_get_contents($root . '/views/products/show.php'));
    }
}
