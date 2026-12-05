<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Config\Database;
use App\Helpers\Csrf;
use App\Helpers\Flash;
use App\Helpers\Router;
use App\Repositories\AssociateRepository;
use App\Services\AssociateCodeService;
use App\Services\AssociatePayoutService;
use App\Services\AuthService;
use App\Services\Navigation;
use App\Services\PermissionService;
use App\Tests\Support\DbTestCase;

/**
 * Small UI fixes found while screenshotting the 11 Nov 2026 build (Node twin: tests/integration/screenshotFixesNov11.test.js):
 * 1. Products › Price rules is the active bar item on a category's Price rules tab, "Pricing ▾" on Pricing settings;
 *    the "+ [ ] %" input stays on one line; the category tabs sit on one tidy row.
 * 2. Supplier thickness prices: inputs wide enough, the long legends written as typed (not Title Case).
 * 3. Suppliers list: the table scrolls inside the card, actions stacked.
 * 4. Associate portal › My commission: "How it works" and "How we set your commission" name the same currency
 *    (D-264: India always rupees, abroad the payout currency).
 * 5. Approvals: the bar's "E-mails" count is what this person may approve, as the page's chip.
 * Both UI templates share these views and the section bar.
 */
final class ScreenshotFixesNov11Test extends DbTestCase
{
    private static ?Router $router = null;

    private static function router(): Router
    {
        if (self::$router === null) {
            $_SERVER['REQUEST_METHOD'] = 'GET';
            $_SERVER['REQUEST_URI'] = '/__shots-nov11-routes-build__';
            ob_start();
            require dirname(__DIR__, 3) . '/public_html/index.php';
            ob_end_clean();
            restore_exception_handler();
            self::$router = $router;
        }
        return self::$router;
    }

    protected function setUp(): void
    {
        parent::setUp();
        self::router();
    }

    protected function tearDown(): void
    {
        Flash::pull();
        $_SESSION = [];
        $_POST = [];
        $_GET = [];
        $_SERVER['REQUEST_URI'] = '/';
        $_SERVER['REQUEST_METHOD'] = 'GET';
        http_response_code(200);
        parent::tearDown();
    }

    private function get(string $path): string
    {
        Flash::pull();
        $_POST = [];
        $_GET = [];
        parse_str((string) parse_url($path, PHP_URL_QUERY), $_GET);
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = $path;
        http_response_code(200);
        PermissionService::resetCache();
        ob_start();
        try {
            self::router()->dispatch('GET', (string) parse_url($path, PHP_URL_PATH));
        } finally {
            $body = (string) ob_get_clean();
        }
        return $body;
    }

    private function asUser(int $userId): void
    {
        $_SESSION = ['_auth_user_id' => $userId, '_session_version' => AuthService::sessionVersion() ?? 0];
        Csrf::token();
    }

    private static function read(string $rel): string
    {
        return (string) file_get_contents(dirname(__DIR__, 3) . '/' . $rel);
    }

    /** @return list<string> */
    private static function activeLabels(array $bar): array
    {
        return array_values(array_map(static fn (array $i): string => $i['label'], array_filter($bar['items'], static fn (array $i): bool => $i['active'])));
    }

    public function testProductsBarMarksPriceRulesAndPricing(): void
    {
        $all = static fn (): bool => true;
        $flags = ['approver' => true, 'mod_associates' => true];
        // D-362: "Price rules" left the menu (Products link bar only) — the rules tab is under Categories.
        self::assertSame(['Categories'], self::activeLabels(Navigation::build($all, $flags, [], '/products/categories/5', ['tab' => 'rules'])['bar']));
        self::assertSame(['Categories'], self::activeLabels(Navigation::build($all, $flags, [], '/products/categories/5', ['tab' => 'general'])['bar']));
        self::assertSame(['Categories'], self::activeLabels(Navigation::build($all, $flags, [], '/products/categories/5', [])['bar']));
        self::assertSame(['Categories'], self::activeLabels(Navigation::build($all, $flags, [], '/products/categories', [])['bar']));
        $pricing = Navigation::build($all, $flags, [], '/pricing/settings', [])['bar'];
        // D-362: Global pricing settings and Exchange-rate history left the "Pricing" drop-down.
        self::assertSame([], self::activeLabels($pricing));
        $drop = array_values(array_filter($pricing['items'], static fn (array $i): bool => $i['label'] === 'Pricing'))[0];
        // D-382 (18 Nov 2026): Forms of stone joined the drop-down; D-441 (2 Dec 2026): Destination markets too.
        self::assertSame(['Commission — Option 1 and 2', 'Destination markets', 'Specifications', 'Forms of stone'],
            array_values(array_map(static fn (array $c): string => $c['label'], $drop['children'])));
        // The drop-down's summary is drawn like the other bar items (the sitewide "▸ button" look skips it), so its open-page mark shows
        // (settings audit s1, 5 Dec 2026: a filled navy pill instead of the gold underline).
        self::assertStringContainsString('<details class="section-nav-details">', self::read('app/views/partials/section_nav.php'));
        $css = self::read('public_html/assets/css/app.css');
        self::assertStringContainsString(':not(.dept-switch):not(.section-nav-details):not(.price-ref-more) > summary{', $css); // the order page's "Per CBM ▸" fold (18 Nov 2026) is skipped too
        self::assertStringContainsString('.section-nav-items > li > a.active,.section-nav-drop.active > details > summary{background:var(--navy);color:#fff;', $css);
    }

