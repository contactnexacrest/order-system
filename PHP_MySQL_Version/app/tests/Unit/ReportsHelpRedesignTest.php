<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Helpers\AuditWords;
use App\Helpers\ReferenceContent;
use App\Helpers\SopText;
use PHPUnit\Framework\TestCase;

/**
 * App redesign (owner "approve all and fix all bugs too", 5 Dec 2026, mockups a09 / a10) — Reports, Audit log,
 * Sales targets and Help & SOP. The SOP files keep their decision numbers; the page staff read leaves them out.
 * Node twin: tests/unit/reportsHelpRedesign.test.js (same samples, same expected text).
 */
final class ReportsHelpRedesignTest extends TestCase
{
    /** sample => what staff read */
    public const SOP_SAMPLES = [
        'Approvals are kept (owner decision D-266, 7 Nov 2026) for the MD.' => 'Approvals are kept for the MD.',
        'Two rules (D-280 / D-281) apply.' => 'Two rules apply.',
        'The page (D-245) shows it.' => 'The page shows it.',
        '## Price check — D-361' => '## Price check',
        '## D-266: Who sees which chapter' => '## Who sees which chapter',
        'Bank reference (SWIFT / UTR; rule D-212) is required.' => 'Bank reference (SWIFT / UTR) is required.',
        'Set the base (₹, set on **Configure** — D-361).' => 'Set the base (₹, set on **Configure**).',
        'A note (rule D-212, owner decision 13 Nov 2026).' => 'A note.',
        'Pricing (D-382 – D-385, D-389) works.' => 'Pricing works.',
        'Shown (since 12 Nov 2026, D-338) to all.' => 'Shown to all.',
        'Merchant trade (D-257 Phase 4).' => 'Merchant trade.',
        'also per supplier since D-381, Edit price' => 'also per supplier, Edit price',
        "**Since D-471** two tabs:" => 'Two tabs:',
        "On an order (every order created\n   since 12 Nov 2026, D-339) the PL" => 'On an order (every order created) the PL',
        "enter the code only once\n(D-507), so colleagues" => 'enter the code only once, so colleagues',
        'Nothing to change (see page 3).' => 'Nothing to change (see page 3).',
        'Form RFD-01 and ORD-14 stay.' => 'Form RFD-01 and ORD-14 stay.',
        "```\nkeep D-123 (D-9)\n```" => "```\nkeep D-123 (D-9)\n```",
        "- item (owner decision D-1, 2 Nov 2026)\n   indented line stays" => "- item\n   indented line stays",
        'Use `manage_orders` and `unknown_key` here.' => 'Use Manage orders and `unknown_key` here.',
    ];

    public function testTheSopTextLeavesOutDecisionReferencesCleanly(): void
    {
        foreach (self::SOP_SAMPLES as $in => $out) {
            self::assertSame($out, SopText::cleanMarkdown($in, ['manage_orders' => 'Manage orders']), $in);
        }
    }

    public function testEveryShippedChapterReadsWithoutDecisionNumbersAndTheFilesKeepThem(): void
    {
        $files = glob(__DIR__ . '/../../../docs/SOP/*.md') ?: [];
        self::assertNotEmpty($files);
        $before = 0;
        foreach ($files as $f) {
            $raw = (string) file_get_contents($f);
            $before += preg_match_all('/\bD-\d+/', $raw);
            $clean = SopText::cleanMarkdown($raw);
            self::assertDoesNotMatchRegularExpression('/\bD-\d+/', $clean, basename($f));
            $odd = '/\(\s*\)|\(\s*[,;]|,\s*,|\*\*\s*\*\*/';
            self::assertLessThanOrEqual(preg_match_all($odd, $raw), preg_match_all($odd, $clean), basename($f) . ': no new empty brackets or double commas');
        }
        self::assertGreaterThan(100, $before, 'the markdown files keep their decision numbers');
    }

    public function testChapterNamesAreNumberedOneWay(): void
    {
        self::assertSame('Stage 1 · Enquiry & Quotation', SopText::chapterLabel('01-stage1-enquiry-quotation', 'Stage 1 — Enquiry & Quotation'));
        self::assertSame('Departments, "Log in as" and who sees what', SopText::chapterLabel('21-departments', '21 — Departments, "Log in as" and who sees what'));
        self::assertSame('Sales targets (MD / ED)', SopText::chapterLabel('33-sales-targets', '33. Sales targets (MD / ED)'));
        self::assertSame('Expenses', SopText::chapterLabel('ca-04-expenses', 'CA / Accounting — Expenses'));
        self::assertSame('GST refunds under LUT', SopText::chapterLabel('ca-09-gst-refunds', 'CA-09 — GST refunds under LUT'));
        self::assertSame(['start', 'stages', 'modules', 'ca'], [SopText::group('00-introduction'), SopText::group('05-stage5-supplier-po'), SopText::group('27-pricing'), SopText::group('ca-01-overview')]);
    }

