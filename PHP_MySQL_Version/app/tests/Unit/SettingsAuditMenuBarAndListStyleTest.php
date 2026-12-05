<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Settings audit (owner "approve all", 5 Dec 2026), mockups s1 and s7.
 * s1: every section's menu bar takes the D-472 tab look (tinted band, open item a filled navy pill, red counts kept),
 *     one row that scrolls sideways on a phone; UI templates left Settings › Documents ▾ (reached from the Company page).
 * s7: one button and one table style on the Settings list pages — "+ Add …" the navy button (no gold box), Edit and
 *     Deactivate the same small size (Deactivate a red outline), no green buttons, technical names small and grey.
 * Node twin: tests/unit/settingsAuditMenuBarAndListStyle.test.js.
 */
final class SettingsAuditMenuBarAndListStyleTest extends TestCase
{
    private const VIEWS = __DIR__ . '/../../views/';

    /** @param array<string,mixed> $vars */
    private static function render(string $view, array $vars): string
    {
        return (static function (string $__file, array $__vars): string {
            extract($__vars);
            ob_start();
            require $__file;
            return (string) ob_get_clean();
        })(self::VIEWS . $view, $vars);
    }

    private static function css(): string
    {
        return (string) file_get_contents(__DIR__ . '/../../../public_html/assets/css/app.css');
    }

    public function testTheSectionMenuBarMarksTheOpenItemAndKeepsItsCounts(): void
    {
        $__bar = ['key' => 'settings', 'label' => 'Settings', 'crossLinks' => [], 'items' => [
            ['label' => 'Setup checklist', 'href' => '/admin/setup-checklist', 'active' => false, 'count' => 6],
            ['label' => 'Company', 'href' => '/settings', 'active' => true, 'count' => 2],
            ['label' => 'Documents', 'active' => true, 'count' => 0, 'children' => [
                ['label' => 'Email templates', 'href' => '/email-templates', 'active' => true, 'count' => 0],
                ['label' => 'Watermarks', 'href' => '/watermarks', 'active' => false, 'count' => 0],
            ]],
        ]];
        $html = self::render('partials/section_nav.php', ['__bar' => $__bar]);

        self::assertStringContainsString('<span class="section-nav-title">Settings</span>', $html);
        self::assertStringContainsString('<a href="/settings" class="active" aria-current="page">Company <span class="nav-badge">2</span></a>', $html, 'the open item keeps its count');
        self::assertStringContainsString('Setup checklist <span class="nav-badge">6</span>', $html);
        self::assertStringContainsString('<li class="section-nav-drop active">', $html, 'a drop-down holding the open page is marked');
        self::assertStringContainsString('<a href="/email-templates" class="active" aria-current="page">Email templates</a>', $html, 'its open child stays marked');

        $css = self::css();
        self::assertStringContainsString('.section-nav-items{order:2;flex:1 1 100%;display:flex;flex-wrap:wrap;align-items:center;gap:.3rem;list-style:none;margin:0;padding:.35rem;background:#e9eef8;border:1px solid #d3dcef;border-radius:12px;}', $css, 'the D-472 tinted band');
        self::assertStringContainsString('.section-nav-items > li > a.active,.section-nav-drop.active > details > summary{background:var(--navy);color:#fff;', $css, 'the open item is a filled navy pill');
        self::assertStringContainsString('.section-nav .nav-badge{background:var(--danger);color:#fff;}', $css, 'red counts');
        self::assertStringContainsString('a.active .nav-badge,.section-nav-drop.active > details > summary .nav-badge{background:#fff;color:var(--danger);}', $css, 'the count stays readable on the navy pill');
        self::assertMatchesRegularExpression('/@media \(max-width:640px\)\{\s*\.section-nav-items\{flex-wrap:nowrap;overflow-x:auto;/', $css, 'one row that scrolls sideways on a phone');
        self::assertStringNotContainsString('border-bottom-color:var(--gold);}', $css, 'the old gold underline is gone');
    }

