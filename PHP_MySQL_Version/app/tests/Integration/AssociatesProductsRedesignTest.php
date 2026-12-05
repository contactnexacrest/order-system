<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Config\Database;
use App\Helpers\Flash;
use App\Helpers\Router;
use App\Repositories\IncentiveRepository;
use App\Services\AuthService;
use App\Services\PermissionService;
use App\Services\UnitPrices;
use App\Tests\Support\DbTestCase;

/**
 * Whole-app redesign (owner "approve all and fix all bugs too", 5 Dec 2026, mockups a05 / a06) — Associates and Products
 * pages: the layout (D-472 tabs, return to the tab after a save) and the bugs fixed with it. Node twin:
 * associatesProductsRedesign.test.js.
 */
final class AssociatesProductsRedesignTest extends DbTestCase
{
    private static ?Router $router = null;

    private static function router(): Router
    {
        if (self::$router === null) {
            $_SERVER['REQUEST_METHOD'] = 'GET';
            $_SERVER['REQUEST_URI'] = '/__assoc-products-redesign-build__';
            ob_start();
            require dirname(__DIR__, 3) . '/public_html/index.php';
            ob_end_clean();
            restore_exception_handler();
            self::$router = $router;
        }
        return self::$router;
    }

    protected function tearDown(): void
    {
        Flash::pull();
        $_SESSION = [];
        $_GET = [];
        $_POST = [];
        $_SERVER['REQUEST_URI'] = '/';
        $_SERVER['REQUEST_METHOD'] = 'GET';
        http_response_code(200);
        parent::tearDown();
    }

    private function get(string $path): string
    {
        self::router();
        $staff = $this->createTestUser('Admin');
        Database::connection()->exec("UPDATE users SET is_super_admin = 1 WHERE id = {$staff}");
        $_SESSION = ['_auth_user_id' => $staff, '_session_version' => AuthService::sessionVersion() ?? 0];
        $_GET = [];
        parse_str((string) parse_url($path, PHP_URL_QUERY), $_GET);
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = $path;
        PermissionService::resetCache();
        ob_start();
        try {
            self::router()->dispatch('GET', (string) parse_url($path, PHP_URL_PATH));
        } finally {
            $html = (string) ob_get_clean();
        }
        return $html;
    }

    /** @param array<string,mixed> $vars */
    private static function view(string $view, array $vars): string
    {
        extract($vars);
        ob_start();
        require dirname(__DIR__, 2) . '/views/' . $view . '.php';
        return (string) ob_get_clean();
    }

    // ------------------------------------------------------------------ bugs

    public function testTheLadderTextShowsTheRealMinimumOrderValueNotAFixedFiveLakh(): void
    {
        $uid = $this->createTestUser('Admin');
        IncentiveRepository::setSetting('associate_counting_threshold_inr', '1300000.00', $uid);
        $html = $this->get('/pricing/commission-levels');
        self::assertStringNotContainsString('₹5 lakh', $html);
        self::assertStringContainsString('<span data-counting-threshold>₹13,00,000</span>', $html);
        IncentiveRepository::setSetting('associate_counting_threshold_inr', '750000.00', $uid);
        self::assertStringContainsString('<span data-counting-threshold>₹7,50,000</span>', $this->get('/pricing/commission-levels'), 'it follows the setting');
        self::assertStringContainsString('class="btn-sm">+ Add level</button>', $this->get('/pricing/commission-levels'));
    }

    public function testAPaidPayoutShowsItsPaidDetailsInTheirOwnColumnNotInTheStatusCell(): void
    {
        $paid = ['id' => 901, 'payee_kind' => 'associate', 'status' => 'paid', 'user_name' => null, 'associate_name' => 'Assoc Paid', 'based_in' => 'india',
            'country' => null, 'buyer_inquiry_ref' => 'NC/SC/26/0001', 'order_reference' => 'X', 'role' => 'associate', 'amount_inr' => 202040.0,
            'currency_code' => 'INR', 'amount_fc' => null, 'paid_on' => '2026-12-03', 'paid_inr' => 198000.0, 'tds_inr' => 4040.0,
            'tds_reason' => '194H at 2%', 'incentive_month' => '2026-12'];
        $html = self::view('incentives/payouts', ['rows' => [$paid], 'months' => ['2026-12'], 'month' => '2026-12', 'brands' => [], 'brand' => '',
            'tdsCalc' => [], 'transfers' => [], 'payoutCosts' => []]);
        self::assertMatchesRegularExpression('#<td><span class="badge badge-success">Paid</span></td>\s*<td><span data-paid-details>03 Dec 2026 · &\#8377;1,98,000.00 · TDS &\#8377;4,040.00</span>#', $html);
        self::assertStringNotContainsString('Paid 03 Dec 2026</span>', $html, 'the status cell holds only the badge');
        self::assertStringContainsString('data-tab-target="payouts-associates"', $html, 'the Associates menu link lands on its tab');
        self::assertStringNotContainsString('D-264', $html);
    }

