<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Config\Database;
use App\Controllers\ApprovalsController;
use App\Controllers\CoordinationController;
use App\Controllers\DashboardController;
use App\Controllers\EmailDispatchController;
use App\Controllers\NotificationController;
use App\Controllers\ReviewController;
use App\Helpers\NotificationLabels;
use App\Repositories\AuditLogRepository;
use App\Repositories\NotificationRepository;
use App\Repositories\OrderRepository;
use App\Services\ActiveDepartmentService;
use App\Services\OrderAccessService;
use App\Services\PermissionService;
use App\Tests\Support\DbTestCase;

/**
 * App audit 5 Dec 2026 (owner "approve all", mockups a01 + a02): Dashboard, My tasks, Notifications,
 * Approvals, Reviews, E-mail approvals and the line-price approval page in the one standard style, plus the
 * bugs found on them. Node twin: appAuditDashboardApprovals.test.js.
 */
final class AppAuditDashboardApprovalsTest extends DbTestCase
{
    private const VIEWS = __DIR__ . '/../../views/';

    protected function tearDown(): void
    {
        $_SESSION = [];
        $_GET = [];
        unset($_SERVER['REQUEST_URI']);
        parent::tearDown();
    }

    private function signIn(int $userId): void
    {
        $_SESSION = ['_auth_user_id' => $userId];
        PermissionService::resetCache();
        ActiveDepartmentService::resetCache();
        OrderAccessService::resetCache();
        \App\Services\ApprovalsInbox::resetCache();
    }

    private function render(callable $fn, array $get = []): string
    {
        $_GET = $get;
        ob_start();
        try {
            $fn();
        } finally {
            $html = (string) ob_get_clean();
        }
        return $html;
    }

    /** The view's text without its PHP / HTML comments — what a user can see. */
    private static function visible(string $file): string
    {
        $src = (string) file_get_contents(self::VIEWS . $file);
        $src = (string) preg_replace('#<\?php\s*/\*.*?\*/\s*\?>#s', '', $src);
        $src = (string) preg_replace('#/\*\*.*?\*/#s', '', $src);
        $src = (string) preg_replace('#//[^\n?]*#', '', $src);
        return $src;
    }

    // ---- Notifications ------------------------------------------------------------------------------------

    public function testEveryNotificationTypeHasAPlainLabel(): void
    {
        foreach (array_keys(\App\Services\EmailPolicy::NOTIFICATION_KINDS) as $type) {
            self::assertArrayHasKey($type, NotificationLabels::LABELS, "{$type} has plain words");
        }
        foreach (['client_intake_submitted', 'prospect_expiry_reminder', 'order_comment_from_client', 'ecgc_declaration_due', 'complaint_reply_from_client'] as $type) {
            self::assertArrayHasKey($type, NotificationLabels::LABELS);
        }
        foreach (NotificationLabels::LABELS as $type => $label) {
            self::assertStringNotContainsString('_', $label, "{$type}: no code in the words");
        }
        self::assertSame('New quotation request', NotificationLabels::label('client_intake_submitted'));
        self::assertSame('E-mail waiting for your approval', NotificationLabels::label('email_send_pending_approval'));
        self::assertSame('Some new thing', NotificationLabels::label('some_new_thing'), 'an unknown code is read out in words');
    }

