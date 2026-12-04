<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Helpers\CountryList;
use App\Services\DestinationMarkets;
use PHPUnit\Framework\TestCase;

/**
 * Owner decision D-441 (27 Nov / 2 Dec 2026): prices by destination market.
 * Worked example: cost 40, Standard margin 15 % (minimum 47.06), staff lowest 50, quote 51.60.
 * Node twin: tests/unit/destinationMarketsD441.test.js.
 */
final class DestinationMarketsD441Test extends TestCase
{
    private const RAW = ['cost' => 40.0, 'minimum' => 40 / 0.85, 'staff_floor' => 50.0, 'staff_quote' => 51.6, 'floor' => 50.0, 'quote' => 51.6];

    private static function app(): string
    {
        return dirname(__DIR__, 2);
    }

    public function testPremiumMovesEveryPriceUpByItsPercent(): void
    {
        $x = DestinationMarkets::apply(self::RAW, 10.0, null);
        self::assertSame([47.06, 55.0, 56.76, 55.0, 56.76], [$x['minimum'], $x['staff_floor'], $x['staff_quote'], $x['floor'], $x['quote']]);
        self::assertNotContains(true, $x['held']);
    }

    public function testGulfMovesDownWhileItStaysAboveTheMinimum(): void
    {
        $x = DestinationMarkets::apply(self::RAW, -5.0, null);
        self::assertSame([47.06, 47.5, 49.02], [$x['minimum'], $x['floor'], $x['quote']]);
    }

    public function testValueWithoutItsOwnMarginIsHeldAtTheStandardMinimum(): void
    {
        $x = DestinationMarkets::apply(self::RAW, -10.0, null);
        self::assertSame([47.06, 47.06, 47.06], [$x['minimum'], $x['floor'], $x['quote']]);
        self::assertSame(['staff_floor' => true, 'staff_quote' => true, 'floor' => true, 'quote' => true], $x['held']);
    }

    public function testValueWithItsOwnMarginUsesThatMarketsMinimum(): void
    {
        $x = DestinationMarkets::apply(self::RAW, -10.0, 8.0);
        self::assertSame([43.48, 45.0, 46.44], [$x['minimum'], $x['floor'], $x['quote']], 'minimum = 40 ÷ (1 − 8 %)');
        self::assertNotContains(true, $x['held']);
    }

    public function testD443GulfTwelveAndValueEightLetTheirPercentWork(): void
    {
        // Staff floor = 48.12; Gulf −5 % = 45.71 ≥ 40 ÷ 0.88 = 45.45 → not held; Value −10 % = 43.31 < 40 ÷ 0.92 = 43.48 → held at 43.48.
        $raw = ['cost' => 40.0, 'minimum' => 40 / 0.85, 'staff_floor' => 48.12, 'staff_quote' => 49.56, 'floor' => 48.12, 'quote' => 49.56];
        $g = DestinationMarkets::apply($raw, -5.0, 12.0);
        self::assertSame([45.45, 45.71], [$g['minimum'], $g['staff_floor']]);
        $v = DestinationMarkets::apply($raw, -10.0, 8.0);
        self::assertSame([43.48, 43.48], [$v['minimum'], $v['staff_floor']]);
    }

    public function testD443SecureTermsAreAnLcOrTheBalanceBeforeShipment(): void
    {
        self::assertTrue(DestinationMarkets::secureTerms(['payment_method' => 'LC', 'balance_trigger_option' => 'B_AGAINST_BL']));
        self::assertTrue(DestinationMarkets::secureTerms(['payment_method' => 'CASH_ADVANCE', 'balance_trigger_option' => 'A_BEFORE_SHIPMENT']));
        self::assertFalse(DestinationMarkets::secureTerms(['payment_method' => 'CASH_ADVANCE', 'balance_trigger_option' => 'B_AGAINST_BL']));
        $seed = (string) file_get_contents(dirname(__DIR__, 3) . '/docs/seed.sql');
        self::assertStringContainsString("SELECT 'gulf', 'Gulf', -1, -5.00, 12.00 UNION ALL SELECT 'value', 'Value', -2, -10.00, 8.00", $seed);
        self::assertStringContainsString("UPDATE destination_countries SET secure_terms = 1 WHERE country IN ('Pakistan', 'Sri Lanka', 'Egypt', 'Nigeria', 'Ethiopia', 'Kenya', 'Bangladesh')", $seed);
    }

