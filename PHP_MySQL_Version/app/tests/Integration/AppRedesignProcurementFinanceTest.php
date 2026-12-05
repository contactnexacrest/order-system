<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Controllers\CaController;
use App\Controllers\IncentiveController;
use App\Controllers\LogisticsPartnerController;
use App\Controllers\SupplierController;
use App\Repositories\LogisticsPartnerRepository;
use App\Repositories\SupplierFactoryAddressRepository;
use App\Repositories\SupplierRepository;
use App\Tests\Support\DbTestCase;

/**
 * App redesign (owner "approve all and fix all bugs too", 5 Dec 2026, mockups a07 / a08): Procurement &
 * suppliers and Finance & accounts. Node twin: tests/integration/appRedesignProcurementFinance.test.js.
 */
final class AppRedesignProcurementFinanceTest extends DbTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $_SESSION = ['_auth_user_id' => $this->createTestUser('Managing Director')];
        $_GET = [];
        $_POST = [];
    }

    protected function tearDown(): void
    {
        $_SESSION = [];
        $_GET = [];
        parent::tearDown();
    }

    private function render(callable $fn): string
    {
        ob_start();
        $fn();
        return (string) ob_get_clean();
    }

    public function testTheSupplierPageIsInTabsWithOneNavySavePerForm(): void
    {
        $id = SupplierRepository::create(['supplier_legal_name' => 'Tab Quarry ' . bin2hex(random_bytes(3)), 'types' => ['Trader']]);
        SupplierFactoryAddressRepository::create($id, 'Plot 1, Industrial Area', 'Unit 1');
        $html = $this->render(fn () => (new SupplierController())->editForm(['id' => (string) $id]));

        foreach (['supplier-details' => 'Details', 'supplier-bank' => 'Bank', 'factory-addresses' => 'Factory addresses'] as $target => $label) {
            self::assertStringContainsString('data-tab-target="' . $target . '"', $html, $label . ' tab');
        }
        self::assertStringContainsString('Factory addresses <span class="nav-badge">1</span>', $html, 'the count on the tab');
        self::assertStringContainsString('<div id="supplier-bank" data-page-tab-panel>', $html);
        self::assertStringContainsString('<div class="section" id="factory-addresses" data-page-tab-panel>', $html, 'the redirect anchor is the tab');
        self::assertStringContainsString('<div data-page-tab-extra="supplier-bank">', $html, 'the details link and bank changes show with the Bank tab');
        self::assertStringNotContainsString('btn-success', $html, 'no green button');
        self::assertStringNotContainsString('Back to Suppliers', $html);
        self::assertStringContainsString('btn-sm btn-danger-outline">Remove', $html);
        self::assertSame(1, substr_count($html, 'name="bank_account_number"'), 'the bank fields are on the page once');
    }

    public function testTheSupplierListHasStatusTabsAndAtMostEightColumns(): void
    {
        $name = 'Column Quarry ' . bin2hex(random_bytes(3));
        SupplierRepository::create(['supplier_legal_name' => $name, 'types' => ['Trader'], 'email' => 'info@email.com', 'phone' => '+91-0000000000', 'gstin' => '08AAAAA0000A1Z5']);
        $html = $this->render(fn () => (new SupplierController())->index([]));

        self::assertMatchesRegularExpression('#<a href="/suppliers\?show=active" class="tab-btn" aria-selected="false">Active <span class="nav-badge">\d+</span></a>#', $html);
        self::assertStringContainsString('+ Add supplier', $html);
        self::assertStringNotContainsString('btn-accent', $html, 'no gold button');
        preg_match('#<table class="list suppliers-table">\s*<tr>(.*?)</tr>#s', $html, $m);
        self::assertLessThanOrEqual(8, substr_count($m[1] ?? '', '<th'), 'at most 8 columns');
        self::assertStringContainsString('<span class="cell-sub">info@email.com · +91-0000000000</span>', $html, 'contacts as a grey sub-line');
        self::assertStringNotContainsString('class="btn-sm btn-danger"', $html, 'no filled red button');
    }

    public function testTheLogisticsPartnersListHasStatusTabsAndPlaceholdersUseTheIndianFormat(): void
    {
        $userId = (int) $_SESSION['_auth_user_id'];
        $active = 'Tab Cargo ' . bin2hex(random_bytes(3));
        $gone = 'Gone Cargo ' . bin2hex(random_bytes(3));
        $base = ['service_type' => 'cha', 'address' => null, 'city' => null, 'state' => null, 'phone' => null, 'whatsapp_number' => null, 'email' => null,
            'contact_person_name' => null, 'contact_person_phone' => null, 'contact_person_whatsapp' => null, 'gstin' => null, 'pan' => null, 'notes' => null];
        LogisticsPartnerRepository::create(['partner_name' => $active] + $base, $userId);
        $goneId = LogisticsPartnerRepository::create(['partner_name' => $gone] + $base, $userId);
        LogisticsPartnerRepository::toggleActive($goneId);

        $_GET = ['show' => 'inactive'];
        $html = $this->render(fn () => (new LogisticsPartnerController())->index([]));
        self::assertStringContainsString('class="tab-btn" aria-selected="true" aria-current="page">Inactive', $html);
        self::assertStringContainsString($gone, $html);
        self::assertStringNotContainsString($active, $html, 'Inactive shows only inactive partners');
        self::assertStringContainsString('+ Add partner', $html);

        $_GET = [];
        $form = $this->render(fn () => (new LogisticsPartnerController())->createForm([]));
        self::assertStringNotContainsString('555 123 4567', $form);
        self::assertStringContainsString('placeholder="e.g., +91-0000000000"', $form);
    }

    /** BUG (5 Dec 2026): "Incentive program onOn: every order …" — the name and its help ran together. */
    public function testIncentiveSettingsNameAndHelpAreSeparateAndInTabs(): void
    {
        $html = $this->render(fn () => (new IncentiveController())->settings([]));
        self::assertStringContainsString('<span class="setting-name">Incentive programme on</span><small class="setting-help muted">On:', $html);
        self::assertStringNotContainsString('<span class="setting-label">Incentive program on<small', $html);
        self::assertStringContainsString('<span class="setting-name">Remind the MD before a payout run (days) *</span>', $html, 'the "*" is in the name, so no stray marker is added before the box');
        foreach (['incentive-programme', 'incentive-roles', 'incentive-caps', 'incentive-people'] as $tab) {
            self::assertStringContainsString('data-tab-target="' . $tab . '"', $html);
        }
        self::assertStringContainsString('btn-sm btn-danger-outline" formaction="/incentives/roles/', $html, 'role Delete is red outline');
    }

    /** BUG (5 Dec 2026): "Owner decision D-245:" shown on the page; amounts as 1,234,567.00 without ₹. */
    public function testReadyToLockShowsNoDecisionNumberAndRupeesInIndianFormat(): void
    {
        $html = $this->render(fn () => (new IncentiveController())->ready([]));
        self::assertStringNotContainsString('D-245', $html);
        self::assertStringContainsString('Orders fully paid by the buyer with no claim open.', $html);
        $view = (string) file_get_contents(dirname(__DIR__, 2) . '/views/incentives/ready.php');
        self::assertStringNotContainsString('number_format(', $view, 'amounts go through MoneyFormat::indian with ₹');
        self::assertStringContainsString("&#8377;<?= \\App\\Helpers\\MoneyFormat::indian((float) \$c['team_total'], 2) ?>", $view);
    }

    public function testZohoSyncHasAStatusLineAndNoDeveloperWording(): void
    {
        $html = $this->render(fn () => (new CaController())->zohoSync([]));
        self::assertStringContainsString('data-zoho-status', $html);
        self::assertStringContainsString('<strong>Next step:</strong>', $html);
        foreach (["README", 'no-op', '<code>zoho_books_sync_start_date</code>', '<code>zoho_books_*</code>'] as $dev) {
            self::assertStringNotContainsString($dev, $html);
        }
    }

    public function testCaSubPagesUsePlainWords(): void
    {
        $pages = [
            'reports' => fn () => (new CaController())->reports([]),
            'expenses' => fn () => (new CaController())->expenses([]),
            'fyLocks' => fn () => (new CaController())->fyLocks([]),
            'exportBenefits' => fn () => (new CaController())->exportBenefits([]),
        ];
        foreach ($pages as $name => $fn) {
            $html = $this->render($fn);
            foreach (['own tables, own totals', 'no shared queries', 'local-only annotation', 'no Zoho Books import', 'every CA write path', 'CA_FY_LOCK_OVERRIDDEN', '&larr; CA / Accounting'] as $dev) {
                self::assertStringNotContainsString($dev, $html, "{$name}: {$dev}");
            }
        }
        $benefits = $this->render(fn () => (new CaController())->exportBenefits([]));
        self::assertStringContainsString('data-open-details="record-claim">+ Record claim</a>', $benefits, 'a navy "+ Record claim" opens the form');
        self::assertLessThan(strpos($benefits, 'id="record-claim"'), strpos($benefits, '<h2>Claims</h2>'), 'the list comes first');
    }
}
