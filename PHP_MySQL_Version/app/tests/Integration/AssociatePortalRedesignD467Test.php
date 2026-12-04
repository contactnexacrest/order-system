<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Config\Database;
use App\Helpers\Csrf;
use App\Helpers\Flash;
use App\Helpers\Router;
use App\Repositories\AssociateEventRepository;
use App\Repositories\AssociateRepository;
use App\Services\AssociateCodeService;
use App\Services\AssociatePortalView;
use App\Services\PermissionService;
use App\Tests\Support\DbTestCase;

/**
 * D-467 (owner 4 Dec 2026, mockups docs/mockups/2026-12-04-associate-portal approved): the associate portal's
 * Home (To do, money tiles, code and link with Copy, orders with a progress bar, notices without staff-only lines),
 * My clients (tabs, order links) and My profile (getting-started checklist, tabs, a button per document row).
 * Node twin: associatePortalRedesignD467.test.js.
 */
final class AssociatePortalRedesignD467Test extends DbTestCase
{
    private static ?Router $router = null;
    private int $staff;
    private string $tag;

    private static function router(): Router
    {
        if (self::$router === null) {
            $_SERVER['REQUEST_METHOD'] = 'GET';
            $_SERVER['REQUEST_URI'] = '/__associate-d467-build__';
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
        $this->tag = strtoupper(bin2hex(random_bytes(3)));
        $this->staff = $this->createTestUser('Admin');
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

    private function page(string $path): string
    {
        $_POST = [];
        $_GET = [];
        parse_str((string) parse_url($path, PHP_URL_QUERY), $_GET);
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = $path;
        PermissionService::resetCache();
        ob_start();
        try {
            self::router()->dispatch('GET', (string) parse_url($path, PHP_URL_PATH));
        } finally {
            $body = (string) ob_get_clean();
        }
        return $body;
    }

    private function associate(): array
    {
        $id = AssociateRepository::create(['name' => 'D467 Assoc ' . $this->tag, 'based_in' => 'india', 'currency_code' => 'INR',
            'email' => 'd467-' . bin2hex(random_bytes(4)) . '@assoc.test', 'status' => 'active'], $this->staff);
        Database::connection()->exec("UPDATE associates SET portal_enabled = 1 WHERE id = {$id}");
        AssociateCodeService::issue($id, 'D' . $this->tag);
        $_SESSION = ['_associate_portal_id' => $id];
        return AssociateRepository::find($id);
    }

    public function testTheSmallPiecesAreRight(): void
    {
        self::assertSame(['d', 'd', 'c', '', '', '', '', '', ''], AssociatePortalView::stageBar(3));
        self::assertSame(array_fill(0, 9, 'd'), AssociatePortalView::stageBar(9, 'complete'));
        self::assertTrue(AssociatePortalView::isStaffOnlyEvent('portal_invite'));
        self::assertTrue(AssociatePortalView::isStaffOnlyEvent('lock_ending_30'));
        self::assertFalse(AssociatePortalView::isStaffOnlyEvent('registered_client'));
        self::assertSame(['chip-wait', 'Getting started'], AssociatePortalView::statusChip('invited'));
        self::assertSame('Passport, national ID card, residence permit or driving licence.', AssociatePortalView::kycHelp('id', false));
        foreach (['PHP_MySQL_Version/public_html/assets/js/app.js', 'NODE_MySQL_Version/app/public/js/app.js'] as $js) {
            $s = (string) file_get_contents(dirname(__DIR__, 4) . '/' . $js);
            self::assertStringContainsString("document.querySelectorAll('[data-page-tabs]')", $s, $js);
            self::assertStringContainsString("link.getAttribute('data-fill')", $s, $js);
        }
    }

    public function testHomeShowsToDoCopyButtonsAndOnlyNoticesMeantForHim(): void
    {
        $a = $this->associate();
        AssociateEventRepository::add((int) $a['id'], 'portal_invite', "Set-password link e-mailed {$this->tag}.");
        for ($i = 1; $i <= 7; $i++) {
            AssociateEventRepository::add((int) $a['id'], 'registered_client', "Client notice {$this->tag} #{$i}.");
        }
        $html = $this->page('/associate');
        self::assertStringContainsString('data-status-chip>Active</span>', $html);
        self::assertStringContainsString('<b>Complete your profile and documents</b>', $html);
        self::assertStringContainsString('href="/associate/profile#kyc">Open my documents</a>', $html);
        self::assertStringContainsString('<b>Add your bank details</b>', $html, 'active, no bank details yet');
        self::assertStringContainsString('href="/associate/clients#invite">Invite clients</a>', $html); // D-479: no code or quotation link to copy
        self::assertStringContainsString('href="/associate" class="is-current" aria-current="page"', $html);
        self::assertStringNotContainsString("Set-password link e-mailed {$this->tag}", $html, 'a line written for staff');
        self::assertStringContainsString("Client notice {$this->tag} #7.", $html);
        self::assertStringNotContainsString("Client notice {$this->tag} #2.", $html, '5 notices at first');
        self::assertStringContainsString('href="/associate?notices=all#notices">All notices</a>', $html);
        self::assertStringContainsString("Client notice {$this->tag} #1.", $this->page('/associate?notices=all'));
    }

    public function testMyClientsHasTabsAndEachOrderIsALink(): void
    {
        $a = $this->associate();
        $client = $this->createTestClient();
        Database::connection()->exec("UPDATE clients SET associate_id = {$a['id']}, associate_registered_on = CURDATE() WHERE id = {$client}");
        $order = $this->createTestOrder($client);
        $html = $this->page('/associate/clients');
        self::assertStringContainsString('data-page-tabs', $html);
        self::assertStringNotContainsString('id="code" data-page-tab-panel', $html); // D-479: no "My code" tab
        foreach (['clients', 'invite', 'links'] as $panel) {
            self::assertStringContainsString('id="' . $panel . '" data-page-tab-panel', $html, $panel);
        }
        self::assertStringContainsString('<a href="/associate/orders/' . $order . '">', $html);
        self::assertStringContainsString('class="is-current" aria-current="page">My clients</a>', $html);
    }

    public function testMyProfileHasTheChecklistTabsAndAButtonPerDocument(): void
    {
        $this->associate();
        $html = $this->page('/associate/profile');
        self::assertStringContainsString('<b>Getting started — 0 of 5 done</b>', $html);
        foreach (['contact', 'kyc', 'agreement', 'bank', 'commission'] as $panel) {
            self::assertStringContainsString('id="' . $panel . '" data-page-tab-panel', $html, $panel);
        }
        self::assertStringContainsString('href="#upload-document" data-fill="kind=pan">Upload</a>', $html);
        self::assertStringContainsString('data-fill="kind=video_kyc">Record or upload video</a>', $html);
        self::assertStringContainsString('A clear photo or scan of the front of your PAN card.', $html);
        self::assertStringContainsString('>My profile</a>', $html);
    }

    /** D-484 (owner 4 Dec 2026: "can we show INR and USD in bracket"; "A, go ahead"): ₹ first, the order currency in brackets, on his screens. */
    public function testMoneyShowsRupeesFirstWithTheOrderCurrencyInBrackets(): void
    {
        $a = $this->associate();
        self::assertSame(3, substr_count($this->page('/associate'), '₹0.00 <small class="fc-bracket">(USD 0.00)</small>'), 'nothing yet: ₹0.00 (USD 0.00) on all three tiles');
        $order = $this->createTestOrder($this->createTestClient());
        \App\Config\Database::connection()->prepare("INSERT INTO incentive_payouts (order_id, payee_kind, associate_id, role, amount_inr, amount_fc, currency_code, incentive_month, status, fixed_rate, fixed_on)
            VALUES (:o, 'associate', :a, 'associate', 100800, 1200, 'USD', :m, 'due', 84, CURDATE())")->execute(['o' => $order, 'a' => (int) $a['id'], 'm' => date('Y-m')]);
        $home = $this->page('/associate');
        self::assertStringContainsString('₹1,00,800.00 <small class="fc-bracket">(USD 1,200.00)</small>', $home, 'earned and waiting');
        self::assertStringContainsString('<p class="portal-help" data-fx-note>Each amount is fixed in ₹ at the exchange rate of that buyer&#039;s payment — see each order.</p>', str_replace("'", '&#039;', $home));
        $list = $this->page('/associate/commission');
        self::assertStringContainsString('<span data-inr-first>₹1,00,800.00 <small class="fc-bracket">(USD 1,200.00)</small></span>', $list);
        self::assertStringContainsString('Waiting to be paid: <b>₹1,00,800.00 <small class="fc-bracket">(USD 1,200.00)</small></b>', $list);
        // Printable statement and CSV: rupees first too (owner confirmed twice, 4 Dec 2026).
        $print = $this->page('/associate/commission?print=1');
        self::assertStringContainsString('Waiting to be paid: <b>₹1,00,800.00 <small class="fc-bracket">(USD 1,200.00)</small></b>', $print);
        self::assertStringContainsString('<span data-inr-first>₹1,00,800.00 <small class="fc-bracket">(USD 1,200.00)</small></span>', $print);
        ob_start();
        $_GET = ['format' => 'csv'];
        (new \App\Controllers\AssociatePortalController())->commission([]);
        $csv = (string) ob_get_clean();
        $_GET = [];
        self::assertStringContainsString(',Order,Client,You are paid (INR, fixed),Commission (order currency),Currency,', str_replace('"', '', $csv));
        self::assertStringContainsString(',100800.00,1200.00,USD,', $csv, 'the rupee amount first in each row');
    }

    /** D-484: each order shows ₹ first once fixed; before the buyer has paid in full, the order currency (never a rupee estimate). */
    public function testEachOrderShowsRupeesFirstOnceFixed(): void
    {
        $render = static function (array $o): string { ob_start(); require dirname(__DIR__, 2) . '/views/associate_portal/_commission_cell.php'; return (string) ob_get_clean(); };
        $fixed = $render(['currency_code' => 'USD', 'commission' => ['amount' => 1200, 'rate_text' => '3%', 'fixed_inr' => 100800.0, 'fixed_rate' => 84.0, 'state' => 'earned', 'label' => 'Earned', 'currency' => 'USD', 'fixed_on' => '2027-03-15']]);
        self::assertStringContainsString('<span data-inr-first>₹1,00,800.00 <small class="fc-bracket">(USD 1,200.00)</small></span> <small class="muted">(3%)</small>', $fixed);
        $later = $render(['currency_code' => 'USD', 'commission' => ['amount' => 1200, 'rate_text' => '3%', 'fixed_inr' => null, 'fixed_rate' => null, 'state' => 'expected', 'label' => 'Expected']]);
        self::assertStringContainsString('USD 1,200.00 <small class="muted" data-inr-later>— in ₹ once the buyer has paid in full</small>', $later);
        self::assertStringNotContainsString('₹1', $later);
    }
}
