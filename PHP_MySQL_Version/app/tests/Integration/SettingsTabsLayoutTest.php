<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Config\Database;
use App\Controllers\SettingsController;
use App\Helpers\SettingLabels;
use App\Repositories\CompanySettingsRepository;
use App\Tests\Support\DbTestCase;

/**
 * Settings redesign (owner "approve all", 5 Dec 2026, mockup s2 — Settings › Company): one short intro line
 * and a closed "How it works"; a "Find a setting" box (no name — never submitted); the sections grouped
 * in D-472 tabs (Security = #settings-security, Zoho = #settings-zoho for the menu bar); the SMTP / Zoho
 * Books test forms shown with their tab but never inside the settings form; "Password rules" as
 * tick-boxes that send back the same JSON. Layout only: the ONE form still sends every setting of every
 * tab, so a save made while one tab is open keeps every other value. Node twin: settingsTabsLayout.test.js.
 */
final class SettingsTabsLayoutTest extends DbTestCase
{
    private int $userId;
    private string $originalTimeout;

    protected function setUp(): void
    {
        parent::setUp();
        $_POST = [];
        $this->userId = $this->createTestUser('Admin');
        $_SESSION = ['_auth_user_id' => $this->userId];
        $this->originalTimeout = (string) CompanySettingsRepository::get('session_timeout_staff_minutes');
    }

    protected function tearDown(): void
    {
        CompanySettingsRepository::set('session_timeout_staff_minutes', $this->originalTimeout, $this->userId);
        $_POST = [];
        parent::tearDown();
    }

    private function render(): string
    {
        ob_start();
        (new SettingsController())->index([]);
        return (string) ob_get_clean();
    }

    public function testTabsWithTheMenuBarIdsAndEverySectionInATab(): void
    {
        $html = $this->render();
        self::assertStringContainsString('<div data-page-tabs id="settings-tabs">', $html);
        foreach (['Company &amp; bank', 'Documents &amp; orders', 'E-mail', 'Security', 'Zoho', 'Export &amp; tax', 'Screen layout'] as $title) {
            self::assertMatchesRegularExpression('/<button type="button" class="tab-btn" data-tab-target="settings-[a-z]+" aria-selected="(true|false)">' . preg_quote($title, '/') . '<\/button>/', $html, $title);
        }
        self::assertStringContainsString('id="settings-security" data-page-tab-panel', $html);
        self::assertStringContainsString('id="settings-zoho" data-page-tab-panel', $html);
        // The Security section sits in the Security tab, Zoho Books in the Zoho tab.
        self::assertMatchesRegularExpression('/id="settings-security" data-page-tab-panel.*?data-category="security"/s', $html);
        self::assertMatchesRegularExpression('/id="settings-zoho" data-page-tab-panel.*?data-category="zoho_books"/s', $html);
        // Every section id is its own (no clash with the tab ids).
        self::assertStringNotContainsString('<details class="collapsible-section settings-section" data-category="security" id="settings-security"', $html);
        // Every category on the page is in exactly one tab.
        $tabbed = [];
        foreach (SettingLabels::tabs(['security' => [], 'unknown_new' => [], 'zoho_books' => []]) as $tab) {
            foreach (array_keys($tab['sections']) as $c) {
                $tabbed[$c] = $tab['id'];
            }
        }
        ksort($tabbed);
        self::assertSame(['security' => 'settings-security', 'unknown_new' => SettingLabels::FALLBACK_TAB, 'zoho_books' => 'settings-zoho'], $tabbed);
        // Screen layout links to UI templates.
        self::assertMatchesRegularExpression('/id="settings-layout" data-page-tab-panel.*?<a href="\/ui-templates">UI templates \(Standard \/ Kanban look\) &rarr;<\/a>/s', $html);
    }

    public function testIntroLineHowItWorksAndFindBoxOutsideTheForm(): void
    {
        $html = $this->render();
        self::assertStringContainsString('Every value here is used when documents and e-mails are made. Every change needs a reason and is in the Audit Log.', $html);
        // Owner 5 Dec 2026 ("is this really a How it works?"): the fold explains only this page; links to other pages sit in "Related pages".
        self::assertMatchesRegularExpression('/<details class="small settings-how"[^>]*>\s*<summary>How it works<\/summary>.*?Unlock.*?Field protection.*?Find a setting.*?<\/details>/s', $html);
        preg_match('/<details class="small settings-how".*?<\/details>/s', $html, $__fold);
        self::assertDoesNotMatchRegularExpression('/Remittance difference reasons|Associate TDS|SOP access|D-\d{3}/', $__fold[0] ?? '');
        self::assertMatchesRegularExpression('/<p class="related-pages settings-related">Related pages: <a href="\/settings\/remittance-reasons">Remittance difference reasons &rarr;<\/a> <a href="\/settings\/associate-tds">Associate TDS &rarr;<\/a> <a href="\/settings\/document-cleanup">Document copies clean-up &rarr;<\/a> <a href="\/admin\/sop-access">SOP access &rarr;<\/a> <a href="\/admin\/field-protection">Field protection &rarr;<\/a><\/p>/', $html);
        // Mockup related-pages (5 Dec 2026): the Related pages chips sit ABOVE the How it works fold, not under it.
        self::assertLessThan(strpos($html, '<details class="small settings-how"'), strpos($html, 'class="related-pages settings-related"'));
        self::assertDoesNotMatchRegularExpression('/<details class="small settings-how"[^>]*\sopen/', $html);
        self::assertMatchesRegularExpression('/<input type="search"[^>]*data-settings-filter[^>]*placeholder="Find a setting — e.g. session, bank, LUT">/', $html);
        self::assertDoesNotMatchRegularExpression('/<input[^>]*data-settings-filter[^>]*\sname=/', $html, 'the find box is never submitted');
        // The find box comes before the settings form opens.
        self::assertLessThan(strpos($html, 'action="/settings/update"'), strpos($html, 'data-settings-filter'));
        // Rows and their text are marked for the filter.
        self::assertStringContainsString('data-filter-item>', $html);
        self::assertStringContainsString('<span class="setting-label" data-filter-text>', $html);
    }