    public function testPriceRuleInputOnOneLineAndCategoryTabsOneRow(): void
    {
        $rules = self::read('app/views/products/_price_rules.php');
        self::assertStringContainsString('<td class="rule-cell"><?php if ($__t[\'base\']): ?>base<?php else: ?>+ <input type="text"', $rules);
        self::assertStringContainsString('class="rule-input"', $rules);
        self::assertStringNotContainsString('style="width:6em"', $rules);
        $css = self::read('public_html/assets/css/app.css');
        // D-492: the category sections are the sitewide tab bar (D-472), which wraps on its own; the pill style is gone.
        self::assertStringNotContainsString('.tab-pills', $css);
        self::assertStringContainsString('<div class="tabs-nav" role="tablist" aria-label="Category sections">', self::read('app/views/products/category.php'));
        self::assertStringContainsString('td.rule-cell{white-space:nowrap;}', $css);
        self::assertStringContainsString('td.rule-cell input.rule-input{display:inline-block;width:6em;', $css);
    }

    public function testThicknessPricesWideEnoughAndLegendsInSentenceCase(): void
    {
        $css = self::read('public_html/assets/css/app.css');
        self::assertStringContainsString('.field-grid > fieldset.full{grid-column:1 / -1;}', $css);
        self::assertStringContainsString('.thickness-grid input.grid-price{min-width:14ch;}', $css);
        self::assertStringContainsString('legend.legend-sentence{text-transform:none;}', $css);
        // Sheet a00 (owner "approve all", 5 Dec 2026): legends are sentence case everywhere — the global legend style no longer capitalises.
        self::assertStringContainsString('legend{padding:0 0.5rem;font-weight:700;color:var(--navy);}', $css);
        self::assertDoesNotMatchRegularExpression('/(^|\})legend\{[^}]*capitalize/m', $css);
        // D-335: the supplier price page shows the thickness prices as the price card; the add form keeps a sentence-case legend.
        self::assertStringContainsString('<legend class="legend-sentence">The price the supplier quoted — type one thickness and tick the others to work out from it. It becomes the base for orders.</legend>', self::read('app/views/products/market_prices.php'));
        self::assertStringContainsString('<legend class="legend-sentence">Base for orders</legend>', self::read('app/views/products/_price_add.php'));
        self::assertStringContainsString('<legend class="legend-sentence">CHA + transport (one price per container)</legend>', self::read('app/views/products/_cha_transport.php'));
    }

    public function testSuppliersTableScrollsInsideItsCard(): void
    {
        $this->asUser($this->createTestUser('Managing Director'));
        $page = $this->get('/suppliers');
        self::assertStringContainsString("<div class=\"table-scroll\">\n    <table class=\"list suppliers-table\">", $page);
        self::assertStringContainsString('<div class="row-actions">', $page);
        self::assertStringContainsString('.suppliers-table .row-actions{display:flex;flex-direction:row;flex-wrap:wrap;align-items:center;gap:4px;}', self::read('public_html/assets/css/app.css'));
    }

    public function testPaidInCurrencyRule(): void
    {
        self::assertSame('INR', AssociatePayoutService::payCurrency(['based_in' => 'india', 'currency_code' => 'USD']));
        self::assertSame('INR', AssociatePayoutService::payCurrency(['based_in' => 'india', 'currency_code' => 'INR']));
        // D-469 (owner 4 Dec 2026, confirmed twice; Agreement 7.3 / 7.4): every associate is paid in rupees.
        self::assertSame('INR', AssociatePayoutService::payCurrency(['based_in' => 'abroad', 'currency_code' => 'EUR']));
        self::assertSame('INR', AssociatePayoutService::payCurrency(['based_in' => 'abroad', 'currency_code' => '']));
    }

