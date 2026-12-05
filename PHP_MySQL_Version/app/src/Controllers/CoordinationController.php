<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Helpers\Flash;
use App\Helpers\View;
use App\Repositories\AuditLogRepository;
use App\Repositories\DepartmentRepository;
use App\Repositories\DepartmentTaskRepository;
use App\Repositories\NotificationRepository;
use App\Repositories\OrderRepository;
use App\Repositories\UserRepository;
use App\Services\ActiveDepartmentService;
use App\Services\AuthService;
use App\Services\OrderAccessService;

/**
 * Owner decision D-214 (2026-10-31), phase 4: the system coordinates —
 * "My tasks" (the department's queue), one owner per department per order,
 * the management cockpit, and the task due days in Admin. Port:
 * coordinationController.js.
 */
final class CoordinationController
{
    /** @return list<string>|null the department codes whose work this person sees (null = every department) */
    private static function departmentsFor(int $userId): ?array
    {
        return DepartmentTaskRepository::scopeFor(ActiveDepartmentService::current($userId));
    }

    /**
     * D-268: a staff member with no current department membership (and no
     * Admin "Preview as") sees only the tasks on orders they own — never
     * every department's queue. Management (the cockpit permission: Admin,
     * MD/ED, directors, Order Coordinator) keeps the company-wide view.
     */
    private static function ownTasksOnly(int $userId): bool
    {
        if (ActiveDepartmentService::current($userId) !== null || ActiveDepartmentService::preview() !== null) {
            return false;
        }
        $user = AuthService::currentUser();
        return !\App\Services\PermissionService::can($userId, isset($user['role_id']) ? (int) $user['role_id'] : null, 'view_cockpit');
    }

    /**
     * @param list<array<string,mixed>> $tasks
     * @return list<array<string,mixed>> only tasks on orders this person can open, whose page they can open
     * (QA Round 11, R11-N12: a procurement page needs Manage purchasing or Approve purchases), and — for "Approve the
     * award" — only when this person may approve that award (Approve purchases within the designation limit, or See
     * purchase limits above the D-441 price limit; D-214 phase 3–4).
     */
    private static function visible(array $tasks): array
    {
        $seen = [];
        $user = AuthService::currentUser();
        $userId = (int) ($user['id'] ?? 0);
        $roleId = isset($user['role_id']) ? (int) $user['role_id'] : null;
        $procurement = null;
        return array_values(array_filter($tasks, static function (array $t) use (&$seen, &$procurement, $userId, $roleId): bool {
            $id = (int) $t['order_id'];
            if (!($seen[$id] ??= OrderAccessService::currentUserMaySeeOrderId($id))) {
                return false;
            }
            if (!preg_match('#^/procurement/(\d+)#', (string) ($t['link'] ?? ''), $m)) {
                return true;
            }
            $procurement ??= \App\Services\PermissionService::can($userId, $roleId, 'manage_purchasing')
                || \App\Services\PermissionService::can($userId, $roleId, 'approve_purchases')
                || \App\Services\PermissionService::can($userId, $roleId, 'see_purchase_limits');
            if (($t['task_key'] ?? '') !== 'approve_purchase') {
                return \App\Services\PermissionService::can($userId, $roleId, 'manage_purchasing') || \App\Services\PermissionService::can($userId, $roleId, 'approve_purchases');
            }
            if (!$procurement) {
                return false;
            }
            $r = \App\Repositories\PurchasingRepository::find((int) $m[1]);
            if ($r === null || $r['awarded_quote_id'] === null) {
                return false;
            }
            $value = \App\Services\PurchasingService::awardValue(['unit_price_inr' => $r['awarded_unit_price_inr'], 'gst_percent' => $r['awarded_gst_percent']], (float) $r['quantity']);
            return \App\Services\PurchasingService::approvalRefusal($userId, $roleId, $r, $value) === null;
        }));
    }

