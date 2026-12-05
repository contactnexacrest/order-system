<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Controllers\AdminOverrideController;
use App\Tests\Support\DbTestCase;

/**
 * 90-item backlog "sitewide collapsible sections beyond Settings": the
 * independently-collapsible, per-browser-remembered <details> pattern
 * 90-item backlog #27 built for Company Settings was inline in
 * views/settings/index.php's own <script>, keyed to class="settings-
 * section" — nothing else in the app could reuse it without copy-pasting
 * the same ~10 lines of JS. The persistence logic moved to
 * views/layout/base.php (every page already loads this layout), keyed to
 * the generic class="collapsible-section" instead, and the Admin Field
 * Overrides screen (Document Reference Formats / Terms & Conditions,
 * Legal Terms & Definitions / Payment Presets — three large, independent
 * <form> sections on one long scroll, same shape as Settings) is the
 * first page beyond Settings to actually use it.
 *
 * Deliberately NOT applied to the order page (views/orders/show.php):
 * investigating it first turned up an existing, more capable mechanism
 * already solving the same "one long page" problem — each top-level
 * .section is a tab-like "panel" switched via an auto-built sidebar
 * (order-sidebar/order-panels, see the <script> at the bottom of that
 * view), found by `el.classList.contains('section')`. Wrapping those in
 * <details class="collapsible-section"> (dropping the "section" class in
 * the process) silently broke that panel switcher — nothing throws, the
 * sidebar just populates empty and every panel stays permanently hidden.
 * Reverted; a page that already has an equivalent-or-better mechanism
 * doesn't need a second, conflicting one layered on top.
 */
final class SitewideCollapsibleSectionsTest extends DbTestCase
{
    private function renderAdminOverridesPage(): string
    {
        $_SESSION['_auth_user_id'] = $this->createTestUser('Admin');
        ob_start();
        (new AdminOverrideController())->index([]);
        return (string) ob_get_clean();
    }

    /**
     * Settings audit s3 (5 Dec 2026, D-472): Admin Overrides has since moved from three stacked
     * <details> sections to page tabs (AdminOverridesTabsTest) — no collapsible section is left,
     * and each form still renders inside its own tab panel.
     */
    public function testAdminOverridesNowUsesTabsInsteadOfCollapsibleSections(): void
    {
        $html = $this->renderAdminOverridesPage();

        self::assertStringNotContainsString('<details class="collapsible-section" data-category="admin-overrides-', $html);
        self::assertMatchesRegularExpression(
            '/<div id="tab-reference-numbers" data-page-tab-panel>.*?<form[^>]*action="\/admin\/overrides\/document-types"[^>]*>.*?name="ref_format\[/s',
            $html
        );
    }

    public function testTheSharedCollapsibleSectionScriptIsLoadedFromTheSitewideLayout(): void
    {
        $html = $this->renderAdminOverridesPage();

        // the mechanism now lives in views/layout/base.php (every page
        // loads this layout), not duplicated per-page — proven here by
        // its presence on a page (Admin Overrides) that never had any
        // collapsible-section JS of its own before this change.
        self::assertStringContainsString("querySelectorAll('.collapsible-section[data-category]')", $html);
        self::assertStringContainsString("'settings-section-open:' + details.dataset.category", $html);
    }
}