    public function testTestFormsSitInTheirTabAndAreNotNestedInTheSettingsForm(): void
    {
        $html = $this->render();
        $formStart = strpos($html, 'action="/settings/update"');
        $formEnd = strpos($html, '</form>', $formStart);
        self::assertLessThan(strpos($html, 'action="/settings/test-smtp-email"'), $formEnd);
        self::assertMatchesRegularExpression('/<div data-page-tab-extra="settings-email">\s*<div class="section" id="smtp-test">/', $html);
        self::assertMatchesRegularExpression('/<div data-page-tab-extra="settings-zoho">.*?action="\/settings\/test-zoho-books"/s', $html);
        // Reason + Save in the bottom bar, inside the form.
        self::assertMatchesRegularExpression('/<div class="settings-save-bar">\s*<label>Reason for this change \*.*?id="settings-reason".*?<button type="submit">Save changes<\/button>\s*<\/div>\s*<\/form>/s', $html);
    }

    public function testPasswordRulesAreTickBoxesKeepingTheStoredJson(): void
    {
        $stored = (string) CompanySettingsRepository::get('password_complexity_json');
        $html = $this->render();
        self::assertStringContainsString('<input type="hidden" name="settings[password_complexity_json]" value="' . htmlspecialchars($stored) . '" data-json-flags-value>', $html);
        foreach (['require_upper', 'require_number', 'require_symbol'] as $rule) {
            self::assertMatchesRegularExpression('/<label class="password-rule"><input type="checkbox" value="1" data-flag="' . $rule . '"/', $html, $rule);
        }
        self::assertStringContainsString('At least one capital letter (A–Z)', $html);
        self::assertStringNotContainsString('<textarea' . "\n" . '                name="settings[password_complexity_json]"', $html);

        $fields = SettingLabels::passwordRuleFields('{"require_upper":true,"require_number":false,"require_symbol":true}');
        self::assertSame([true, false, true], array_column($fields, 'checked'));
        self::assertNull(SettingLabels::passwordRuleFields('{"min":8}'), 'not true/false — shown as text as before');
        self::assertNull(SettingLabels::passwordRuleFields('not json'));
    }

    /** A save made while the Security tab is open sends every tab; only the changed value moves. */
    public function testASaveFromTheSecurityTabKeepsEveryOtherValue(): void
    {
        $before = Database::connection()->query('SELECT setting_key, setting_value FROM company_settings')->fetchAll(\PDO::FETCH_KEY_PAIR);
        $html = $this->render();
        $form = substr($html, strpos($html, 'action="/settings/update"'));
        $form = substr($form, 0, strpos($form, '</form>'));
        $settings = [];
        preg_match_all('/<input\b[^>]*\bname="settings\[([^\]]+)\]"[^>]*\bvalue="([^"]*)"/s', $form, $m, PREG_SET_ORDER);
        foreach ($m as $hit) {
            $settings[$hit[1]] = html_entity_decode($hit[2], ENT_QUOTES);
        }
        preg_match_all('/<textarea\s+name="settings\[([^\]]+)\]"[^>]*>(.*?)<\/textarea>/s', $form, $m, PREG_SET_ORDER);
        foreach ($m as $hit) {
            $settings[$hit[1]] = html_entity_decode($hit[2], ENT_QUOTES);
        }
        self::assertArrayHasKey('legal_name', $settings, 'Company tab values are in the same form');
        self::assertArrayHasKey('zoho_books_organization_id', $settings, 'Zoho tab values are in the same form');
        $newTimeout = $this->originalTimeout === '200' ? '210' : '200';
        $settings['session_timeout_staff_minutes'] = $newTimeout;
        $_POST = ['settings' => $settings, 'reason' => 'phpunit: save from the Security tab keeps the other tabs'];
        ob_start();
        (new SettingsController())->update([]);
        ob_end_clean();

        $after = Database::connection()->query('SELECT setting_key, setting_value FROM company_settings')->fetchAll(\PDO::FETCH_KEY_PAIR);
        self::assertSame($newTimeout, $after['session_timeout_staff_minutes']);
        unset($before['session_timeout_staff_minutes'], $after['session_timeout_staff_minutes']);
        self::assertSame($before, $after, 'no other setting changed or was blanked');
    }
}