    /**
     * Owner decision D-320 (point 26): "My tasks (n)" in the left menu — the
     * number of tasks the My tasks page opens on for this person (the same
     * department scope, own-orders-only rule and order visibility). A failing
     * query never breaks the page around the menu.
     */
    public static function myTaskCount(int $userId): int
    {
        try {
            $tasks = self::visible(DepartmentTaskRepository::open(self::departmentsFor($userId)));
            if (self::ownTasksOnly($userId)) {
                $tasks = array_filter($tasks, static fn (array $t): bool => (int) ($t['owner_id'] ?? 0) === $userId);
            }
            return count($tasks);
        } catch (\Throwable $e) {
            error_log('[MyTasksCount] ' . $e->getMessage());
            return 0;
        }
    }

    public function myTasks(array $params): void
    {
        $userId = (int) AuthService::currentUserId();
        $ownOnly = self::ownTasksOnly($userId);
        $mine = $ownOnly || ($_GET['show'] ?? '') === 'mine';
        $all = self::visible(DepartmentTaskRepository::open(self::departmentsFor($userId)));
        $own = array_values(array_filter($all, static fn (array $t): bool => (int) ($t['owner_id'] ?? 0) === $userId));
        $tasks = $mine ? $own : $all;
        // App audit 5 Dec 2026 (owner "approve all", mockup a01): a Find box (order or task text) and a task-type
        // picker, the same on the list and the board. Node twin: coordinationController.myTasks.
        [$tasks, $find, $type, $typeOptions] = self::filterTasks($tasks, (string) ($_GET['q'] ?? ''), (string) ($_GET['type'] ?? ''));
        $common = [
            'mine' => $mine,
            'ownOnly' => $ownOnly,
            'acting' => ActiveDepartmentService::actingLabel($userId),
            'counts' => ['department' => count($all), 'mine' => count($own)],
            'find' => $find,
            'type' => $type,
            'typeOptions' => $typeOptions,
        ];
        // The Kanban UI template shows the queue as a board: escalated, overdue, due today, coming up.
        if (\App\Services\UiTemplateService::showsBoard(AuthService::currentUser()['ui_template_preference_id'] ?? null)) {
            $today = date('Y-m-d');
            $columns = ['escalated' => ['label' => 'Escalated', 'rows' => []], 'overdue' => ['label' => 'Overdue', 'rows' => []],
                'today' => ['label' => 'Due today', 'rows' => []], 'upcoming' => ['label' => 'Coming up', 'rows' => []]];
            foreach ($tasks as $t) {
                $key = (int) $t['escalated'] === 1 ? 'escalated' : ((int) $t['overdue'] === 1 ? 'overdue' : ((string) $t['due_on'] === $today ? 'today' : 'upcoming'));
                $columns[$key]['rows'][] = $t;
            }
            View::render('coordination/my_tasks_kanban', $common + ['columns' => $columns], 'layout/base');
            return;
        }
        View::render('coordination/my_tasks', $common + [
            'tasks' => $tasks,
            'groups' => self::dueGroups($tasks, date('Y-m-d')),
            // Owner hard rule 2026-11-01: a Kanban user who switched to the list can switch back.
            'kanbanUser' => \App\Services\UiTemplateService::resolve(AuthService::currentUser()['ui_template_preference_id'] ?? null) === 'kanban',
        ], 'layout/base');
    }