    public function testTheAssociatesReportShowsRupeesInIndianGroupingAndStatusBadges(): void
    {
        $html = self::view('associates/report', ['year' => '2026', 'brand' => '', 'brands' => [],
            'perf' => [['id' => 1, 'name' => 'A One', 'status' => 'active', 'clients' => 2, 'orders' => 3, 'fob' => 1234567.5, 'paid' => 198000, 'tds' => 4040, 'waiting' => 0]],
            'ageing' => [['name' => 'A One', 'order_reference' => 'NC/1', 'incentive_month' => '2026-11', 'amount_inr' => 50000, 'status' => 'held', 'hold_reason' => 'Buyer claim open', 'age_days' => 12]],
            'tds' => [['paid_on' => '2026-12-03', 'name' => 'A One', 'pan' => 'ABCDE1234F', 'order_reference' => 'NC/1', 'paid_inr' => 198000, 'tds_inr' => 4040, 'paid_reference' => 'UTR1']]]);
        self::assertStringContainsString('₹12,34,567.50', $html);
        self::assertStringNotContainsString('1,234,567.50', $html, 'no Western grouping');
        self::assertStringContainsString('<span class="badge badge-active">Active</span>', $html);
        self::assertStringContainsString('<span class="badge badge-danger">Held</span>', $html);
        self::assertStringContainsString('November 2026', $html);
        self::assertStringContainsString('href="/associates/tds">Open the TDS register</a>', $html);
        self::assertStringNotContainsString('<th>PAN</th>', $html, 'the TDS table is on /associates/tds only');
    }

    public function testPricesInOtherUnitsShowADashWhenTheUnitCannotBeConverted(): void
    {
        self::assertSame(['CBM' => null, 'SQM' => null, 'SQFT' => null], UnitPrices::convert(100.0, 'UNIT', 20.0), 'no reference unit: not the same number three times');
        self::assertSame(['CBM' => null, 'SQM' => null, 'SQFT' => null], UnitPrices::convert(100.0, 'unit', null));
        self::assertSame(['CBM' => 100.0, 'SQM' => 2.0, 'SQFT' => 0.19], UnitPrices::convert(100.0, 'CBM', 20.0), 'a per-CBM price still converts');
        self::assertSame([18, 20, 30, null], array_column(UnitPrices::thinnestFirst([['mm' => 30], ['mm' => null], ['mm' => 18], ['mm' => 20]]), 'mm'), 'thinnest first');
    }

    public function testPricingSpecificationsAsksWhichCategory(): void
    {
        $html = $this->get('/pricing/specifications');
        self::assertStringContainsString('data-spec-picker', $html);
        self::assertMatchesRegularExpression('#href="/products/categories/\d+\?tab=options"#', $html);
    }

    // ------------------------------------------------------------------ layout

    public function testCommissionSettingsHasOneTabPerJobAndEachSaveComesBackToItsTab(): void
    {
        $html = $this->get('/associates/ladder');
        foreach (['ladder-top-rate', 'option-2', 'payout-run', 'tax-zoho', 'portal-bank'] as $tab) {
            self::assertStringContainsString('data-tab-target="' . $tab . '"', $html);
            self::assertStringContainsString('<div id="' . $tab . '" data-page-tab-panel>', $html);
        }
        self::assertStringContainsString('name="return_tab" value="tax-zoho"', $html);
        self::assertStringContainsString('action="/associates/rate-card-settings"', $html, 'two forms, as before');
        self::assertStringContainsString('action="/associates/ladder"', $html);
        self::assertDoesNotMatchRegularExpression('/\bD-\d{3}\b/', strip_tags(preg_replace('#<(script|style)\b.*?</\1>#s', '', $html) ?? ''));
        $tab = new \ReflectionMethod(\App\Controllers\AssociateAdminController::class, 'ladderTab');
        $_POST = ['return_tab' => 'tax-zoho'];
        self::assertSame('#tax-zoho', $tab->invoke(null));
        $_POST = ['return_tab' => 'javascript:alert(1)'];
        self::assertSame('', $tab->invoke(null), 'only the known tabs');
    }

    public function testHsCodesHasTabsAndAReadOnlyTable(): void
    {
        $html = $this->get('/hs-codes');
        foreach (['hs-codes-list', 'hs-bulk', 'hs-guide'] as $tab) {
            self::assertStringContainsString('data-tab-target="' . $tab . '"', $html);
        }
        self::assertStringContainsString('<summary class="btn-sm">+ Add HS code</summary>', $html);
        self::assertStringNotContainsString('btn-accent', $html);
    }

    public function testAssociatesListHasOneAddButtonAndStatusTabs(): void
    {
        $html = $this->get('/associates?view=list');
        self::assertStringContainsString('href="/associates/new">+ Add associate</a>', $html);
        self::assertStringContainsString('data-status-tabs', $html);
        self::assertStringNotContainsString('class="btn-sm btn-secondary" href="/associates/access-levels"', $html, 'the menu bar has these pages');
    }
}
