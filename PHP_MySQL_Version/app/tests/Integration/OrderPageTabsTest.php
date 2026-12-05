<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Controllers\OrderController;
use App\Repositories\OrderProductRepository;
use App\Services\OrderTabsView;
use App\Tests\Support\DbTestCase;

/**
 * App audit (owner "approve all and fix all bugs too", 5 Dec 2026; mockup docs/mockups/2026-12-05-app-audit a03):
 * below At a glance the staff order page sits in the sitewide tab bar (D-472) — Steps (every step card, in order),
 * Products, Payments, Documents, Communication, Admin — plus the bugs found with it. Layout and words only.
 * Node twin: tests/integration/orderPageTabs.test.js.
 */
final class OrderPageTabsTest extends DbTestCase
{
    private function render(int $orderId, int $userId): string
    {
        $_SESSION['_auth_user_id'] = $userId;
        ob_start();
        (new OrderController())->show(['id' => (string) $orderId]);
        return (string) ob_get_clean();
    }

    /** The text between a panel's opening tag and the next panel's (or the end of the tab area). */
    private function panel(string $html, string $id): string
    {
        $start = strpos($html, '<div id="' . $id . '" data-page-tab-panel');
        self::assertNotFalse($start, $id . ' panel is on the page');
        $next = strpos($html, 'data-page-tab-panel', $start + 40);
        $end = strpos($html, '<!-- /order-tabs -->', $start);
        return substr($html, $start, ($next !== false && $next < $end ? $next : $end) - $start);
    }

    public function testTheTabsWordsAndPeopleHelpers(): void
    {
        self::assertSame(['order-tab-steps', 'order-tab-products', 'order-tab-payments', 'order-tab-documents', 'order-tab-communication', 'order-tab-admin'],
            array_column(OrderTabsView::tabs(true, 0, 0), 'id'));
        self::assertNotContains('order-tab-admin', array_column(OrderTabsView::tabs(false, 0, 0), 'id'), 'Admin only for those who may override');
        $tabs = array_column(OrderTabsView::tabs(false, 2, 3), 'count', 'id');
        self::assertSame(['order-tab-steps' => 0, 'order-tab-products' => 2, 'order-tab-payments' => 0, 'order-tab-documents' => 3, 'order-tab-communication' => 0], $tabs);
        self::assertSame('In review', OrderTabsView::statusWord('in_review'));
        self::assertSame('Pending approval', OrderTabsView::statusWord('pending_approval'));
        self::assertSame('<span class="badge badge-success">Approved</span>', OrderTabsView::statusBadge('approved'));
        self::assertSame('<span class="badge badge-muted">Draft</span>', OrderTabsView::statusBadge('draft'));
        // "Executive Director (Executive Director)" read twice in the reviewer / assignee lists.
        self::assertSame('Executive Director', OrderTabsView::personLabel('Executive Director', 'Executive Director'));
        self::assertSame('Asha (Export Executive)', OrderTabsView::personLabel('Asha', 'Export Executive'));
        self::assertSame('Asha', OrderTabsView::personLabel('Asha', null));
        self::assertSame('MM Executive Director', OrderTabsView::personLabel('MM Executive Director', 'Executive Director'));
    }

    public function testThePanelsSitInTheirTabsAndStepsKeepTheirOrder(): void
    {
        $userId = $this->createTestUser('Admin');
        $orderId = $this->createTestOrder($this->createTestClient(), 'FOB');
        OrderProductRepository::add($orderId, 1, 'Granite Slab', null, null, '10', false, 'sqm', '50', '680222');
        $html = $this->render($orderId, $userId);

        self::assertStringContainsString('<div class="staff-tabs order-tabs" id="order-tabs" data-page-tabs data-order-tabs>', $html);
        preg_match_all('/data-tab-target="(order-tab-[a-z]+)"/', $html, $m);
        self::assertSame(['order-tab-steps', 'order-tab-products', 'order-tab-payments', 'order-tab-documents', 'order-tab-communication', 'order-tab-admin'], $m[1]);
        self::assertStringContainsString('data-tab-target="order-tab-steps" aria-controls="order-tab-steps" aria-selected="true">Steps</button>', $html);
        self::assertStringContainsString('id="step-products"', $this->panel($html, 'order-tab-products'));
        self::assertStringContainsString('id="payment-overview"', $this->panel($html, 'order-tab-payments'));
        self::assertStringContainsString('id="document-review-approval"', $this->panel($html, 'order-tab-documents'));
        self::assertStringContainsString('id="order-updates"', $this->panel($html, 'order-tab-communication'));
        self::assertStringContainsString('<h2>Admin Override</h2>', $this->panel($html, 'order-tab-admin'));
        self::assertStringContainsString('Force-Generate a Document', $this->panel($html, 'order-tab-admin'));
        // Every step card stays in Steps, in its order (D-473: "with step, sequentially").
        $steps = $this->panel($html, 'order-tab-steps');
        $last = -1;
        foreach (['phase-booking', 'step-1-quotation-prepare', 'step-group-stage-2', 'step-group-stage-4', 'phase-production', 'phase-shipment', 'order-financials', 'step-group-stage-9', 'step-complete', 'phase-aftersales', 'step-additional-documents', 'disputes'] as $id) {
            $pos = strpos($steps, 'id="' . $id . '"');
            self::assertNotFalse($pos, $id . ' is in the Steps tab');
            self::assertGreaterThan($last, $pos, $id . ' keeps its place in the sequence');
            $last = $pos;
        }
        // Payment Overview's own Snapshot / Ledger / Full Status switch never counts as a page tab.
        self::assertStringContainsString('data-subtab-target="payment-overview-snapshot"', $html);
        self::assertStringNotContainsString('data-tab-target="payment-overview-', $html);
        // A link or #anchor into a closed tab opens it (stage dots, Next step, "see Payment Overview", redirects after a save).
        self::assertStringContainsString('function showTabOf(el)', $html);
        self::assertStringContainsString('showTabOf(el);', $html);
        self::assertStringContainsString("showTab(stepsPanel);", $html);
        // One numbering: the Next step names the step card and says which of the 9 stages it is in.
        self::assertStringContainsString('Next step — Step 1: Prepare Quotation.</b> <span class="muted small" data-next-stage>(stage 1 of 9 on the line above:', $html);
    }

