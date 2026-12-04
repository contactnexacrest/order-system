<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Config\Database;
use App\Controllers\ClientPortalController;
use App\Services\ClientPortalView;
use App\Tests\Support\DbTestCase;

/**
 * D-471 (owner 4 Dec 2026: "approve buyer mockups, go with recommendation"; mockups
 * docs/mockups/2026-12-04-buyer-portal 1–4). Node twin: tests/integration/buyerPortalD471.test.js.
 */
final class BuyerPortalD471Test extends DbTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $_SESSION = [];
    }

    public function testWhatWaitsForTheBuyerFollowsTheExistingRules(): void
    {
        $o = ['id' => 1, 'status' => 'active', 'current_stage_number' => 3];
        // OC open, no PO, PI issued (no refusal), no payment told → confirm, PO, payment.
        $w = ClientPortalView::waiting($o, ['acknowledged_at' => null], 0, false, null, [], null);
        self::assertSame(['confirm', 'po', 'payment'], array_column($w, 'key'));
        self::assertSame('Please check the Order Confirmation and confirm your order.', ClientPortalView::nextLine($o, $w));
        self::assertSame('Waiting for you: confirm, PO, payment', ClientPortalView::waitingChip($w));
        // Before the PI (D-206) no payment item; once the advance is received the PO upload is closed (D-127).
        self::assertSame(['po'], array_column(ClientPortalView::waiting($o, null, 0, false, 'You can tell us about a payment after we send you the proforma invoice for this order.', [], null), 'key'));
        self::assertSame([], ClientPortalView::waiting($o, ['acknowledged_at' => '2026-12-04 10:00:00'], 0, true, null, [], null));
        // The advance already told us about → no payment item.
        self::assertSame(['po'], array_column(ClientPortalView::waiting($o, null, 0, false, null, [['payment_type' => 'advance']], null), 'key'));
        $w2 = ClientPortalView::waiting($o, null, 0, false, null, [], null);
        self::assertSame('Upload your signed purchase order and pay the advance. Production starts when your advance reaches us.', ClientPortalView::nextLine($o, $w2));
        // A review only once shipped (D-133) and not yet given; nothing on a cancelled order.
        $shipped = ['id' => 1, 'status' => 'complete', 'current_stage_number' => 9];
        self::assertSame(['review'], array_column(ClientPortalView::waiting($shipped, null, 1, true, null, [], null), 'key'));
        self::assertSame([], ClientPortalView::waiting($shipped, null, 1, true, null, [], ['rating' => 5]));
        self::assertSame([], ClientPortalView::waiting(['id' => 1, 'status' => 'cancelled'], null, 0, false, null, [], null));
        self::assertSame('Your order has shipped. Thank you.', ClientPortalView::nextLine($shipped, []));
    }

    public function testTheTrackHasFiveStepsAndNoneForACancelledOrder(): void
    {
        self::assertSame(['d', 'c', '', '', ''], ClientPortalView::track(['status' => 'active', 'current_stage_number' => 3]));
        self::assertSame(['d', 'd', 'd', 'c', ''], ClientPortalView::track(['status' => 'active', 'current_stage_number' => 7]));
        self::assertSame(['d', 'd', 'd', 'd', 'd'], ClientPortalView::track(['status' => 'shipped_docs_sent', 'current_stage_number' => 9]));
        self::assertSame([], ClientPortalView::track(['status' => 'lost', 'current_stage_number' => 2]));
    }

    public function testProductLineQuantityAndPoNumber(): void
    {
        self::assertSame('Black Galaxy Granite Slabs, 420 SQM and 1 more', ClientPortalView::productLine([['description' => 'Black Galaxy Granite Slabs', 'quantity' => '420.000', 'unit' => 'SQM'], ['description' => 'X', 'quantity' => 1, 'unit' => 'PCS']]));
        self::assertSame('1,250.5', ClientPortalView::qty('1250.500'));
        self::assertNull(ClientPortalView::poNumber(['buyers_po_ref' => 'NIL']));
        self::assertSame('PO-2026-0142', ClientPortalView::poNumber(['buyers_po_ref' => ' PO-2026-0142 ']));
    }

    public function testLatestFromUsIsNewestFirstAndLeavesOutDocumentsWhenDownloadsAreHidden(): void
    {
        $per = [['order' => ['id' => 7, 'order_reference' => 'NC/SC/ORD/26/0312010'],
            'documents' => [['id' => 3, 'document_type_name' => 'Proforma Invoice', 'generated_at' => '2026-12-03 10:00:00']],
            'comments' => [['author_type' => 'staff', 'body' => 'Samples dispatched today.', 'created_at' => '2026-12-04 09:00:00'], ['author_type' => 'client', 'body' => 'Thanks', 'created_at' => '2026-12-04 10:00:00']]]];
        $l = ClientPortalView::latest($per, false);
        self::assertSame(['Message from NexaCrest on NC/SC/ORD/26/0312010: "Samples dispatched today."', 'Proforma Invoice ready — NC/SC/ORD/26/0312010'], array_column($l, 'text'));
        self::assertSame('/client/orders/7#order-updates', $l[0]['url']);
        self::assertSame('/client/documents/3/download', $l[1]['url']);
        self::assertSame(['Message from NexaCrest on NC/SC/ORD/26/0312010: "Samples dispatched today."'], array_column(ClientPortalView::latest($per, true), 'text'));
    }

    public function testTheDashboardShowsWaitingForYouAndTheOrderTabs(): void
    {
        $clientId = $this->createTestClient();
        $orderId = $this->createTestOrder($clientId);
        $_SESSION['_client_portal_client_id'] = $clientId;
        ob_start();
        (new ClientPortalController())->dashboard([]);
        $html = (string) ob_get_clean();
        $ref = (string) Database::connection()->query('SELECT order_reference FROM orders WHERE id = ' . $orderId)->fetchColumn();
        self::assertStringContainsString('data-buyer-todo', $html);
        self::assertStringContainsString('Upload your signed purchase order — ' . $ref, $html);
        self::assertStringContainsString('href="/client/orders/' . $orderId . '#purchase-order"', $html);
        self::assertStringContainsString('data-tab-target="orders-active"', $html);
        self::assertStringContainsString('Active (1)', $html);
        self::assertStringContainsString('class="buyer-track"', $html);
        self::assertStringContainsString('Latest from us', $html);
    }

    public function testMyAccountShowsCompanyDetailsReadOnlyAndTheRememberedComputers(): void
    {
        $clientId = $this->createTestClient();
        $_SESSION['_client_portal_client_id'] = $clientId;
        $render = static function (): string {
            ob_start();
            (new ClientPortalController())->showAccount([]);
            return (string) ob_get_clean();
        };
        $html = $render();
        self::assertStringContainsString('data-tab-target="company"', $html);
        self::assertStringContainsString('data-tab-target="login"', $html);
        self::assertStringContainsString('No computer is remembered', $html);
        self::assertStringNotContainsString('<input type="text"', $html, 'company details are read-only');
        Database::connection()->prepare("INSERT INTO outside_remembered_devices (party, party_id, selector, validator_hash, password_fp, expires_at) VALUES ('client', :id, :s, :v, :f, DATE_ADD(NOW(), INTERVAL 30 DAY))")
            ->execute(['id' => $clientId, 's' => substr(bin2hex(random_bytes(12)), 0, 24), 'v' => str_repeat('a', 64), 'f' => str_repeat('b', 64)]);
        $html = $render();
        self::assertStringContainsString('Remembered computers: <b>1</b>', $html);
        self::assertStringContainsString('action="/client/account/forget-devices"', $html);
    }
}