    public function testNotificationsShowWordsTheOrderReferenceAndUnreadAllTabs(): void
    {
        $me = $this->createTestUser('Admin'); // may open every order, so the reference is a link
        $orderId = $this->createTestOrder($this->createTestClient());
        $ref = (string) OrderRepository::find($orderId)['order_reference'];
        NotificationRepository::createInAppOnly($me, 'client_intake_submitted', $orderId, 'New Quotation-stage intake submitted: Tab Test Buyer.');
        Database::connection()->prepare("UPDATE notifications SET created_at = '2026-12-04 22:12:05' WHERE user_id = :u")->execute(['u' => $me]);

        $this->signIn($me);
        $html = $this->render(fn () => (new NotificationController())->index([]));
        self::assertStringContainsString('<strong>New quotation request</strong>', $html);
        self::assertStringNotContainsString('<td>client_intake_submitted</td>', $html, 'no raw code');
        self::assertStringContainsString('04 Dec 2026, 22:12', $html);
        self::assertStringNotContainsString('2026-12-04 22:12:05', $html);
        self::assertStringContainsString('<a href="/orders/' . $orderId . '">' . htmlspecialchars($ref) . '</a>', $html);
        self::assertStringNotContainsString('Order #' . $orderId, $html, 'BUG: the internal id was shown');
        self::assertStringContainsString('data-tab-target="notifications-unread" aria-selected="true">Unread <span class="nav-badge">1</span>', $html);
        self::assertStringContainsString('data-tab-target="notifications-all"', $html);

        // Opened again: nothing is unread any more, and the Unread tab says where the rest is.
        $html = $this->render(fn () => (new NotificationController())->index([]));
        self::assertStringContainsString('Nothing new since you last looked — earlier notifications are under All.', $html);
        self::assertStringContainsString('<strong>New quotation request</strong>', $html, 'still under All');
    }

    // ---- Dashboard ----------------------------------------------------------------------------------------

    public function testRecentActivityNamesTheRecordAndLeavesSignInsOut(): void
    {
        $tag = strtoupper(bin2hex(random_bytes(3)));
        $me = $this->createTestUser('Export Executive');
        Database::connection()->prepare('UPDATE users SET name = :n WHERE id = :id')->execute(['n' => "Named Person {$tag}", 'id' => $me]);
        $orderId = $this->createTestOrder($this->createTestClient());
        $ref = (string) OrderRepository::find($orderId)['order_reference'];
        AuditLogRepository::log($me, "T{$tag}_PROFILE_SAVED", 'users', $me);
        AuditLogRepository::log($me, "T{$tag}_ORDER_TOUCHED", 'orders', $orderId);
        AuditLogRepository::log($me, 'LOGIN_SUCCESS_2FA', 'users', $me);
        AuditLogRepository::log($me, 'LOGOUT', 'users', $me);

        $this->signIn($me);
        $html = $this->render(fn () => (new DashboardController())->index([]));
        self::assertStringContainsString("Named Person {$tag}<span class=\"cell-sub\">User</span>", $html);
        self::assertStringNotContainsString('User #' . $me, $html, 'BUG: "User #1" instead of a name');
        self::assertStringContainsString(htmlspecialchars($ref) . '<span class="cell-sub">Order</span>', $html);
        self::assertStringNotContainsString('<td>Signed in</td>', $html, 'sign-ins are left out of the dashboard');
        self::assertStringNotContainsString('<td>Signed out</td>', $html);
        // The Audit Log still has them.
        $all = array_column(AuditLogRepository::search(null, null, $me, null, null, null, 10, 0), 'action_type');
        self::assertContains('LOGIN_SUCCESS_2FA', $all);
        // Buttons, not bare links.
        $view = (string) file_get_contents(self::VIEWS . 'dashboard/index.php');
        self::assertStringContainsString('<a class="btn-sm btn-secondary" href="/approvals">Open my approvals', $view);
        self::assertStringContainsString('<a class="btn-sm btn-secondary" href="/clients">Clients</a>', $view);
    }

    // ---- My tasks -----------------------------------------------------------------------------------------

