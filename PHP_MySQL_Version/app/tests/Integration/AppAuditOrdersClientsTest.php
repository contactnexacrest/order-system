<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Config\Database;
use App\Controllers\AgreementController;
use App\Controllers\ClientController;
use App\Controllers\ClientIntakeReviewController;
use App\Controllers\DisputeController;
use App\Controllers\OrderController;
use App\Controllers\PiIntakeReviewController;
use App\Controllers\ReorderRequestController;
use App\Repositories\ClientIntakeRepository;
use App\Repositories\ClientRepository;
use App\Repositories\DisputeRepository;
use App\Repositories\OrderReorderRequestRepository;
use App\Repositories\OrderRepository;
use App\Tests\Support\DbTestCase;

/**
 * App audit 5 Dec 2026 (owner "approve all and fix all bugs too"; mockups a03 Orders and a04 Clients) — the Orders
 * and Clients pages in the one standard style, layout only. Twin: tests/integration/appAuditOrdersClients.test.js.
 */
final class AppAuditOrdersClientsTest extends DbTestCase
{
    private int $adminId;

    protected function setUp(): void
    {
        parent::setUp();
        $_GET = [];
        $_POST = [];
        $this->adminId = $this->createTestUser('Admin');
        $_SESSION = ['_auth_user_id' => $this->adminId];
    }

    protected function tearDown(): void
    {
        $_GET = [];
        $_POST = [];
        $_SESSION = [];
        parent::tearDown();
    }

    private function render(callable $fn, array $get = []): string
    {
        $_GET = $get;
        \App\Services\PermissionService::resetCache();
        ob_start();
        $fn();
        return (string) ob_get_clean();
    }

    // ---------------------------------------------------------------- Orders list

    public function testTheOrdersFindBoxSearchesTheOrderRefAndTheStatusFiltersAreTabs(): void
    {
        $orderId = $this->createTestOrder($this->createTestClient());
        $ref = (string) OrderRepository::find($orderId)['order_reference'];

        $html = $this->render(fn () => (new OrderController())->index([]), ['view' => 'list', 'status' => 'all', 'q' => $ref]);
        self::assertStringContainsString('href="/orders/' . $orderId . '"', $html);
        self::assertStringContainsString('<input type="search" name="q" value="' . htmlspecialchars($ref) . '"', $html);
        self::assertMatchesRegularExpression('#class="tab-btn" aria-selected="true" href="/orders\?status=all&amp;q=[^"]+">All <span class="nav-badge">1</span>#', $html);
        self::assertStringNotContainsString('a card for every order', $html);
        self::assertStringNotContainsString('View Archived Orders', $html);
        self::assertStringNotContainsString('btn-accent', $html);

        $none = $this->render(fn () => (new OrderController())->index([]), ['view' => 'list', 'status' => 'all', 'q' => 'no-such-order-' . bin2hex(random_bytes(4))]);
        self::assertStringContainsString('No order matches this search', $none);
    }

    public function testAnOrderCardShowsAtMostThreeAssigneesThenPlusN(): void
    {
        $users = [];
        for ($i = 0; $i < 5; $i++) {
            $users[] = $this->createTestUser('Export Executive');
        }
        $orderId = $this->createTestOrder($this->createTestClient(), 'FOB', 'Standard — New Buyer', 'USD', null, null, $users);
        $ref = (string) OrderRepository::find($orderId)['order_reference'];

        $html = $this->render(fn () => (new OrderController())->index([]), ['view' => 'list', 'status' => 'all', 'q' => $ref]);
        self::assertSame(3, substr_count($html, 'data-assignee-chip'));
        self::assertMatchesRegularExpression('#data-assignee-more title="[^"]+">\+2</span>#', $html);
    }

    public function testArchivedOrdersRestoreIsNotGreen(): void
    {
        $orderId = $this->createTestOrder($this->createTestClient());
        OrderRepository::archive($orderId, $this->adminId);
        $html = $this->render(fn () => (new OrderController())->archivedIndex([]));
        self::assertStringContainsString('<h1>Archived orders</h1>', $html);
        self::assertStringContainsString('class="btn-sm btn-secondary">Restore</button>', $html);
        self::assertStringNotContainsString('btn-success', $html);
    }

    // ---------------------------------------------------------------- Order forms (bug: "50.00% adv" on Node)

    public function testTheNewOrderPresetShowsWholePercentages(): void
    {
        $html = $this->render(fn () => (new OrderController())->create([]));
        self::assertStringContainsString('Standard — New Buyer (40% adv / 60% bal)', $html);
        self::assertStringNotContainsString('.00% adv', $html);
    }