    private function associate(array $extra): array
    {
        $staff = $this->createTestUser('Admin');
        $tag = strtoupper(bin2hex(random_bytes(3)));
        $id = AssociateRepository::create($extra + ['name' => 'Shots Associate ' . $tag, 'email' => 'associate-' . strtolower($tag) . '@email.com',
            'status' => 'active', 'portal_enabled' => 1], $staff);
        $stmt = Database::connection()->prepare('UPDATE associates SET portal_enabled = 1, currency_code = :c WHERE id = :id');
        $stmt->execute(['c' => $extra['currency_code'], 'id' => $id]);
        AssociateCodeService::issue($id, 'S' . $tag . substr((string) $id, -2));
        return AssociateRepository::find($id);
    }

    private function commissionPage(array $a): string
    {
        $_SESSION = ['_associate_portal_id' => (int) $a['id']];
        return str_replace('&#039;', "'", $this->get('/associate/commission'));
    }

    public function testIndiaAssociateReadsRupeesInBothPlaces(): void
    {
        $page = $this->commissionPage($this->associate(['based_in' => 'india', 'country' => 'India', 'currency_code' => 'USD']));
        self::assertStringContainsString('In Indian rupees, to your verified bank account.</li>', $page);
        self::assertStringNotContainsString('In US dollars, to your verified bank account', $page);
        self::assertStringContainsString('we fix it in Indian rupees at the exchange rate of the buyer\'s payment — it does not change after that. We pay you that rupee amount.', $page); // D-470
    }

    public function testAbroadAssociateReadsRupeesInBothPlaces(): void
    {
        // D-469 (owner 4 Dec 2026, confirmed twice; Agreement 7.4): abroad too, the rupee amount is fixed and sent; his bank converts it.
        $page = $this->commissionPage($this->associate(['based_in' => 'abroad', 'country' => 'Germany', 'currency_code' => 'EUR']));
        self::assertStringContainsString('In Indian rupees, to your verified bank account.</li>', $page);
        self::assertStringContainsString('we fix it in Indian rupees at the exchange rate of the buyer\'s payment — it does not change after that. We send you that rupee amount; your bank turns it into your currency at its own exchange rate', $page);
        self::assertStringNotContainsString('In euros', $page);
    }

    public function testApprovalsBarEmailCountMatchesTheChip(): void
    {
        $md = $this->createTestUser('Managing Director');
        $sales = $this->createTestUser('Export Executive');
        $orderId = $this->createTestOrder($this->createTestClient());
        $pdo = Database::connection();
        $ids = [];
        // One e-mail waiting for Level-2 approval (counted), one already approved and waiting to go out (not an approval).
        $pdo->prepare("INSERT INTO email_log (order_id, template_key, recipient_email, subject, body_snapshot, status, requested_by)
                       VALUES (:o, 'test', 'buyer@email.com', 'PHPUnit shots pending', 'Body', 'pending_approval', :u)")->execute(['o' => $orderId, 'u' => $sales]);
        $ids[] = (int) $pdo->lastInsertId();
        $pdo->prepare("INSERT INTO email_log (order_id, template_key, recipient_email, subject, body_snapshot, status, requested_by, scheduled_at)
                       VALUES (:o, 'test', 'buyer@email.com', 'PHPUnit shots approved', 'Body', 'approved', :u, DATE_ADD(NOW(), INTERVAL 7 DAY))")->execute(['o' => $orderId, 'u' => $sales]);
        $ids[] = (int) $pdo->lastInsertId();
        try {
            $this->asUser($md);
            $page = $this->get('/approvals');
            // App audit 5 Dec 2026: the chips are now the D-472 tab bar (count as a badge).
            // D-512: the page's own tab bar is gone; the menu-bar E-mails count must match the e-mails actually listed.
            \App\Services\ApprovalsInbox::resetCache();
            $__role = Database::connection()->query('SELECT role_id FROM users WHERE id = ' . (int) $md)->fetchColumn();
            $chip = [1 => \App\Services\ApprovalsInbox::counts(\App\Services\ApprovalsInbox::items($md, $__role !== null ? (int) $__role : null))['emails']];
            self::assertSame(1, preg_match('#<a href="/approvals\?tab=emails"[^>]*>E-mails(?: <span class="nav-badge">(\d+)</span>)?</a>#', $page, $bar));
            self::assertGreaterThanOrEqual(1, (int) $chip[1]);
            self::assertSame((int) $chip[1], (int) ($bar[1] ?? 0));
        } finally {
            $pdo->exec("UPDATE email_log SET status = 'cancelled' WHERE id IN (" . implode(',', $ids) . ')');
        }
    }
}
