<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Config\Database;
use App\Controllers\AuditLogController;
use App\Controllers\ReportController;
use App\Controllers\SopController;
use App\Helpers\MoneyFormat;
use App\Helpers\View;
use App\Repositories\AuditLogRepository;
use App\Repositories\ReportRepository;
use App\Services\AuthService;
use App\Services\PermissionService;
use App\Services\SalesTargetService;
use App\Tests\Support\DbTestCase;

/**
 * App redesign (owner "approve all and fix all bugs too", 5 Dec 2026, mockups a09 / a10) on real pages:
 * Order profitability (≤ 7 columns, the same figures), the Audit log (fields and records in words), Sales targets
 * (bug: the "Edit a person's target" heading over an empty section), the SOP (folds, Find, On this page, no decision
 * numbers) and Supplier performance (From / To). Node twin: tests/integration/reportsHelpRedesign.test.js.
 */
final class ReportsHelpRedesignIntegrationTest extends DbTestCase
{
    private function signIn(int $userId): void
    {
        $_SESSION = ['_auth_user_id' => $userId, '_session_version' => AuthService::sessionVersion() ?? 0];
        $_SESSION['_session_version'] = (int) Database::connection()->query("SELECT session_version FROM users WHERE id = {$userId}")->fetchColumn();
        PermissionService::resetCache();
    }

    protected function tearDown(): void
    {
        $_SESSION = [];
        $_GET = [];
        http_response_code(200);
        parent::tearDown();
    }

    private function render(callable $action): string
    {
        ob_start();
        try {
            $action();
        } finally {
            $out = (string) ob_get_clean();
        }
        return $out;
    }

    public function testOrderProfitabilityShowsAtMostSevenColumnsAndTheSameFigures(): void
    {
        $md = $this->createTestUser('Managing Director');
        $this->createTestOrder($this->createTestClient());
        $this->signIn($md);
        $page = $this->render(fn () => (new ReportController())->profitability([]));

        self::assertStringContainsString('<h1>Order profitability</h1>', $page);
        self::assertStringNotContainsString('D-413', $page);
        self::assertStringNotContainsString('Back to Reports', $page);
        $at = strpos($page, 'data-profitability-table');
        self::assertNotFalse($at);
        $header = substr($page, (int) $at, (int) strpos($page, '</tr>', (int) $at) - (int) $at);
        self::assertLessThanOrEqual(7, substr_count($header, '<th'), 'at most 7 columns at 1366');
        self::assertSame(1, substr_count($page, 'data-est-legend'), '"est." is explained once');
        self::assertStringNotContainsString('(Estimated)', $page);

        // The totals are the figures the report always showed.
        $data = ReportRepository::orderProfitabilityReport(null, null, 'all');
        foreach (['revenue_inr', 'cost_before_incentives_inr', 'profit_before_commission_inr', 'commission_inr', 'incentive_inr', 'profit_after_incentive_inr'] as $k) {
            self::assertStringContainsString('<span class="v">' . MoneyFormat::indian($data['totals'][$k], 2) . '</span>', $page, $k);
        }
        // Each row: Total cost = cost before + commission + incentive; Profit = profit after (the old columns).
        preg_match_all('#data-total-cost>([^<]+)<#', $page, $m);
        self::assertCount(count($data['rows']), $m[1]);
        foreach ($data['rows'] as $i => $r) {
            self::assertSame(MoneyFormat::indian(round((float) $r['cost_before_incentives_inr'] + (float) $r['commission_inr'] + (float) $r['incentive_inr'], 2), 2), trim($m[1][$i]));
            self::assertStringContainsString('<td class="num nowrap">' . MoneyFormat::indian($r['profit_after_incentive_inr'], 2) . '</td>', $page);
        }
    }