    public function testHeadingsGetIdsAndTheChapterGetsOnThisPage(): void
    {
        $r = SopText::withHeadingIds('<h1>Ch</h1><h2>What it is for</h2><p>x</p><h3>Detail &amp; more</h3><h2>What it is for</h2><h2>Finding your way around</h2>');
        self::assertStringContainsString('<h2 id="what-it-is-for">', $r['html']);
        self::assertStringContainsString('<h2 id="what-it-is-for-1">', $r['html']);
        self::assertStringContainsString('<h3 id="detail--more">', $r['html']);
        self::assertSame([['id' => 'what-it-is-for', 'text' => 'What it is for'], ['id' => 'what-it-is-for-1', 'text' => 'What it is for'], ['id' => 'finding-your-way-around', 'text' => 'Finding your way around']], $r['toc']);
    }

    public function testTheSopIndexLeavesOutTheOldMenuPathsNote(): void
    {
        $md = "# Title\n\nIntro\n\n## Modules\n\n> **Menu paths (11 Nov 2026).** The app's left menu has 13 entries\n> more\n\n- [Amendments](./10-amendments.md)\n";
        $out = SopText::indexMarkdown($md);
        self::assertStringNotContainsString('# Title', $out);
        self::assertStringNotContainsString('Menu paths', $out);
        self::assertStringContainsString('- [Amendments]', $out);
        self::assertSame('<table class="list"><tr></tr></table>', SopText::listTables('<table><tr></tr></table>'));
    }

    public function testAuditFieldsAndRecordsInWords(): void
    {
        self::assertSame('Acting as', AuditWords::field('acting_as'));
        self::assertSame('Manage pricing or View price build-up', AuditWords::field('manage_pricing|view_price_buildup', ['manage_pricing' => 'Manage pricing', 'view_price_buildup' => 'View price build-up']));
        self::assertSame('Report: sales targets', AuditWords::field('report:sales_targets'));
        self::assertSame('Pricing FX rate at QT', AuditWords::field('pricing_fx_rate_at_qt'));
        self::assertSame('', AuditWords::field(null));
        self::assertSame('Export Executive (user)', AuditWords::on('users', 7, ['users:7' => 'Export Executive']));
        self::assertSame('Department membership #1', AuditWords::on('user_department_memberships', 1, []));
        self::assertSame('NC/SC/ORD/26/0001 (order)', AuditWords::on('orders', 3, ['orders:3' => 'NC/SC/ORD/26/0001']));
    }

    public function testAReferenceDocumentDoesNotRepeatItsTitle(): void
    {
        $html = ReferenceContent::toHtml("# Cross-Verification Checklist 1 of 4\nUse this checklist.");
        self::assertSame('<p>Use this checklist.</p>', ReferenceContent::withoutRepeatedTitle($html, 'Cross-verification  checklist 1 of 4'));
        self::assertSame($html, ReferenceContent::withoutRepeatedTitle($html, 'Another title'), 'a different first heading stays');
    }

    /** The view files of this assignment: no decision numbers, back links, gold / green / filled-red buttons. */
    public function testTheReportAndHelpViewsFollowTheStandard(): void
    {
        $views = __DIR__ . '/../../views/';
        $files = array_merge(glob($views . 'reports/*.php') ?: [], glob($views . 'sales_targets/*.php') ?: [], glob($views . 'audit_log/*.php') ?: [],
            glob($views . 'sop/*.php') ?: [], glob($views . 'reference_docs/*.php') ?: [], [$views . 'gallery/index.php', $views . 'coordination/cockpit.php']);
        foreach ($files as $f) {
            $text = (string) preg_replace('#<\?php\s*/\*.*?\*/|//[^\n]*|/\*.*?\*/#s', '', (string) file_get_contents($f));
            self::assertDoesNotMatchRegularExpression('/\(D-\d+\)/', $text, basename($f));
            self::assertStringNotContainsString('Back to Reports', $text, basename($f));
            self::assertDoesNotMatchRegularExpression('/btn-accent|btn-success|"btn-sm btn-danger"/', $text, basename($f));
        }
        $gallery = (string) file_get_contents($views . 'gallery/index.php');
        self::assertStringNotContainsString('docs/gallery', $gallery);
    }
}