    /**
     * App audit 5 Dec 2026: keeps the tasks whose order, task, detail, department or owner holds every typed word,
     * and (when picked) only one kind of task. The picker lists the kinds of task in the queue shown.
     *
     * @param list<array<string,mixed>> $tasks
     * @return array{0: list<array<string,mixed>>, 1: string, 2: string, 3: array<string,string>}
     */
    public static function filterTasks(array $tasks, string $find, string $type): array
    {
        $find = trim(mb_substr($find, 0, 100));
        $options = [];
        foreach ($tasks as $t) {
            $options[(string) $t['task_key']] = (string) $t['title'];
        }
        asort($options, SORT_NATURAL | SORT_FLAG_CASE);
        $type = isset($options[$type]) ? $type : '';
        $words = preg_split('/\s+/', mb_strtolower($find), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $tasks = array_values(array_filter($tasks, static function (array $t) use ($type, $words): bool {
            if ($type !== '' && (string) $t['task_key'] !== $type) {
                return false;
            }
            $text = mb_strtolower(implode(' ', [(string) ($t['order_reference'] ?? ''), (string) ($t['title'] ?? ''), (string) ($t['subject'] ?? ''), (string) ($t['department_name'] ?? ''), (string) ($t['owner_name'] ?? '')]));
            foreach ($words as $w) {
                if (!str_contains($text, $w)) {
                    return false;
                }
            }
            return true;
        }));
        return [$tasks, $find, $type, $options];
    }

    /**
     * App audit 5 Dec 2026 (mockup a01): the list in three folds — Overdue (escalated too), Due this week (the next
     * 7 days) and Later — each still earliest due first.
     *
     * @param list<array<string,mixed>> $tasks
     * @return array<string, array{label: string, rows: list<array<string,mixed>>}>
     */
    public static function dueGroups(array $tasks, string $today): array
    {
        $weekEnd = date('Y-m-d', (int) strtotime($today . ' +6 days'));
        $groups = ['overdue' => ['label' => 'Overdue', 'rows' => []], 'week' => ['label' => 'Due this week', 'rows' => []], 'later' => ['label' => 'Later', 'rows' => []]];
        foreach ($tasks as $t) {
            $due = substr((string) $t['due_on'], 0, 10);
            $key = ((int) $t['overdue'] === 1 || (int) $t['escalated'] === 1) ? 'overdue' : ($due <= $weekEnd ? 'week' : 'later');
            $groups[$key]['rows'][] = $t;
        }
        return $groups;
    }

    public function cockpit(array $params): void
    {
        // Owner decision D-379: Department = the rows of the viewer's departments only; Own = their departments'
        // rows with only the work they own; All = every department (as before).
        $level = \App\Services\ReportAccess::level('cockpit');
        $me = (int) (\App\Services\AuthService::currentUser()['id'] ?? 0);
        $codes = ($level === \App\Services\ReportAccess::OWN || $level === \App\Services\ReportAccess::DEPARTMENT)
            ? \App\Services\ReportAccess::departmentCodes($me) : null;
        $tasks = self::visible(DepartmentTaskRepository::open($codes));
        if ($level === \App\Services\ReportAccess::OWN) {
            $tasks = array_values(array_filter($tasks, static fn (array $t): bool => $t['owner_id'] !== null && (int) $t['owner_id'] === $me));
        }
        // D-269: every active department has a row, with zeros when it has no open work.
        $byDepartment = [];
        foreach (\App\Repositories\DepartmentRepository::departments(true) as $d) {
            if ($codes !== null && !in_array((string) $d['code'], $codes, true)) {
                continue;
            }
            $byDepartment[(string) $d['name']] = ['color' => $d['color'], 'open' => 0, 'overdue' => 0, 'escalated' => 0, 'unowned' => 0];
        }
        foreach ($tasks as $t) {
            $key = (string) $t['department_name'];
            $byDepartment[$key] ??= ['color' => $t['department_color'], 'open' => 0, 'overdue' => 0, 'escalated' => 0, 'unowned' => 0];
            $byDepartment[$key]['open']++;
            $byDepartment[$key]['overdue'] += (int) $t['overdue'];
            $byDepartment[$key]['escalated'] += (int) $t['escalated'];
            $byDepartment[$key]['unowned'] += $t['owner_id'] === null ? 1 : 0;
        }
        View::render('coordination/cockpit', [
            'byDepartment' => $byDepartment,
            'escalated' => array_values(array_filter($tasks, static fn (array $t): bool => (int) $t['escalated'] === 1)),
            'supplierDelays' => array_values(array_filter($tasks, static fn (array $t): bool => $t['task_key'] === 'chase_supplier' && (int) $t['overdue'] === 1)),
            'ordersByStatus' => DepartmentTaskRepository::ordersByStatus($codes !== null ? \App\Services\ReportAccess::scopeSql('cockpit', 'o') : null),
            // Owner decision D-378: the sales target box — company target ON and manage_sales_targets;
            // its money lines only with view_price_buildup as well.
            // D-379: and only at the cockpit's All level (the company target is company-wide).
            'salesTargets' => \App\Services\SalesTargetService::canManage() && $codes === null ? \App\Services\SalesTargetService::cockpitBox(date('Y-m-d')) : null,
            'salesTargetsMoney' => \App\Services\SalesTargetService::canSeeMoney(),
        ], 'layout/base');
    }

    public function taskTypes(array $params): void
    {
        View::render('coordination/task_types', ['types' => DepartmentTaskRepository::types()], 'layout/base');
    }

    public function updateTaskTypes(array $params): void
    {
        $user = AuthService::currentUser();
        $standard = (array) ($_POST['standard_days'] ?? []);
        $escalate = (array) ($_POST['escalate_after_days'] ?? []);
        $changes = [];
        foreach (DepartmentTaskRepository::types() as $t) {
            $key = (string) $t['task_key'];
            $s = trim((string) ($standard[$key] ?? ''));
            $e = trim((string) ($escalate[$key] ?? ''));
            if (!ctype_digit($s) || !ctype_digit($e) || (int) $s > 90 || (int) $e > 90) {
                Flash::set('error', "Enter whole days from 0 to 90 for \"{$t['title']}\".");
                header('Location: /admin/task-types');
                return;
            }
            if ((int) $s !== (int) $t['standard_days'] || (int) $e !== (int) $t['escalate_after_days']) {
                $changes[$key] = [(int) $s, (int) $e, $t];
            }
        }
        foreach ($changes as $key => [$s, $e, $t]) {
            DepartmentTaskRepository::updateType($key, $s, $e);
            AuditLogRepository::log((int) $user['id'], 'TASK_TYPE_DAYS_UPDATED', 'department_task_types', null, $key,
                "{$t['standard_days']} days, escalate after {$t['escalate_after_days']}", "{$s} days, escalate after {$e}");
        }
        Flash::set('success', $changes === [] ? 'Nothing changed.' : 'Task days saved (' . count($changes) . ' changed).');
        header('Location: /admin/task-types');
    }

    /** A department's manager (or MD/ED, Admin, the Order Coordinator) chooses who owns the order for that department. */
    public function setOwner(array $params): void
    {
        $user = AuthService::currentUser();
        $orderId = (int) $params['id'];
        $back = "Location: /orders/{$orderId}#department-owners";
        $order = OrderRepository::find($orderId);
        if ($order === null) {
            http_response_code(404);
            echo 'Order not found.';
            return;
        }
        $department = DepartmentRepository::findDepartment((int) ($_POST['department_id'] ?? 0));
        $owner = UserRepository::findById((int) ($_POST['user_id'] ?? 0));
        $mayFor = self::departmentsFor((int) $user['id']);
        $candidates = $department !== null ? array_map(static fn (array $c): int => (int) $c['id'], DepartmentTaskRepository::candidates((int) $department['id'])) : [];
        $error = match (true) {
            $department === null => 'Choose the department.',
            $mayFor !== null && !in_array((string) $department['code'], $mayFor, true) => "You assign owners for your own department only — not {$department['name']}.",
            $owner === null || !in_array((int) $owner['id'], $candidates, true) => "Choose a person who works in {$department['name']}.",
            default => null,
        };
        if ($error !== null) {
            Flash::set('error', $error);
            header($back);
            return;
        }
        DepartmentTaskRepository::setOwner($orderId, (int) $department['id'], (int) $owner['id'], (int) $user['id']);
        AuditLogRepository::log((int) $user['id'], 'ORDER_DEPARTMENT_OWNER_SET', 'orders', $orderId, $department['code'], null, (string) $owner['name']);
        NotificationRepository::create((int) $owner['id'], null, 'order_department_owner', $orderId,
            "You now own order {$order['order_reference']} for {$department['name']} — its {$department['name']} tasks are in My tasks.");
        Flash::set('success', "{$owner['name']} now owns this order for {$department['name']}.");
        header($back);
    }
}