    public function testUiTemplatesLeftTheDocumentsDropDown(): void
    {
        $nav = json_decode((string) file_get_contents(__DIR__ . '/../../src/Config/navigation.json'), true);
        $settings = array_values(array_filter($nav['sections'], static fn (array $s): bool => $s['key'] === 'settings'))[0];
        $documents = array_values(array_filter($settings['items'], static fn (array $i): bool => $i['label'] === 'Documents'))[0];
        self::assertSame(['Email templates', 'Watermarks', 'Signatories', 'Assets'], array_column($documents['children'], 'label'));
        self::assertContains('/ui-templates', $settings['prefixes'], 'the UI templates page still shows the Settings bar');
        $lists = array_values(array_filter($settings['items'], static fn (array $i): bool => $i['label'] === 'Lists'))[0];
        self::assertContains('Associate TDS rules', array_column($lists['children'], 'label'), 'Associate TDS rules stays under Lists');
    }

    public function testPortsListUsesTheStandardButtons(): void
    {
        $html = self::render('ports/index.php', ['roles' => ['loading' => 'Loading only'], 'ports' => [
            ['id' => 1, 'name' => 'Chennai, India', 'city' => 'Chennai', 'country' => 'India', 'port_role' => 'loading', 'is_default' => 1, 'is_active' => 1],
            ['id' => 2, 'name' => 'Old port', 'city' => '', 'country' => '', 'port_role' => 'loading', 'is_default' => 0, 'is_active' => 0],
        ]]);
        self::assertStringContainsString('<div class="list-add"><a href="/ports/create" class="btn">+ Add port</a></div>', $html);
        self::assertStringNotContainsString('btn-accent', $html, 'no gold box');
        self::assertStringNotContainsString('btn-success', $html, 'no green buttons');
        self::assertStringContainsString('<div class="row-actions">', $html);
        self::assertStringContainsString('class="btn-sm btn-danger-outline">Deactivate</button>', $html);
        self::assertStringContainsString('class="btn-sm btn-secondary">Reactivate</button>', $html);
        self::assertStringContainsString('action="/ports/1/toggle"', $html, 'the same POST target');
    }

    public function testEmailTemplatesShowThePlainNameFirstAndTheKeySmallBelow(): void
    {
        $html = self::render('email_templates/index.php', ['templates' => [
            ['id' => 1, 'template_key' => 'send_qt', 'subject' => 'Quotation {document_reference}', 'is_active' => 1],
            ['id' => 2, 'template_key' => 'my_new_notice', 'subject' => 'Hello', 'is_active' => 0],
        ]]);
        self::assertStringContainsString('<td>Quotation<code class="cell-sub" data-template-key>send_qt</code></td>', $html);
        self::assertStringContainsString('<td>My new notice<code class="cell-sub" data-template-key>my_new_notice</code></td>', $html, 'a template without a name shows its key in words');
        self::assertStringContainsString('<a href="/email-templates/create" class="btn">+ Add template</a>', $html);
        self::assertStringNotContainsString('btn-accent', $html);
        self::assertStringContainsString('class="btn-sm btn-danger-outline">Deactivate</button>', $html);
        self::assertStringContainsString('<tr><th>Template</th><th>Subject</th><th>Status</th><th>Actions</th></tr>', $html);
    }

    public function testScheduledJobsUseTheStandardTableAndExplainNeverRunOnce(): void
    {
        $job = static fn (string $key, string $state, string $message): array => ['key' => $key, 'label' => ucfirst($key), 'php' => $key . '.php', 'node' => $key . '.js',
            'when' => '06:00 daily', 'guide_row' => 4, 'state' => $state, 'message' => $message, 'last_ok_at' => null];
        $never = 'Never run — add it in cPanel › Cron Jobs (deployment guide, section 10, row 4).';
        $html = self::render('backups/scheduled_jobs.php', ['problems' => [], 'jobs' => [
            $job('alerts', 'never', $never), $job('digest', 'never', $never), $job('zoho', 'failed', 'Last run failed: no network'),
        ]]);
        self::assertStringContainsString('<table class="list" id="scheduled-jobs">', $html);
        self::assertStringNotContainsString('class="table"', $html);
        self::assertSame(1, substr_count($html, 'data-never-run-note'), 'the "Never run" explanation is said once, above the table');
        self::assertStringNotContainsString($never, $html, 'not repeated in every row');
        self::assertStringContainsString('Last run failed: no network', $html, 'other messages still show in their row');
        self::assertStringContainsString('Alerts<span class="cell-sub">app/cron/alerts.php · guide row 4</span>', $html, 'script path small and grey under the job');

        $none = self::render('backups/scheduled_jobs.php', ['problems' => [], 'jobs' => [$job('zoho', 'ok', 'Ran on time.')]]);
        self::assertStringNotContainsString('data-never-run-note', $none);
    }
}
