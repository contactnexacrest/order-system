<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Helpers\View;
use App\Repositories\AuditLogRepository;
use App\Repositories\DashboardRepository;
use App\Services\AuthService;
use App\Services\PermissionService;

/**
 * Spec Section 16 — the real dashboard (Phase E). The Phase A stub just
 * listed every order in a flat table; this replaces it with the actual
 * spec'd widgets. Every widget is independently permission-gated rather
 * than gating the whole page on one permission, since a Reviewer/Auditor
 * role should still see "my pending reviews" without seeing order-level
 * financials.
 */
final class DashboardController
{
    public function index(array $params): void
    {
        $user = AuthService::currentUser();
        $userId = (int) $user['id'];
        $roleId = $user['role_id'] !== null ? (int) $user['role_id'] : null;

        $canManageOrders = PermissionService::can($userId, $roleId, 'manage_orders');
        $canViewReports = PermissionService::can($userId, $roleId, 'view_reports');
        $canApproveEmail = PermissionService::can($userId, $roleId, 'approve_email_send');

        $data = [
            'user' => $user,
            'canManageOrders' => $canManageOrders,
            'stageBreakdown' => [],
            'activeOrderCount' => 0,
            'myPendingReviewCount' => DashboardRepository::pendingReviewCount($userId),
            'pendingEmailApprovalCount' => $canApproveEmail ? DashboardRepository::pendingEmailApprovalCount() : null,
            'pendingAmendmentApprovalCount' => null,
            'overdueBalance' => [],
            'overdueFreight' => [],
            'complianceWarnings' => ['lut' => null, 'rcmc' => null],
            'recentActivity' => [],
            'activityMore' => null,
            'searchTerm' => trim((string) ($_GET['q'] ?? '')),
            'searchResults' => [],
        ];

        // Owner decision D-310 (point 27): the "My Approvals" tiles count what waits on the Approvals page.
        $approvalItems = \App\Services\ApprovalsInbox::items($userId, $roleId);
        $data['approvalCounts'] = \App\Services\ApprovalsInbox::counts($approvalItems);
        $data['showApprovalTiles'] = $approvalItems !== [] || \App\Services\ApprovalsInbox::isApprover($userId, $roleId);

        if ($canManageOrders) {
            $data['stageBreakdown'] = DashboardRepository::activeOrdersByStage();
            $data['activeOrderCount'] = DashboardRepository::activeOrderCount();
            $data['pendingAmendmentApprovalCount'] = DashboardRepository::pendingAmendmentApprovalCount();
            $data['overdueBalance'] = DashboardRepository::overdueBalancePayments();
            $data['overdueFreight'] = DashboardRepository::overdueFreightPayments();
            $data['complianceWarnings'] = DashboardRepository::complianceExpiryWarnings();

            if ($data['searchTerm'] !== '') {
                $data['searchResults'] = DashboardRepository::search($data['searchTerm']);
            }
        }

        // Owner decision D-245 P4: the MD sees how many orders are ready to lock (nothing locks by itself).
        $data['incentiveReadyCount'] = PermissionService::can($userId, $roleId, 'manage_pricing') && PermissionService::can($userId, $roleId, 'manage_incentives')
            ? count(\App\Services\IncentiveService::readyToLock()) : null;

        // D-261: the MD is asked "Ready for the Quoting level?" for Starter associates with enough completed, fully paid orders.
        // D-263: gated by the "Manage associates" permission (same as the associate page), not by the MD role.
        $data['associateUpgrades'] = PermissionService::can($userId, $roleId, 'manage_associates') ? \App\Services\AssociateAccess::upgradeSuggestions() : [];

        if ($canViewReports) {
            // D-466 (owner 4 Dec 2026, replaces D-268's wider feed): everyone sees only their own actions; the full
            // app-wide feed only with the audit-log permission (Admin, MD, ED). 10 at first, "Show more" adds 10 (up to 100).
            $shown = self::activityShown($_GET['activity'] ?? null);
            $data['activityAll'] = PermissionService::can($userId, $roleId, 'view_audit_log');
            // App audit 5 Dec 2026: routine sign-ins / sign-outs are left out here (the Audit Log still lists them).
            $rows = AuditLogRepository::recentWithout(\App\Services\ActivityNames::SIGN_IN_ACTIONS, $data['activityAll'] ? null : $userId, $shown + 1);
            $data['activityMore'] = count($rows) > $shown && $shown < self::ACTIVITY_MAX ? $shown + self::ACTIVITY_STEP : null;
            $rows = array_slice($rows, 0, $shown);
            $data['recentActivity'] = \App\Services\ActivityNames::label(\App\Services\AuditMoneyMask::maskAll($rows));
        }

        // Owner decision D-378: "Your target" — the signed-in person's own target only, containers only
        // (the order's FOB only for someone who already sees selling prices).
        // D-379: the "Your target" box is the Own level of the Sales targets report (off = no box).
        $data['salesTarget'] = \App\Services\ReportAccess::can('sales_targets', \App\Services\ReportAccess::OWN)
            ? \App\Services\SalesTargetService::dashboardFor($userId, date('Y-m-d'), \App\Services\MoneyVisibility::can('selling')) : null;

        View::render('dashboard/index', $data, 'layout/base');
    }

    public const ACTIVITY_STEP = 10;
    public const ACTIVITY_MAX = 100;

    /** D-466: how many Recent Activity entries to show — 10, 20 … 100 (anything else falls back to the nearest allowed). */
    public static function activityShown($asked): int
    {
        $n = (int) $asked;
        $n = (int) (ceil(max($n, self::ACTIVITY_STEP) / self::ACTIVITY_STEP) * self::ACTIVITY_STEP);
        return min($n, self::ACTIVITY_MAX);
    }
}