    public function testMyTasksFindTypeAndDueGroups(): void
    {
        $today = '2026-12-05';
        $t = static fn (string $key, string $title, string $due, int $overdue, string $ref) => ['task_key' => $key, 'title' => $title, 'due_on' => $due, 'overdue' => $overdue, 'escalated' => 0,
            'order_reference' => $ref, 'subject' => 'Advance cleared', 'department_name' => 'Sales & Export', 'owner_name' => null];
        $tasks = [
            $t('raise_purchase', 'Raise the purchase requirement', '2026-12-04', 1, 'NC/SC/ORD/26/0412003'),
            $t('clear_payment', "Clear the buyer's payment", '2026-12-08', 0, 'MM-SENTINEL-10'),
            $t('raise_purchase', 'Raise the purchase requirement', '2026-12-30', 0, 'NC/SC/ORD/26/0412030'),
        ];
        $groups = CoordinationController::dueGroups($tasks, $today);
        self::assertSame([1, 1, 1], [count($groups['overdue']['rows']), count($groups['week']['rows']), count($groups['later']['rows'])]);
        self::assertSame(['Overdue', 'Due this week', 'Later'], array_column($groups, 'label'));

        [$kept, $find, $type, $options] = CoordinationController::filterTasks($tasks, ' 0412030 ', '');
        self::assertSame(['NC/SC/ORD/26/0412030'], array_column($kept, 'order_reference'));
        self::assertSame('0412030', $find);
        self::assertSame(['clear_payment' => "Clear the buyer's payment", 'raise_purchase' => 'Raise the purchase requirement'], $options);
        [$kept] = CoordinationController::filterTasks($tasks, 'purchase advance', 'raise_purchase');
        self::assertCount(2, $kept);
        [$kept, , $type] = CoordinationController::filterTasks($tasks, '', 'no_such_kind');
        self::assertSame('', $type, 'an unknown kind is ignored');
        self::assertCount(3, $kept);
    }

    public function testMyTasksPageHasTabsWithCountsFindRowAndFolds(): void
    {
        $admin = $this->createTestUser('Admin');
        $this->signIn($admin);
        $html = $this->render(fn () => (new CoordinationController())->myTasks([]));
        self::assertMatchesRegularExpression('#<a class="tab-btn" aria-selected="true" href="/my-tasks">My department <span class="nav-badge">\d+</span></a>#', $html);
        self::assertMatchesRegularExpression('#<a class="tab-btn" aria-selected="false" href="/my-tasks\?show=mine">Only orders I own <span class="nav-badge">\d+</span></a>#', $html);
        self::assertStringContainsString('<input type="search" name="q" value="" placeholder="Order or task, e.g. 0412030"', $html);
        self::assertStringContainsString('<option value="">All task types</option>', $html);
        self::assertStringNotContainsString("All of my department's tasks", $html);
        $html = $this->render(fn () => (new CoordinationController())->myTasks([]), ['show' => 'mine', 'q' => 'zz-no-such-order-zz']);
        self::assertStringContainsString('aria-selected="true" href="/my-tasks?show=mine&amp;q=zz-no-such-order-zz">Only orders I own', $html);
        self::assertStringContainsString('No task matches — clear the search to see the whole queue.', $html);
        self::assertStringContainsString('<input type="hidden" name="show" value="mine">', $html, 'Find keeps the tab');

        $list = (string) file_get_contents(self::VIEWS . 'coordination/my_tasks.php');
        self::assertStringContainsString('<tr><th></th><th>Order</th><th>Task</th><th>Due</th><th>Owner</th></tr>', $list, 'Open is the first column');
        self::assertStringContainsString("\\App\\Helpers\\Dates::short((string) \$t['due_on'])", $list, 'dates as 04 Dec 2026');
        self::assertStringContainsString('<div class="table-scroll">', $list, 'on a phone only the table scrolls');
        self::assertStringContainsString("include __DIR__ . '/_my_tasks_filters.php'", (string) file_get_contents(self::VIEWS . 'coordination/my_tasks_kanban.php'), 'the board has the same tabs and Find row');
    }

    // ---- Approvals ----------------------------------------------------------------------------------------

    public function testApprovalsUseTheTabBarAndAShortIntro(): void
    {
        $md = $this->createTestUser('Managing Director');
        $this->signIn($md);
        $html = $this->render(fn () => (new ApprovalsController())->index([]));
        self::assertStringContainsString('<div class="tabs-nav approvals-tabs" role="navigation" aria-label="Approval types">', $html);
        self::assertStringContainsString('<a class="tab-btn" aria-selected="true" href="/approvals?tab=all">All', $html);
        self::assertStringNotContainsString('filter-chip', $html);
        self::assertStringContainsString('Everything waiting for your approval, oldest first.', $html);
        self::assertStringContainsString('<summary>How it works</summary>', $html);
        self::assertStringNotContainsString('The older pages still work', $html);
        self::assertStringContainsString('<div class="table-scroll">', $html, 'the Review buttons stay reachable on a phone');
    }

