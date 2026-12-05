<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Controllers\AdminOverrideController;
use App\Controllers\DropdownOptionController;
use App\Helpers\DropdownListLabels;
use App\Repositories\DropdownOptionRepository;
use App\Services\PermissionService;
use App\Tests\Support\DbTestCase;

/**
 * Settings audit s3 + s4 (owner "approve all", 5 Dec 2026) — layout only.
 * s3: Admin overrides in D-472 page tabs (Reference numbers · Terms, legal terms & definitions ·
 *     Payment presets), no "Spec Section 13", no stray ▼, plain document names with the code in grey.
 * s4: Dropdown lists — a list picker with plain names and counts, ?list=<key> picks the list,
 *     "Save changes" / "+ Add option", and a save or add comes back on the same list.
 * Node twin: tests/integration/settingsAuditOverridesAndLists.test.js.
 */
final class SettingsAuditOverridesAndListsTest extends DbTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $_GET = [];
        $_POST = [];
    }

    private function render(callable $action): string
    {
        ob_start();
        try {
            $action();
        } finally {
            $html = (string) ob_get_clean();
        }
        return $html;
    }

    private function actAs(string $role): void
    {
        $_SESSION = ['_auth_user_id' => $this->createTestUser($role)];
        PermissionService::resetCache();
    }

    public function testAdminOverridesIsInPageTabs(): void
    {
        $this->actAs('Admin');
        $html = $this->render(fn () => (new AdminOverrideController())->index([]));

        self::assertStringContainsString('data-page-tabs', $html);
        foreach (['tab-reference-numbers' => 'Reference numbers', 'tab-terms' => 'Terms, legal terms &amp; definitions', 'tab-payment-presets' => 'Payment presets'] as $id => $label) {
            self::assertStringContainsString('data-tab-target="' . $id . '"', $html);
            self::assertStringContainsString('>' . $label . '</button>', $html);
            self::assertStringContainsString('<div id="' . $id . '" data-page-tab-panel>', $html);
        }
        self::assertStringNotContainsString('Spec Section', $html);
        self::assertStringNotContainsString('<summary><h2>', $html, 'no stray ▼ marker from a <details> summary');
        self::assertStringContainsString('<h1>Admin overrides</h1>', $html);
        // The three clause groups are one form (one reason) — they stay in one tab, with jump links.
        self::assertStringContainsString('<a href="#tc-legal-terms">Legal terms</a>', $html);
        self::assertSame(1, substr_count($html, 'action="/admin/overrides/tc-clauses"'));
        // Reference numbers: the plain document name first, the code small and grey under it.
        self::assertMatchesRegularExpression('/<td>Commercial Invoice<br><small class="muted">CI<\/small><\/td>/', $html);
        self::assertStringContainsString('<th>Document</th><th>Reference format</th><th>Reviewers needed</th>', $html);
        // Every form and field name is unchanged.
        foreach (['/admin/overrides/document-types', '/admin/overrides/tc-clauses', '/admin/overrides/payment-presets'] as $action) {
            self::assertStringContainsString('action="' . $action . '"', $html);
        }
        foreach (['name="ref_format[', 'name="min_reviewers[', 'name="clause_title[', 'name="clause_text[', 'name="advance_pct[', 'name="balance_trigger_option['] as $field) {
            self::assertStringContainsString($field, $html);
        }
        // The presets tab links to Lists › Payment presets for someone who can open it.
        self::assertStringContainsString('<a href="/payment-presets">Lists › Payment presets</a>', $html);
    }

    public function testDropdownListsShowPlainNamesAndAPicker(): void
    {
        $this->actAs('Admin');
        $html = $this->render(fn () => (new DropdownOptionController())->index([]));

        self::assertStringContainsString('<h1>Dropdown lists</h1>', $html);
        self::assertStringContainsString('data-testid="list-picker"', $html);
        self::assertMatchesRegularExpression('/<a href="\/admin\/dropdown-options\?list=coo_type"[^>]*>Certificate of origin type <span class="muted small">\(\d+\)<\/span><\/a>/', $html);
        self::assertStringContainsString('>Container type <span class="muted small">', $html);
        self::assertStringNotContainsString('<h2>agreement_type</h2>', $html);
        self::assertStringNotContainsString('Save agreement_type Changes', $html);
        self::assertStringContainsString('>Save changes</button>', $html);
        self::assertStringContainsString('>+ Add option</button>', $html);
        self::assertStringContainsString('never deleted outright; deactivate one you no longer want instead', $html);
        // Without ?list= the first list (A to Z by plain name) is shown, with its technical key in grey.
        self::assertStringContainsString('<h2>Agreement type <small class="muted" title="Technical name">agreement_type</small></h2>', $html);
        self::assertStringContainsString('placeholder="Add an option, e.g. Distribution Agreement"', $html);
        self::assertStringContainsString('action="/admin/dropdown-options/agreement_type/update"', $html);
        self::assertStringNotContainsString('action="/admin/dropdown-options/container_type/update"', $html, 'one list at a time');
    }

    public function testListQueryPicksTheList(): void
    {
        $this->actAs('Admin');
        $_GET['list'] = 'container_type';
        $html = $this->render(fn () => (new DropdownOptionController())->index([]));

        self::assertStringContainsString('action="/admin/dropdown-options/container_type/update"', $html);
        self::assertStringContainsString('action="/admin/dropdown-options/container_type/create"', $html);
        self::assertStringNotContainsString('action="/admin/dropdown-options/agreement_type/update"', $html);
        self::assertMatchesRegularExpression('/<a href="\/admin\/dropdown-options\?list=container_type" class="active" aria-current="page">Container type/', $html);

        $_GET['list'] = 'no_such_list';
        $html = $this->render(fn () => (new DropdownOptionController())->index([]));
        self::assertStringContainsString('action="/admin/dropdown-options/agreement_type/update"', $html, 'an unknown list shows the first list');
    }

    public function testSaveAndAddReturnToTheSameList(): void
    {
        $url = new \ReflectionMethod(DropdownOptionController::class, 'listUrl');
        $url->setAccessible(true);
        self::assertSame('/admin/dropdown-options?list=container_type', $url->invoke(null, 'container_type'));

        // Every redirect of create() and update() goes back to the list, except "Option list not found".
        $src = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Controllers/DropdownOptionController.php');
        self::assertSame(1, substr_count($src, "header('Location: /admin/dropdown-options');"));
        self::assertGreaterThanOrEqual(8, substr_count($src, "header('Location: ' . self::listUrl(\$listKey)"));

        // And the save still works, with the plain list name in the message.
        $this->actAs('Admin');
        $listKey = 'php_test_list_' . bin2hex(random_bytes(4));
        $id = DropdownOptionRepository::create($listKey, 'Row One', 1);
        $_POST = ['option_value' => [$id => 'Row One Renamed'], 'sort_order' => [$id => '1'], 'is_active' => [$id => '1']];
        $this->render(fn () => (new DropdownOptionController())->update(['listKey' => $listKey]));
        $flash = \App\Helpers\Flash::pull();
        self::assertSame(DropdownListLabels::name($listKey) . ' updated.', $flash[0]['message']);
    }

    public function testPlainNamesFallBackToTheKeyInWords(): void
    {
        self::assertSame('Packing type', DropdownListLabels::name('package_type'));
        self::assertSame('Something new', DropdownListLabels::name('something_new'));
        self::assertSame('Add an option, e.g. New option name', DropdownListLabels::addPlaceholder('something_new'));
        // Every list in seed.sql has a plain name.
        $seed = (string) file_get_contents(dirname(__DIR__, 3) . '/docs/seed.sql');
        preg_match_all("/\\('([a-z_]+)',\\s*'[^']*',\\s*\\d+,\\s*[01],\\s*[01]\\)/", $seed, $m);
        preg_match_all("/'([a-z_]+)' AS list_key/", $seed, $m2);
        foreach (array_unique(array_merge($m[1], $m2[1])) as $key) {
            self::assertArrayHasKey($key, DropdownListLabels::LISTS, "list {$key} needs a plain name");
        }
    }
}