    public function testD444AnAssociatesPriceIsHeldAtTheMinimumPlusHisCommission(): void
    {
        $raw = ['cost' => 40.0, 'minimum' => 40 / 0.85, 'staff_floor' => 48.12, 'staff_quote' => 49.56, 'floor' => 50.65, 'quote' => 52.17];
        $v = DestinationMarkets::apply($raw, -10.0, 8.0, ['pct' => 5.0]);
        self::assertSame([43.48, 45.77, 46.95], [$v['staff_floor'], $v['floor'], $v['quote']], '43.48 ÷ 0.95 = 45.77: after 5 % commission NexaCrest keeps 43.48');
        $e = DestinationMarkets::apply($raw, -10.0, null, ['pct' => 5.0]);
        self::assertSame([47.06, 49.54], [$e['staff_floor'], $e['floor']]);
        $g = DestinationMarkets::apply($raw, -5.0, 12.0, ['pct' => 5.0]);
        self::assertSame([48.12, 49.56], [$g['floor'], $g['quote']], 'not held — unchanged');
        self::assertSame(['pct' => 5.0], DestinationMarkets::assocCut(['level' => ['kind' => 'pct', 'value' => 10], 'included_pct' => 5]));
        self::assertNull(DestinationMarkets::assocCut(['level' => null]));
    }

    public function testPercentLabels(): void
    {
        self::assertSame(['+10%', '0%', '−5%', '−7.5%'], array_map([DestinationMarkets::class, 'pctLabel'], [10.0, 0.0, -5.0, -7.5]));
    }

    public function testOneCountryListOf220CountriesWithTheGulfStates(): void
    {
        $names = CountryList::names();
        self::assertCount(220, $names);
        self::assertSame($names, array_values(array_unique($names)));
        foreach (['Saudi Arabia', 'United Arab Emirates', 'Qatar', 'Kuwait', 'Oman', 'Bahrain', 'United States', 'Germany', 'India'] as $c) {
            self::assertContains($c, $names);
        }
    }

    public function testTheRecordedLineMarketIsNeverReadBackOnlyMarketChoiceIs(): void
    {
        // D-374 style: order_products.market_code / market_price_pct / market_margin_pct are recorded, never used.
        $src = (string) file_get_contents(self::app() . '/src/Services/OrderLinePricing.php');
        self::assertStringContainsString("\$line['market_choice']", $src);
        self::assertDoesNotMatchRegularExpression("/\\\$line\\['market_(code|price_pct|margin_pct)'\\]/", $src);
    }

    public function testTheBillOfLadingDifferenceIsOnlyAWarning(): void
    {
        $src = (string) file_get_contents(self::app() . '/src/Services/DestinationCheck.php');
        self::assertStringContainsString('the order goes on', $src);
        $ctl = (string) file_get_contents(self::app() . '/src/Controllers/OrderController.php');
        self::assertMatchesRegularExpression('/recordFromBl\([\s\S]{0,1500}StageGateService::passAndUnlockNext\(\$orderId, 7/', $ctl, 'the BL is recorded and stage 8 unlocked whatever the check says');
    }

    public function testProcurementNeverSeesThePurchaseLimitFigure(): void
    {
        $v = (string) file_get_contents(self::app() . '/views/procurement/show.php');
        self::assertMatchesRegularExpression("/if \(!empty\(\\\$seesLimits\)\):[\s\S]*price_limit_inr[\s\S]*<\?php else: \?>\s*<p data-limit-check>/", $v);
        $else = substr($v, (int) strpos($v, '<p data-limit-check>'), 300);
        self::assertStringNotContainsString('price_limit_inr', $else, 'without See purchase limits only "above / within the limit" is shown');
        $svc = (string) file_get_contents(self::app() . '/src/Services/PurchasingService.php');
        self::assertStringContainsString("'see_purchase_limits'", $svc, 'an award above the limit is approved only with See purchase limits');
    }

    public function testCountryOfDestinationIsChosenFromTheListOnTheClientForms(): void
    {
        foreach (['clients/create.php', 'clients/edit.php', 'pi_intake/form.php', 'orders/edit_details.php'] as $f) {
            $v = (string) file_get_contents(self::app() . '/views/' . $f);
            self::assertMatchesRegularExpression('/<select name="country_of_destination" required>/', $v, $f);
            self::assertStringContainsString('CountryList::names()', $v, $f);
        }
    }

    /** Test run 3 Dec 2026: a market % is a plain number with at most 2 decimals, the same on both stacks. */
    public function testAMarketPercentIsAPlainNumberWithAtMost2Decimals(): void
    {
        foreach (['12', '-5', '12.5', '12.35', '0', ' 7 '] as $ok) {
            self::assertTrue(DestinationMarkets::isPct($ok), $ok);
        }
        foreach (['12.345', '1e1', '-1e0', '0x10', 'abc', '', '12.', '.5', '+5'] as $no) {
            self::assertFalse(DestinationMarkets::isPct($no), $no);
        }
        self::assertTrue(DestinationMarkets::tooManyDecimals('12.345'));
        self::assertFalse(DestinationMarkets::tooManyDecimals('12.35'));
    }

    public function testMarginAtAPriceD493(): void
    {
        // D-493 (owner 4 Dec 2026): "Margin at staff quote / lowest" — (price − cost) ÷ price, one decimal.
        self::assertSame(26.6, DestinationMarkets::marginAt(1029.27, 1402.82));
        self::assertSame(8.0, DestinationMarkets::marginAt(1029.27, 1118.77));
        self::assertNull(DestinationMarkets::marginAt(1029.27, 0.0));
    }
}