    // ---- E-mail approvals ---------------------------------------------------------------------------------

    public function testEmailApprovalsTabsCardsAndFullWidthReasons(): void
    {
        $view = (string) file_get_contents(self::VIEWS . 'email/approvals.php');
        self::assertStringNotContainsString('width:160px', $view, 'BUG: the reason boxes cut their placeholder off at 160px');
        foreach (['btn-success', 'btn-accent', 'btn-warning', 'btn-sm btn-danger"'] as $colour) {
            self::assertStringNotContainsString($colour, $view);
        }
        self::assertSame(2, substr_count($view, 'class="btn-sm btn-danger-outline"'), 'Reject and Cancel send');
        foreach (['/approve', '/reject', '/send-now', '/cancel'] as $route) {
            self::assertStringContainsString('action="/email-log/<?= (int) $row[\'id\'] ?>' . $route . '"', $view, 'same POST routes');
        }

        $clientId = $this->createTestClient();
        $orderId = $this->createTestOrder($clientId);
        $ref = (string) OrderRepository::find($orderId)['order_reference'];
        $sales = $this->createTestUser('Export Executive');
        Database::connection()->prepare('UPDATE users SET name = :n WHERE id = :id')->execute(['n' => 'Asking Person', 'id' => $sales]);
        $pdo = Database::connection();
        $ids = [];
        foreach (['pending_approval', 'approved'] as $status) {
            $pdo->prepare("INSERT INTO email_log (order_id, template_key, recipient_email, subject, body_snapshot, status, requested_by, created_at)
                           VALUES (:o, 'test', 'buyer@email.com', 'PHPUnit audit', 'Body', :s, :u, '2026-12-04 21:40:00')")->execute(['o' => $orderId, 's' => $status, 'u' => $sales]);
            $ids[] = (int) $pdo->lastInsertId();
        }
        try {
            $this->signIn($this->createTestUser('Admin'));
            $html = $this->render(fn () => (new EmailDispatchController())->approvalQueue([]));
            self::assertMatchesRegularExpression('#data-tab-target="email-waiting" aria-selected="true">Waiting for you <span class="nav-badge">\d+</span>#', $html);
            self::assertMatchesRegularExpression('#data-tab-target="email-approved" aria-selected="false">Approved, not sent yet <span class="nav-badge">\d+</span>#', $html);
            self::assertStringContainsString('<h2 style="margin:0">E-mail — ' . htmlspecialchars($ref) . '</h2>', $html);
            self::assertStringContainsString('To buyer@email.com · asked by Asking Person · 04 Dec 2026, 21:40', $html);
            self::assertStringContainsString('<span class="badge badge-warning">Waiting for you</span>', $html);
            self::assertStringContainsString('<span class="badge badge-success">Approved, not sent yet</span>', $html);
            $waiting = substr($html, (int) strpos($html, 'id="email-waiting"'), (int) strpos($html, 'id="email-approved"') - (int) strpos($html, 'id="email-waiting"'));
            self::assertStringContainsString('id="email-' . $ids[0] . '"', $waiting);
            self::assertStringNotContainsString('id="email-' . $ids[1] . '"', $waiting, 'approved e-mails are on their own tab');
        } finally {
            $pdo->exec('DELETE FROM email_log WHERE id IN (' . implode(',', $ids) . ')');
        }
    }

    // ---- Reviews and the price approval page ------------------------------------------------------------

    public function testReviewsTitleAndPriceApprovalWithoutDecisionNumbers(): void
    {
        $this->signIn($this->createTestUser('Export Executive'));
        $html = $this->render(fn () => (new ReviewController())->queue([]));
        self::assertStringContainsString('<h1>Documents waiting for your review</h1>', $html);
        self::assertStringNotContainsString('My Review Queue', $html);

        $page = self::visible('orders/price_approval.php');
        self::assertDoesNotMatchRegularExpression('#\(D-44[01]#', $page);
        self::assertStringNotContainsString('(D-441)', $page);
        self::assertStringNotContainsString('permission "Manage pricing"', $page);
        self::assertStringNotContainsString('(D-440)', $page);
    }
}