    public function testTheEditFormLegendsAreSentenceCaseAndFreightAndInsuranceAreTheSameWidth(): void
    {
        $orderId = $this->createTestOrder($this->createTestClient());
        $html = $this->render(fn () => (new OrderController())->editDetails(['id' => (string) $orderId]));
        self::assertStringContainsString('<legend>Commercial terms</legend>', $html);
        self::assertStringContainsString('<legend>Indicative freight / insurance', $html);
        self::assertStringContainsString('<label id="insurance-field">Insurance', $html);
        self::assertStringNotContainsString('id="insurance-field" class="full"', $html);
    }

    // ---------------------------------------------------------------- Quotation requests / PI-stage details

    public function testQuotationRequestsAreCardsWithWaitingAndResolvedTabs(): void
    {
        $id = ClientIntakeRepository::create([
            'company_legal_name' => 'Audit Card Buyer Ltd', 'billing_address' => '1 Audit Street', 'billing_address_line1' => null, 'billing_address_line2' => null,
            'billing_city' => null, 'billing_postcode' => null, 'billing_country' => 'Netherlands', 'vat_eori_tax_no' => null, 'contact_person' => 'Chief Buyer',
            'email' => 'audit-' . bin2hex(random_bytes(4)) . '@intake-audit.example', 'phone' => null, 'country_of_destination' => 'Netherlands',
            'port_of_discharge_text' => null, 'coo_type' => null, 'incoterm_preference' => 'CIF', 'container_type_text' => null, 'buyer_own_reference' => null, 'notes' => null,
        ], '127.0.0.1');

        $html = $this->render(fn () => (new ClientIntakeReviewController())->index([]), ['view' => 'list']);
        self::assertStringContainsString('<h1>Quotation requests</h1>', $html);
        self::assertStringNotContainsString('/quotation-details</code>', $html);
        self::assertMatchesRegularExpression('#data-tab-target="waiting" aria-selected="true">Waiting <span class="nav-badge">\d+</span>#', $html);
        self::assertStringContainsString('Resolved (last 20)', $html);
        self::assertStringContainsString('href="/client-intake?resolved=all#resolved"', $html);
        self::assertStringContainsString('action="/client-intake/' . $id . '/accept"', $html);
        self::assertStringContainsString('<button type="submit" class="btn-sm">Accept</button>', $html);
        self::assertStringContainsString('class="btn-sm btn-danger-outline">Reject&hellip;</button>', $html);
        self::assertStringContainsString('name="reason" class="reason-field"', $html);
        self::assertStringNotContainsString('btn-success', $html);
    }

    public function testPiStageDetailsHasTheMenuNameAndNoPath(): void
    {
        $html = $this->render(fn () => (new PiIntakeReviewController())->index([]), ['view' => 'list']);
        self::assertStringContainsString('<h1>PI-stage details</h1>', $html);
        self::assertStringNotContainsString('/pi-details/', $html);
        self::assertStringContainsString('<details class="how-it-works"><summary>How it works</summary>', $html);
    }

    // ---------------------------------------------------------------- Reorder requests / disputes

    public function testAResolvedReorderRequestShowsItsLinesReadOnlyAndWhoResolvedIt(): void
    {
        $clientId = $this->createTestClient();
        $orderId = $this->createTestOrder($clientId);
        $id = OrderReorderRequestRepository::create($clientId, $orderId, 'Audit reorder.');
        OrderReorderRequestRepository::markRejected($id, $this->adminId, 'The client asked for a new design instead.');
        $name = (string) Database::connection()->query('SELECT name FROM users WHERE id = ' . $this->adminId)->fetchColumn();

        $html = $this->render(fn () => (new ReorderRequestController())->show(['id' => (string) $id]));
        self::assertStringContainsString('data-reorder-resolved', $html);
        self::assertStringContainsString('<span class="badge badge-danger">Rejected</span>', $html);
        self::assertStringContainsString('by ' . htmlspecialchars($name) . ' on ', $html);
        self::assertStringContainsString('Reason: The client asked for a new design instead.', $html);
        self::assertStringNotContainsString('Back to Reorder Requests', $html);
    }

    public function testTheOrderDisputeLogIsCardsNotPillSummaries(): void
    {
        $orderId = $this->createTestOrder($this->createTestClient());
        DisputeRepository::create($orderId, '2026-12-04', 'Buyer', 'Audit dispute card.', null, null);
        $html = $this->render(fn () => (new DisputeController())->forOrder(['id' => (string) $orderId]));
        self::assertStringContainsString('data-dispute-entry', $html);
        self::assertStringContainsString('<strong>Notice 04 Dec 2026</strong>', $html);
        self::assertStringNotContainsString('<summary>2026-12-04', $html);
    }