    public function testWordingFixesAndTheProductsCard(): void
    {
        $userId = $this->createTestUser('Admin');
        $orderId = $this->createTestOrder($this->createTestClient(), 'FOB');
        OrderProductRepository::add($orderId, 1, 'Granite Slab', null, null, '10', false, 'sqm', '50', '680222');
        $html = $this->render($orderId, $userId);
        self::assertStringNotContainsString('listed in the sidebar', $html);
        self::assertStringNotContainsString('(D-449)', $html);
        self::assertStringNotContainsString('Rule D-212', $html);
        self::assertStringContainsString('Every generated document for this order is listed in the Documents tab.', $html);
        self::assertStringContainsString('are attached in the Steps tab, at <a href="#step-additional-documents">Step 14 &middot; Additional Documents</a>.</p>', $html);
        self::assertStringContainsString('additional-documents/removed">Show removed documents</a>', $html);
        // One "Products" heading: the card is "Products", the table inside "Goods (n lines)".
        self::assertStringContainsString('<h3>Goods (1 line)</h3>', $html);
        self::assertStringNotContainsString('<h3>Products (', $html);
        self::assertStringContainsString('class="btn-sm btn-danger-outline">Delete</button>', $html);
        // Long grey paragraphs fold into "How it works".
        self::assertStringContainsString('<details class="how-it-works" data-communication-how><summary>How it works</summary>', $html);
        self::assertStringContainsString('<details class="how-it-works" data-step-note><summary>How it works</summary>', $html);
        self::assertStringNotContainsString('Executive Director (Executive Director)', $html);
    }

    public function testTheLockedGatesSayWhatUnlocksThem(): void
    {
        $userId = $this->createTestUser('Admin');
        $orderId = $this->createTestOrder($this->createTestClient(), 'FOB');
        $html = $this->render($orderId, $userId);
        self::assertStringContainsString('<p class="muted">Generate the Quotation first to unlock this gate.</p>', $html);
        self::assertStringContainsString('<p class="muted">Clear the advance payment first to unlock this gate.</p>', $html);
    }

    public function testAnApprovedDocumentIsNeverAlsoNotSentForReview(): void
    {
        $userId = $this->createTestUser('Admin');
        $orderId = $this->createTestOrder($this->createTestClient(), 'FOB');
        $this->createTestDocument($orderId, 'QT', 'approved'); // approved, no reviewer row (as on order 44 / 55)
        $html = $this->render($orderId, $userId);
        $docs = $this->panel($html, 'order-tab-documents');
        self::assertStringContainsString('<span class="review-pill good">✓ Approved</span>', $docs);
        self::assertStringNotContainsString('Not sent for review', $docs);
        self::assertStringNotContainsString('Not yet sent for review', $docs);
        // The Status column says it in words, as a badge.
        self::assertStringContainsString('<span class="badge badge-success">Approved</span>', $docs);
        // A draft with no reviewer still asks for one.
        $orderId2 = $this->createTestOrder($this->createTestClient(), 'FOB');
        $this->createTestDocument($orderId2, 'QT', 'draft');
        $docs2 = $this->panel($this->render($orderId2, $userId), 'order-tab-documents');
        self::assertStringContainsString('⚠ Not sent for review', $docs2);
        self::assertStringContainsString('<span class="badge badge-muted">Draft</span>', $docs2);
    }
}