    public function testTheAuditLogShowsFieldsAndRecordsInWords(): void
    {
        $admin = $this->createTestUser('Admin');
        $tag = strtoupper(bin2hex(random_bytes(3)));
        Database::connection()->prepare('UPDATE users SET name = :n WHERE id = :id')->execute(['n' => "Audit Words {$tag}", 'id' => $admin]);
        AuditLogRepository::log($admin, "T{$tag}_CHOSE", 'users', $admin, 'acting_as', null, 'Managing Director · Company Management');
        $this->signIn($admin);
        $_GET = ['q' => "T{$tag}"];
        $page = $this->render(fn () => (new AuditLogController())->index([]));

        self::assertStringContainsString('<h1>Audit log</h1>', $page);
        self::assertStringContainsString('data-audit-field title="acting_as">Acting as</span>', $page);
        self::assertStringContainsString("<td>Audit Words {$tag} (user)</td>", $page, 'the record by its name, not "User #id"');
        self::assertStringNotContainsString('<th>Field</th>', $page);
        self::assertLessThanOrEqual(7, substr_count(substr($page, (int) strpos($page, 'data-audit-table'), 400), '<th'));
        self::assertStringContainsString('placeholder="e.g. a name, approved, order no."', $page);
    }

    /** BUG (5 Dec 2026): "Edit a person's target" showed as a heading over nothing when the team had no rows. */
    public function testNoEditAPersonsTargetHeadingWithoutTeamRows(): void
    {
        $this->signIn($this->createTestUser('Managing Director'));
        $settings = SalesTargetService::settings();
        $periods = SalesTargetService::recentPeriods((string) $settings['period'], date('Y-m-d'), 4);
        $team = SalesTargetService::teamData($periods[0], date('Y-m-d'));
        $team['rows'] = [];
        $page = $this->render(fn () => View::render('sales_targets/index', ['periods' => $periods, 'team' => $team, 'canMoney' => false, 'avgMargin' => null], null));
        self::assertStringNotContainsString("Edit a person's target", $page);
        self::assertStringContainsString('<nav class="tabs-nav" id="target-periods"', $page, 'the period switch is link tabs');
        self::assertStringContainsString('aria-selected="true"', $page);
        self::assertStringNotContainsString('btn-accent', $page);
        self::assertStringNotContainsString('id="calc-use" disabled', $page);
        self::assertStringNotContainsString('<a href="/sales-targets/settings">Sales targets settings</a></p>', $page, 'the menu bar has the settings');
    }

    public function testTheSopIndexAndAChapterReadWithoutDecisionNumbers(): void
    {
        $this->signIn($this->createTestUser('Admin'));
        $index = $this->render(fn () => (new SopController())->index([]));
        self::assertStringContainsString('data-settings-filter', $index, 'a Find box over the chapter titles');
        self::assertStringContainsString('Order stages 1–9', $index);
        self::assertStringContainsString('Stage 1 · Enquiry &amp; Quotation', $index);
        self::assertStringNotContainsString('Menu paths', $index);
        self::assertStringContainsString('<table class="list">', $index);
        self::assertDoesNotMatchRegularExpression('/\bD-\d+/', strip_tags($index));

        $chapter = $this->render(fn () => (new SopController())->show(['chapter' => '01-stage1-enquiry-quotation']));
        self::assertStringContainsString('data-sop-toc', $chapter);
        self::assertMatchesRegularExpression('#<li><a href="\#[a-z0-9-]+">#', $chapter);
        self::assertStringNotContainsString('SOP Home', $chapter);
        $content = substr($chapter, (int) strpos($chapter, 'class="sop-content"'));
        self::assertDoesNotMatchRegularExpression('/\bD-\d+/', strip_tags($content));
    }

    public function testSupplierPerformanceTakesFromAndTo(): void
    {
        $this->signIn($this->createTestUser('Managing Director'));
        self::assertSame([], ReportRepository::supplierPerformanceReport('2099-01-01', '2099-12-31'));
        $_GET = ['date_from' => '2099-01-01', 'date_to' => '2099-12-31'];
        $page = $this->render(fn () => (new ReportController())->suppliers([]));
        self::assertStringContainsString('value="2099-01-01"', $page);
        self::assertStringContainsString('No supplier POs in this period', $page);
        self::assertStringNotContainsString('schema', $page);
    }
}