    // ---------------------------------------------------------------- Clients

    public function testTheClientsListHasFindTabsAndThirtyAPage(): void
    {
        $prefix = 'Audit Paging ' . bin2hex(random_bytes(3));
        for ($i = 0; $i < 31; $i++) {
            $id = $this->createTestClient();
            Database::connection()->prepare('UPDATE clients SET company_legal_name = :n WHERE id = :id')->execute(['n' => sprintf('%s %02d', $prefix, $i), 'id' => $id]);
        }
        $html = $this->render(fn () => (new ClientController())->index([]), ['q' => $prefix]);
        // Owner 5 Dec 2026 ("approve 3"): one tab bar All · Clients · Prospects · Deactivated; counts follow the search.
        self::assertMatchesRegularExpression('#class="tab-btn" aria-selected="true" href="/clients\?q=[^"]+" data-client-tab="all">All <span class="nav-badge">31</span>#', $html);
        self::assertStringContainsString('data-client-tab="clients">Clients <span class="nav-badge">31</span>', $html);
        self::assertStringContainsString('data-client-tab="prospects">Prospects <span class="nav-badge">0</span>', $html);
        self::assertStringContainsString('data-client-tab="inactive">Deactivated <span class="nav-badge">0</span>', $html);
        self::assertStringContainsString('1&ndash;30 of 31', $html);
        self::assertStringContainsString('Next &rsaquo;', $html);
        self::assertSame(30, substr_count($html, $prefix . ' '));
        self::assertStringNotContainsString('+ New Client', $html);
        self::assertStringContainsString('<details class="how-it-works" data-quotation-form-link>', $html);

        $page2 = $this->render(fn () => (new ClientController())->index([]), ['q' => $prefix, 'page' => '2']);
        self::assertStringContainsString('31&ndash;31 of 31', $page2);
    }

    public function testDeactivatedClientsReactivateIsNotGreen(): void
    {
        $id = $this->createTestClient();
        Database::connection()->exec('UPDATE clients SET is_active = 0 WHERE id = ' . $id);
        $ref = (string) ClientRepository::find($id)['client_unique_number'];
        $html = $this->render(fn () => (new ClientController())->inactiveIndex([]), ['q' => $ref]);
        self::assertStringContainsString('class="tab-btn" aria-selected="true" href="/clients/inactive?q=', $html);
        self::assertStringContainsString('data-client-tab="inactive">Deactivated <span class="nav-badge">1</span>', $html);
        self::assertStringContainsString('data-client-tab="all">All <span class="nav-badge">0</span>', $html, 'the active counts follow the search too');
        self::assertStringContainsString('class="btn-sm btn-secondary">Reactivate</button>', $html);
        self::assertStringNotContainsString('btn-success', $html);
    }

    public function testClientEditIsOneFormAndTheAgreementFormsAreOnTheClientPage(): void
    {
        $id = $this->createTestClient();
        $edit = $this->render(fn () => (new ClientController())->editForm(['id' => (string) $id]));
        self::assertSame(1, substr_count($edit, '<form method="post" action="/clients/'), 'one form, one Save');
        self::assertStringNotContainsString('/agreement-footer"', $edit);
        self::assertStringNotContainsString('/agreement/upload"', $edit);
        self::assertStringContainsString('#client-documents">Documents &amp; agreements</a>', $edit);

        $show = $this->render(fn () => (new ClientController())->show(['id' => (string) $id]));
        self::assertStringContainsString('action="/clients/' . $id . '/agreement-footer"', $show);
        self::assertStringContainsString('action="/clients/' . $id . '/agreement/upload"', $show);
        self::assertStringContainsString('<a class="btn btn-sm" href="/orders/create?client_id=' . $id . '">+ New order</a>', $show);
    }

    // ---------------------------------------------------------------- Agreements

    public function testAgreementsHaveOneFilterBarAndANavyAddButton(): void
    {
        $html = $this->render(fn () => (new AgreementController())->index([]), ['view' => 'list']);
        self::assertStringContainsString('<a class="btn" href="/agreements/new">+ Add agreement</a>', $html);
        self::assertStringContainsString('data-agreements-filter', $html);
        self::assertStringNotContainsString('filter-chip', $html);
        $form = $this->render(fn () => (new AgreementController())->create([]));
        self::assertStringContainsString('<button type="submit" class="btn-sm">Save agreement</button> <a class="btn-sm btn-secondary" href="/agreements">Cancel</a>', $form);
    }
}
