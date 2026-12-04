<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Config\Database;
use App\Controllers\AuditLogController;
use App\Controllers\DashboardController;
use App\Helpers\AuditWords;
use App\Repositories\AuditLogRepository;
use App\Services\ActiveDepartmentService;
use App\Services\OrderAccessService;
use App\Services\PermissionService;
use App\Tests\Support\DbTestCase;

/**
 * D-466 (owner 4 Dec 2026): Recent Activity shows only the person's own actions (Admin, MD, ED — the
 * audit-log permission — keep everyone's), 10 at first with "Show more" (+10, up to 100); the Audit Log
 * shows 25 per page with "Page X of Y", one search box (name, action, order reference, client name — never
 * the old / new values) and a person picker by name. Node twin: recentActivityD466.test.js.
 */
final class RecentActivityD466Test extends DbTestCase
{
    protected function tearDown(): void
    {
        $_SESSION = [];
        $_GET = [];
        parent::tearDown();
    }

    private function signIn(int $userId): void
    {
        $_SESSION = ['_auth_user_id' => $userId];
        PermissionService::resetCache();
        ActiveDepartmentService::resetCache();
        OrderAccessService::resetCache();
    }

    private function render(object $controller, array $get = []): string
    {
        $_GET = $get;
        ob_start();
        $controller->index([]);
        return (string) ob_get_clean();
    }

    private function named(int $userId, string $name): void
    {
        Database::connection()->prepare('UPDATE users SET name = :n WHERE id = :id')->execute(['n' => $name, 'id' => $userId]);
    }

    public function testHowManyEntriesTheDashboardShows(): void
    {
        self::assertSame([10, 10, 30, 100, 10], array_map([DashboardController::class, 'activityShown'], [null, 5, 25, 1000, 'abc']));
    }

    public function testOwnActionsOnlyTenAtFirstThenShowMore(): void
    {
        $tag = strtoupper(bin2hex(random_bytes(3)));
        $exec = $this->createTestUser('Export Executive');
        $other = $this->createTestUser('Export Executive');
        for ($i = 1; $i <= 12; $i++) {
            AuditLogRepository::log($exec, sprintf('T%s_MINE_%02d', $tag, $i), 'users', $exec);
        }
        AuditLogRepository::log($other, "T{$tag}_SOMEONE_ELSE", 'users', $other);

        $this->signIn($exec);
        $html = $this->render(new DashboardController());
        self::assertStringContainsString('Your own latest actions, newest first.', $html);
        self::assertStringNotContainsString(AuditWords::action("T{$tag}_SOMEONE_ELSE"), $html);
        self::assertStringContainsString(AuditWords::action("T{$tag}_MINE_12"), $html, 'the newest');
        self::assertStringContainsString(AuditWords::action("T{$tag}_MINE_03"), $html, 'the 10th newest');
        self::assertStringNotContainsString(AuditWords::action("T{$tag}_MINE_02"), $html, 'only 10 at first');
        self::assertStringContainsString('href="/?activity=20#recent-activity" data-activity-more>Show more</a>', $html);

        $html = $this->render(new DashboardController(), ['activity' => '20']);
        self::assertStringContainsString(AuditWords::action("T{$tag}_MINE_01"), $html, 'Show more adds 10');
        self::assertStringNotContainsString('data-activity-more', $html, 'nothing more to show');

        $admin = $this->createTestUser('Admin');
        $this->signIn($admin);
        $html = $this->render(new DashboardController(), ['activity' => '100']); // 100: other tests may log meanwhile
        self::assertStringContainsString('The latest actions by everyone, newest first.', $html);
        self::assertStringContainsString(AuditWords::action("T{$tag}_SOMEONE_ELSE"), $html, 'Admin keeps everyone');
    }

    public function testAuditLogPagesSearchAndPersonPicker(): void
    {
        $tag = strtoupper(bin2hex(random_bytes(3)));
        $person = $this->createTestUser('Export Executive');
        $this->named($person, "Audit Person {$tag}");
        for ($i = 1; $i <= 30; $i++) {
            AuditLogRepository::log($person, "T{$tag}_PAGED", 'users', $person, 'note', null, "VALUE{$tag}");
        }
        $admin = $this->createTestUser('Admin');
        $this->signIn($admin);

        $html = $this->render(new AuditLogController(), ['action_type' => "T{$tag}_PAGED"]);
        self::assertStringContainsString('30 entries · page 1 of 2', $html);
        self::assertSame(25, substr_count($html, 'title="T' . $tag . '_PAGED"'), '25 per page');
        self::assertStringContainsString('Page 1 of 2', $html);
        self::assertStringContainsString('<option value="' . $person . '" >Audit Person ' . $tag . '</option>', $html, 'person picker by name');

        $html = $this->render(new AuditLogController(), ['action_type' => "T{$tag}_PAGED", 'page' => '2']);
        self::assertSame(5, substr_count($html, 'title="T' . $tag . '_PAGED"'));

        // One search box: the person's name, or the action typed as words.
        self::assertStringContainsString('30 entries', $this->render(new AuditLogController(), ['q' => "Audit Person {$tag}"]));
        self::assertStringContainsString('30 entries', $this->render(new AuditLogController(), ['q' => strtolower("t{$tag} paged")]));
        // Never the old / new values (D-229: no way to find an amount someone may not see).
        self::assertStringContainsString('0 entries', $this->render(new AuditLogController(), ['q' => "VALUE{$tag}"]));
    }
}
