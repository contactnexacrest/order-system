'use strict';

const auditMoneyMask = require('../services/auditMoneyMask');

const dashboardRepository = require('../repositories/dashboardRepository');
const auditLogRepository = require('../repositories/auditLogRepository');

/**
 * Port of App\Controllers\DashboardController. Spec Section 16 — the real
 * dashboard (Phase E). Every widget is independently permission-gated
 * rather than gating the whole page on one permission, since a
 * Reviewer/Auditor role should still see "my pending reviews" without
 * seeing order-level financials.
 */
async function index(req, res) {
  const user = req.user;
  const permissions = req.permissions || {};

  const canManageOrders = !!permissions.manage_orders;
  const canViewReports = !!permissions.view_reports;
  const canApproveEmail = !!permissions.approve_email_send;

  const searchTerm = String(req.query.q || '').trim();

  const data = {
    user,
    canManageOrders,
    stageBreakdown: [],
    activeOrderCount: 0,
    myPendingReviewCount: await dashboardRepository.pendingReviewCount(user.id),
    pendingEmailApprovalCount: canApproveEmail ? await dashboardRepository.pendingEmailApprovalCount() : null,
    pendingAmendmentApprovalCount: null,
    overdueBalance: [],
    overdueFreight: [],
    complianceWarnings: { lut: null, rcmc: null },
    recentActivity: [],
    activityMore: null,
    searchTerm,
    searchResults: [],
  };

  // Owner decision D-310 (point 27): the "My Approvals" tiles count what waits on the Approvals page.
  const approvalsInbox = require('../services/approvalsInbox');
  const approvalItems = await approvalsInbox.items(req);
  data.approvalCounts = approvalsInbox.counts(approvalItems);
  data.showApprovalTiles = approvalItems.length > 0 || approvalsInbox.isApprover(req);

  if (canManageOrders) {
    data.stageBreakdown = await dashboardRepository.activeOrdersByStage();
    data.activeOrderCount = await dashboardRepository.activeOrderCount();
    data.pendingAmendmentApprovalCount = await dashboardRepository.pendingAmendmentApprovalCount();
    data.overdueBalance = await dashboardRepository.overdueBalancePayments();
    data.overdueFreight = await dashboardRepository.overdueFreightPayments();
    data.complianceWarnings = await dashboardRepository.complianceExpiryWarnings();

    if (searchTerm !== '') {
      data.searchResults = await dashboardRepository.search(searchTerm);
    }
  }

  // Owner decision D-245 P4: the MD sees how many orders are ready to lock (nothing locks by itself).
  // D-261: the MD is asked "Ready for the Quoting level?" for Starter associates with enough completed, fully paid orders.
  // D-263: gated by the "Manage associates" permission (same as the associate page), not by the MD role.
  data.associateUpgrades = permissions.manage_associates ? await require('../services/associateAccess').upgradeSuggestions() : [];
  data.incentiveReadyCount = (permissions.manage_pricing && permissions.manage_incentives)
    ? (await require('../services/incentiveService').readyToLock()).length : null;
  if (data.incentiveReadyCount) {
    data.incentiveNextRun = await require('../services/associateCommission').payoutRunOn(new Date(Date.now() + 5.5 * 3600 * 1000).toISOString().slice(0, 10));
  }

  if (canViewReports) {
    // D-466 (owner 4 Dec 2026, replaces D-268's wider feed): everyone sees only their own actions; the full
    // app-wide feed only with the audit-log permission (Admin, MD, ED). 10 at first, "Show more" adds 10 (up to 100).
    const shown = activityShown(req.query.activity);
    data.activityAll = Boolean(permissions.view_audit_log);
    // App audit 5 Dec 2026: routine sign-ins / sign-outs are left out here (the Audit Log still lists them).
    const activityNames = require('../services/activityNames');
    let rows = await auditLogRepository.recentWithout(activityNames.SIGN_IN_ACTIONS, data.activityAll ? null : user.id, shown + 1);
    data.activityMore = rows.length > shown && shown < ACTIVITY_MAX ? shown + ACTIVITY_STEP : null;
    rows = rows.slice(0, shown);
    data.recentActivity = await activityNames.label(await auditMoneyMask.maskAll(req.permissions, rows));
  }

  data.agreementsExpiring = await require('./agreementController').expiringSoon(req);
  data.agreementPartyTypes = require('../repositories/agreementRepository').PARTY_TYPES;
  // Owner decision D-378: "Your target" — the signed-in person's own target only, containers only
  // (the order's FOB only for someone who already sees selling prices).
  // D-379: the "Your target" box is the Own level of the Sales targets report (off = no box).
  data.salesTarget = (await require('../services/reportAccess').can('sales_targets', 'own'))
    ? await require('../services/salesTargetService').dashboardFor(user.id, require('../helpers/dbDateTime').todayIst(), require('../services/moneyVisibility').can(permissions, 'selling')) : null;
  res.renderView('dashboard/index', data, 'layout/base');
}

const ACTIVITY_STEP = 10;
const ACTIVITY_MAX = 100;

/** D-466: how many Recent Activity entries to show — 10, 20 … 100 (anything else falls back to the nearest allowed). */
function activityShown(asked) {
  const n = parseInt(asked, 10) || 0;
  return Math.min(Math.ceil(Math.max(n, ACTIVITY_STEP) / ACTIVITY_STEP) * ACTIVITY_STEP, ACTIVITY_MAX);
}

module.exports = { index, activityShown };
