<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Controllers\EmailSettingsController;
use App\Controllers\SignatoryController;
use App\Tests\Support\DbTestCase;

/**
 * Settings redesign (owner 5 Dec 2026, "approve all"; mockups s5 and s6 in
 * docs/mockups/2026-12-05-settings-audit). Layout only: Signatories and E-mail settings get
 * D-472 tabs; field names, POST targets, permissions and what is saved are unchanged.
 * Node twin: tests/integration/settingsTabsSignatoriesEmail.test.js.
 */
final class SettingsTabsSignatoriesEmailTest extends DbTestCase
{
    private function render(object $controller): string
    {
        $_SESSION = ['_auth_user_id' => $this->createTestUser('Admin')];
        ob_start();
        $controller->index([]);
        return (string) ob_get_clean();
    }

    public function testSignatoriesHasFourTabsShortHelpAndPlainDocumentNames(): void
    {
        $html = $this->render(new SignatoryController());
        self::assertStringContainsString('data-page-tabs', $html);
        foreach (['sig-designations' => 'Designations', 'sig-default' => 'Default signatory', 'sig-per-doc' => 'Per document', 'sig-people' => 'People &amp; signatures'] as $id => $label) {
            self::assertMatchesRegularExpression('#<button type="button" class="tab-btn" data-tab-target="' . $id . '" aria-selected="(true|false)">' . preg_quote($label, '#') . '</button>#', $html);
            self::assertStringContainsString('id="' . $id . '" data-page-tab-panel', $html);
        }
        self::assertStringContainsString('Order used: a choice made when generating &rarr; the default for that document &rarr; the default signatory.', $html);
        self::assertStringContainsString('<summary>How it works</summary>', $html);
        self::assertStringContainsString('href="/company-assets">Assets</a>', $html);
        self::assertStringContainsString('data-table-filter="#sig-people-table"', $html, 'Find a person (people tab)');
        self::assertStringContainsString('id="sig-people-table"', $html);
        // "(global default)" is now "Default signatory"; every Save is the same navy small button.
        self::assertStringNotContainsString('(global default)', $html);
        self::assertStringContainsString('<option value="">Default signatory</option>', $html);
        self::assertStringNotContainsString('btn-success', $html);
        self::assertStringContainsString('<label style="white-space:nowrap"><input type="checkbox" name="use_designation_seal"', $html);
        // Plain document name first, the code small and grey under it.
        $name = (string) \App\Config\Database::connection()->query("SELECT name FROM document_types WHERE code = 'AMD'")->fetchColumn();
        self::assertStringContainsString(htmlspecialchars($name) . '<br><span class="muted small">AMD</span>', $html);
        self::assertStringNotContainsString('AMD — ', $html);
        // Same form targets and field names as before.
        foreach (['action="/signatories/designations"', 'action="/signatories/global-default"', 'action="/signatories/document-types/', 'name="use_designation_seal"'] as $needle) {
            self::assertStringContainsString($needle, $html);
        }
    }

    public function testEverySignatoryPostReturnsToTheTabItCameFrom(): void
    {
        $src = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Controllers/SignatoryController.php');
        $expect = ['createDesignation' => 'sig-designations', 'toggleDesignation' => 'sig-designations', 'updateDesignation' => 'sig-designations', 'deleteDesignation' => 'sig-designations',
            'setEligibility' => 'sig-people', 'uploadUserAsset' => 'sig-people', 'deactivateUserAsset' => 'sig-people', 'setGlobalDefault' => 'sig-default', 'setDocumentTypeDefault' => 'sig-per-doc'];
        foreach ($expect as $fn => $tab) {
            self::assertSame(1, preg_match('#function ' . $fn . '\(.*?\n    }\n#s', $src, $m), $fn);
            self::assertStringNotContainsString("Location: /signatories');", $m[0], "{$fn} must return to its tab");
            self::assertStringContainsString("Location: /signatories#{$tab}'", $m[0], $fn);
        }
    }

    public function testEmailSettingsHasOneTabPerSectionAndKeepsOneForm(): void
    {
        $html = $this->render(new EmailSettingsController());
        foreach (['email-login' => 'Log-in &amp; access', 'email-orders' => 'Orders &amp; documents', 'email-associates' => 'Associates', 'email-staff' => 'Staff', 'email-alerts' => 'Alerts &amp; targets'] as $id => $label) {
            self::assertMatchesRegularExpression('#data-tab-target="' . $id . '" aria-selected="(true|false)">' . preg_quote($label, '#') . '</button>#', $html);
            self::assertStringContainsString('id="' . $id . '" data-page-tab-panel', $html);
        }
        self::assertSame(1, substr_count($html, 'action="/admin/email-settings"'), 'still one form, one reason');
        // The testing-mode box sits above the tabs; reason and Save below them, outside every panel.
        self::assertLessThan(strpos($html, 'data-page-tabs'), strpos($html, 'data-testid="email-testing-mode"'));
        self::assertGreaterThan(strpos($html, 'id="email-alerts"'), strpos($html, 'name="reason"'));
        self::assertStringContainsString('data-email-kind="login_code"', $html);
        self::assertStringContainsString('name="on[buyer_documents|associate]"', $html);
    }

    public function testSalesTargetAlertsShowChipsAndAChangeFoldWithTheSameInputNames(): void
    {
        $html = $this->render(new EmailSettingsController());
        foreach (array_keys(\App\Services\SalesTargetService::ALERTS) as $kind) {
            self::assertStringContainsString('data-testid="target-alert-chips-' . $kind . '"', $html);
            self::assertMatchesRegularExpression('#id="target-alert-' . $kind . '".*?<details class="target-alert-change"[^>]*>\s*<summary class="btn-sm btn-secondary">Change</summary>.*?name="target_alerts\[' . $kind . '\]\[\]"#s', $html);
        }
        self::assertStringContainsString('<input type="hidden" name="target_alerts_present" value="1">', $html);
        self::assertStringContainsString('class="chip chip-info"', $html);
    }
}
