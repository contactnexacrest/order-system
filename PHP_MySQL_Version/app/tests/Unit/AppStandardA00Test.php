<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Sheet a00 — one standard style for every page (owner "approve all and fix all bugs too", 5 Dec 2026), the CSS part:
 * a link written as a button looks like the button, every badge colour used in a view exists, legends keep the
 * case they are written in, link tabs look like the D-472 tabs, Related pages chips, How it works, empty state,
 * filter bar, pager and a long id in a heading wrapping on a phone. Node twin: tests/unit/appStandardA00.test.js.
 */
final class AppStandardA00Test extends TestCase
{
    private static function css(): string
    {
        return (string) file_get_contents(__DIR__ . '/../../../public_html/assets/css/app.css');
    }

    /** The a00 block (from its heading to the end of the file). */
    private static function block(string $css): string
    {
        $at = strpos($css, '/* ===== App-wide standard, sheet a00');
        self::assertNotFalse($at, 'the a00 block is in app.css');
        return substr($css, (int) $at);
    }

    public function testALinkWrittenAsAButtonLooksLikeTheButton(): void
    {
        $css = self::css();
        // BUG (users status filter, My tasks filter, Dashboard "Open my approvals", Associates "Add an associate" / "Open"):
        // a.btn-sm without a variant rendered as an underlined link.
        self::assertStringContainsString('a.btn,a.btn-sm{display:inline-block;text-decoration:none;', $css);
        self::assertStringContainsString('a.btn-sm:not(.btn-secondary):not(.btn-danger-outline):not(.btn-danger):not(.btn-success):not(.btn-warning):not(.btn-accent):not(.btn-primary):not(.btn-link){background:var(--navy);color:#fff;border:1px solid var(--navy);}', $css);
        self::assertStringContainsString('a.btn-secondary,a.btn.btn-secondary,a.btn-sm.btn-secondary{background:var(--surface);color:var(--navy);border:1px solid var(--navy);text-decoration:none;}', $css);
        self::assertStringContainsString('a.btn-danger-outline,a.btn.btn-danger-outline,a.btn-sm.btn-danger-outline{background:var(--surface);color:var(--danger);border:1px solid var(--danger);text-decoration:none;}', $css);
        self::assertStringContainsString('a.btn-sm.btn-secondary.is-active,a.btn-sm.btn-secondary.active,a.btn-sm.btn-secondary[aria-current="true"],a.btn-sm.btn-secondary[aria-current="page"]{background:var(--navy);color:#fff;', $css, 'the selected filter looks selected');
    }

    public function testEveryBadgeColourUsedInAViewIsDefined(): void
    {
        $css = self::css();
        $root = dirname(__DIR__, 2);
        $used = [];
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root . '/views', \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $file) {
            if (str_ends_with((string) $file, '.php')) {
                preg_match_all('/(?<=[\s"\'])badge-[a-z0-9]+(?:-[a-z0-9]+)*\b/', (string) file_get_contents((string) $file), $m);
                foreach ($m[0] as $class) {
                    $used[$class] = true;
                }
            }
        }
        self::assertArrayHasKey('badge-pending', $used);
        foreach (array_keys($used) as $class) {
            self::assertMatchesRegularExpression('/\.' . preg_quote($class, '/') . '(?![a-z0-9-])/', $css, "{$class} has a colour in app.css");
        }
        foreach (['badge-success', 'badge-warning', 'badge-danger', 'badge-muted', 'badge-info'] as $family) {
            self::assertMatchesRegularExpression('/\.' . $family . '[,{]/', $css);
        }
        self::assertStringContainsString('.badge-warning,.badge-pending{background:#fff1db;color:#8a5a00;}', $css);
    }

    public function testLegendsKeepTheCaseTheyAreWrittenIn(): void
    {
        $css = self::css();
        self::assertStringContainsString('legend{padding:0 0.5rem;font-weight:700;color:var(--navy);}', $css);
        self::assertDoesNotMatchRegularExpression('/(^|\})legend\{[^}]*capitalize/m', $css);
    }

    public function testLinkTabsRelatedPagesHowItWorksAndListHelpers(): void
    {
        $block = self::block(self::css());
        self::assertStringContainsString('.tabs-nav a.tab-btn{display:inline-flex;align-items:center;gap:.35rem;text-decoration:none;}', $block);
        self::assertStringContainsString('.tabs-nav a.tab-btn[aria-selected="true"]{background:var(--navy);color:#fff;}', $block);
        self::assertStringContainsString('.related-pages a{display:inline-flex;', $block);
        self::assertMatchesRegularExpression('/\.related-pages a\{[^}]*border-radius:999px;[^}]*color:var\(--navy\);[^}]*text-decoration:none;/', $block);
        self::assertStringContainsString('details.how-it-works,details.settings-how{', $block, 'How it works: one rule, Settings › Company uses it too');
        self::assertStringContainsString('p.empty-state,td.empty-state', $block);
        self::assertStringContainsString('.filter-bar input[type="search"],.filter-bar input[type="text"],.filter-row input[type="search"],.filter-row input[type="text"]{width:16rem;', $block);
        self::assertStringContainsString('.pager{display:flex;', $block);
        // BUG: the order number h1 was cut off at 390px.
        self::assertStringContainsString('h1{overflow-wrap:anywhere;}', $block);
    }

    public function testTheBlockIsTheSameInBothStacks(): void
    {
        $node = dirname(__DIR__, 4) . '/NODE_MySQL_Version/app/public/css/app.css';
        if (!is_file($node)) {
            self::markTestSkipped('the Node stack is not next to this one');
        }
        self::assertSame(self::block(self::css()), self::block((string) file_get_contents($node)));
    }
}
