<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Controllers\ClientController;
use App\Controllers\OrderController;
use App\Repositories\OrderProductRepository;
use App\Services\ClientStaffView;
use App\Services\OrderTopView;
use App\Tests\Support\DbTestCase;

/**
 * D-473 (owner 4 Dec 2026: "approve staff mockups, go with recommendation"; layout only — every step
 * and gate unchanged). Node twin: tests/integration/staffPagesD473.test.js.
 */
final class StaffPagesD473Test extends DbTestCase
{
    public function testTheNextStepNamesTheCurrentStepAndWhatItWaitsOn(): void
    {
        self::assertSame(['step' => '1', 'title' => 'Prepare Quotation', 'anchor' => 'step-1-quotation-prepare',
            'waiting' => '1 line is below the lowest price for this order — raise the price or ask the MD to approve it.'], OrderTopView::nextStep('1', 'active', false, 1));
        self::assertSame(['step' => '7', 'title' => 'Supplier PO', 'anchor' => 'step-group-stage-5', 'waiting' => null], OrderTopView::nextStep('s7', 'active', false, 2));
        self::assertSame('2 lines are below the lowest price for this order — raise the price or ask the MD to approve it.', OrderTopView::nextStep('5', 'active', false, 2)['waiting']);
        self::assertNull(OrderTopView::nextStep('3', 'lost', false, 0));
        self::assertNull(OrderTopView::nextStep('13', 'active', true, 0));
    }

    public function testTheClientSummaryFactsAndNeedsAttention(): void
    {
        $orders = [['id' => 1, 'status' => 'active'], ['id' => 2, 'status' => 'complete'], ['id' => 3, 'status' => 'shipped_docs_sent']];
        $sv = ClientStaffView::summary($orders, false, ['limit' => null, 'open_orders' => 1, 'warning' => null], null, 0);
        self::assertSame([
            ['k' => 'Orders', 'v' => '3', 's' => '1 active · 2 shipped', 'tab' => 'client-orders'],
            ['k' => 'ECGC credit limit', 'v' => 'Not recorded', 's' => 'open orders not covered', 'alert' => true, 'tab' => 'ecgc'],
            ['k' => 'Portal login', 'v' => 'Not created yet', 's' => 'made when the first advance clears', 'tab' => 'client-portal'],
            ['k' => 'Agreements', 'v' => 'None', 's' => 'add one if signed', 'tab' => 'client-documents'],
        ], $sv['facts']);
        self::assertSame([['text' => 'No ECGC credit limit recorded — 1 open order not covered', 'button' => 'Record limit', 'tab' => 'ecgc']], $sv['attention']);
        $sv = ClientStaffView::summary([], false, null, ['is_active' => 1, 'last_login_at' => '2026-12-04 10:20:00'], null);
        self::assertSame(['Orders', 'Portal login'], array_column($sv['facts'], 'k'));
        self::assertSame('last login 04 Dec 2026', $sv['facts'][1]['s']);
        self::assertSame('USD 1,250.00 + EUR 90.00', ClientStaffView::money(['USD' => 1250.0, 'EUR' => 90.0, 'GBP' => 0.0]));
    }

    public function testTheOrderPageTopIsLaidOutAsApprovedWithTheActionsUnderMore(): void
    {
        $userId = $this->createTestUser('Admin');
        $orderId = $this->createTestOrder($this->createTestClient(), 'FOB');
        OrderProductRepository::add($orderId, 1, 'Granite Slab', null, null, '10', false, 'sqm', '50', '680222');
        $_SESSION['_auth_user_id'] = $userId;
        ob_start();
        (new OrderController())->show(['id' => (string) $orderId]);
        $html = (string) ob_get_clean();
        self::assertStringContainsString('data-order-next', $html);
        self::assertStringContainsString('Next step — Step 1: Prepare Quotation.', $html);
        self::assertStringContainsString('href="#step-1-quotation-prepare">Open step 1</a>', $html);
        self::assertStringContainsString('<button type="submit" form="order-archive-form">Archive order</button>', $html);
        self::assertStringContainsString('onclick="openMarkLost()">Mark as lost&hellip;</button>', $html);
        self::assertStringContainsString('id="order-archive-form" hidden', $html);
        self::assertStringContainsString('id="order-mark-lost" hidden', $html);
        self::assertStringContainsString('class="assignee-add"', $html);
        self::assertStringContainsString('data-glance-facts', $html);
        self::assertStringContainsString('<details class="glance-more" open>', $html);
    }

    public function testTheClientPageHasTheSummaryAndTabs(): void
    {
        $userId = $this->createTestUser('Admin');
        $clientId = $this->createTestClient();
        $this->createTestOrder($clientId, 'FOB');
        $_SESSION['_auth_user_id'] = $userId;
        ob_start();
        (new ClientController())->show(['id' => (string) $clientId]);
        $html = (string) ob_get_clean();
        self::assertStringContainsString('data-client-facts', $html);
        foreach (['client-overview', 'client-orders', 'client-documents', 'client-portal', 'client-admin'] as $tab) {
            self::assertStringContainsString('data-tab-target="' . $tab . '"', $html);
        }
        self::assertStringContainsString('Needs attention', $html);
        self::assertStringContainsString('Same as everyone (currently', $html);
        self::assertStringNotContainsString('Inherit global default', $html);
        self::assertStringContainsString('+ New Order for this client', $html);
        self::assertStringContainsString('<details class="open-form"><summary>Change buyer inquiry ref&hellip;</summary>', $html);
    }
}
