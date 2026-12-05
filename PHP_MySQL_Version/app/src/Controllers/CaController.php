<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Helpers\Csv;
use App\Helpers\Flash;
use App\Helpers\FinancialYear;
use App\Helpers\View;
use App\Repositories\AuditLogRepository;
use App\Repositories\CaBankStatementRepository;
use App\Repositories\CaExpenseRepository;
use App\Repositories\CaExportBenefitRepository;
use App\Repositories\CaFyLockRepository;
use App\Repositories\CaRepository;
use App\Repositories\CompanySettingsRepository;
use App\Repositories\LookupRepository;
use App\Repositories\OrderPaymentStatusRepository;
use App\Repositories\OrderRepository;
use App\Repositories\UserRepository;
use App\Repositories\ZohoSyncLogRepository;
use App\Services\AuthService;
use App\Services\BankStatementCsvParser;
use App\Services\CaFyLockGuard;
use App\Services\CaSyncService;
use App\Services\PermissionService;
use App\Services\ZohoBooksService;

/**
 * CA / Accounting module — independent of the order-pipeline system. Every
 * route here is gated on ca_module_view (see public_html/index.php), never
 * on manage_orders, so a CA/Accounts-only user can reach this without any
 * order-management access.
 */
final class CaController
{
    private function usersById(): array
    {
        $usersById = [];
        foreach (UserRepository::listActive() as $u) {
            $usersById[(int) $u['id']] = $u['name'];
        }
        return $usersById;
    }

    /**
     * 90-item backlog item #13: the CA module had no CSV export anywhere
     * (only CSV import, for a bank statement). Extracted as static
     * methods — same reasoning as ReportController's *CsvRows() helpers —
     * purely so this can be unit-tested without exercising Csv::stream()'s
     * exit() call.
     *
     * @return array{headers: string[], rows: array<int, array<string, mixed>>}
     */
    public static function settlementRegisterCsvRows(array $legRows): array
    {
        $rows = array_map(static fn(array $r): array => [
            'Order Ref' => $r['buyer_inquiry_ref'],
            'Client' => $r['company_legal_name'],
            'Leg' => ucfirst($r['leg']),
            'Cleared On' => $r['cleared_at'],
            'Foreign Amount' => $r['foreign_amount'],
            'Currency' => $r['currency_code'],
            'INR Actual' => $r['inr_actual'],
            // D-244: the amount at the recorded rate while the INR credited is not known yet.
            'INR Estimated (at recorded rate)' => $r['inr_actual'] === null && ($r['inr_estimated'] ?? null) !== null ? round((float) $r['inr_estimated'], 2) : null,
            'Forex Gain/(Loss)' => $r['forex_gain_loss'],
            // D-244 (owner 4 Nov 2026): rupees the bank kept from the credit — shown as bank charges, not forex.
            'Bank Charges (deducted from credit)' => $r['bank_charges_inr'] ?? null,
        ], $legRows);

        return ['headers' => ['Order Ref', 'Client', 'Leg', 'Cleared On', 'Foreign Amount', 'Currency', 'INR Actual', 'INR Estimated (at recorded rate)', 'Forex Gain/(Loss)', 'Bank Charges (deducted from credit)'], 'rows' => $rows];
    }

    /** @return array{headers: string[], rows: array<int, array<string, mixed>>} */
    public static function expensesCsvRows(array $expenses): array
    {
        $rows = array_map(static fn(array $e): array => [
            'Date' => $e['expense_date'],
            'Category' => $e['category'],
            'Vendor' => $e['vendor_name'] ?? '',
            'Description' => $e['description'] ?? '',
            'Amount' => $e['amount'],
            'Currency' => $e['currency_code'],
            'Order Ref' => $e['order_reference'] ?? '',
            'TDS Applicable' => $e['is_tds_applicable'] ? 'Yes' : 'No',
            'TDS Amount' => $e['tds_amount'] ?? '',
        ], $expenses);

        return ['headers' => ['Date', 'Category', 'Vendor', 'Description', 'Amount', 'Currency', 'Order Ref', 'TDS Applicable', 'TDS Amount'], 'rows' => $rows];
    }

    /** @return array{headers: string[], rows: array<int, array<string, mixed>>} */
    public static function exportBenefitsCsvRows(array $benefits): array
    {
        $rows = array_map(static fn(array $b): array => [
            'Claimed On' => $b['claimed_at'],
            'Scheme' => $b['scheme_name'],
            'Order Ref' => $b['order_reference'] ?? '',
            'Reference' => $b['reference_number'] ?? '',
            'Claimed Amount' => $b['claimed_amount'],
            'Currency' => $b['currency_code'],
            'Received Amount' => $b['received_amount'] ?? '',
            'Received On' => $b['received_at'] ?? '',
            'Status' => $b['received_amount'] !== null ? 'Received' : 'Claimed',
        ], $benefits);

        return ['headers' => ['Claimed On', 'Scheme', 'Order Ref', 'Reference', 'Claimed Amount', 'Currency', 'Received Amount', 'Received On', 'Status'], 'rows' => $rows];
    }

    /**
     * Owner request 2026-10-30: CAFIN as CSV for every order of a financial
     * year — a summary row per order, or every CAFIN line — for whoever may
     * see CAFIN (view_cafin). Internal only: never offered to the client.
     */
    public function cafinExport(array $params): void
    {
        $years = \App\Services\CafinExportService::financialYears();
        $fy = (string) ($_GET['fy'] ?? '');
        $fy = in_array($fy, $years, true) ? $fy : FinancialYear::current();
        $status = (string) ($_GET['status'] ?? 'all');
        $status = isset(\App\Services\CafinExportService::STATUSES[$status]) ? $status : 'all';
        $format = (string) ($_GET['format'] ?? '');
        // D-379: only the orders the person's CAFIN export level shows.
        $orderIds = \App\Services\ReportAccess::orderIdsInScope('cafin', \App\Services\CafinExportService::orderIds($fy, $status));
        // Owner decision D-245 P5: "Include open orders (estimated)" (default) or "Locked orders only".
        $scope = ($_GET['scope'] ?? '') === 'locked' ? 'locked' : 'all';
        if ($scope === 'locked') {
            $orderIds = \App\Services\CafinExportService::lockedOnly($orderIds);
        }
        if ($format === 'summary' || $format === 'detail') {
            $user = AuthService::currentUser();
            AuditLogRepository::log((int) $user['id'], 'CAFIN_CSV_EXPORTED', 'orders', null, 'cafin_csv', null, "{$format} · FY {$fy} · {$status} · {$scope} · " . count($orderIds) . ' orders');
            $name = 'CAFIN_' . $format . '_FY' . $fy . ($status !== 'all' ? '_' . $status : '') . '_INTERNAL.csv';
            if ($format === 'summary') {
                Csv::stream($name, \App\Services\CafinExportService::SUMMARY_HEADERS, \App\Services\CafinExportService::summaryRows($orderIds));
            }
            Csv::stream($name, \App\Services\CafinExportService::DETAIL_HEADERS, \App\Services\CafinExportService::detailRows($orderIds));
        }
        View::render('ca/cafin_export', [
            'years' => $years,
            'fy' => $fy,
            'status' => $status,
            'statuses' => \App\Services\CafinExportService::STATUSES,
            'scope' => $scope,
            'orderCount' => count($orderIds),
        ], 'layout/base');
    }

    public function index(array $params): void
    {
        $user = AuthService::currentUser();
        $roleId = $user['role_id'] !== null ? (int) $user['role_id'] : null;

        // D-379: the settlement register limited to the orders the person's CA reports level shows.
        $settlements = CaRepository::settlementRegister('ca_reports');
        // Point 3 (2026-10-01): zoho-sync and fy-locks are gated on the
        // stricter ca_module_manage, not the plain ca_module_view every
        // other link here needs — hiding their cards for a
        // view-only CA user avoids offering a link that 403s.
        $canManageCa = PermissionService::can((int) $user['id'], $roleId, 'ca_module_manage');
        // D-395 (20 Nov 2026): "Needs attention" boxes, register summary and quick filters.
        $summary = \App\Services\CaOverviewService::registerSummary($settlements);
        $show = \App\Services\CaOverviewService::normaliseFilter(isset($_GET['show']) ? (string) $_GET['show'] : null);

        // App redesign (owner "approve all", 5 Dec 2026, mockup a08): the register gets a Find box (order ref, client,
        // FIRC ref), a financial-year select (by the cleared-on date) and 30 rows per page. Totals above stay whole.
        $rows = \App\Services\CaOverviewService::filterRegister($settlements, $show);
        $q = trim((string) ($_GET['q'] ?? ''));
        $fy = trim((string) ($_GET['fy'] ?? ''));
        $fyOptions = FinancialYear::labelsPresentIn(array_values(array_filter(array_map(static fn (array $r): string => substr((string) ($r['cleared_at'] ?? ''), 0, 10), $settlements), static fn (string $d): bool => $d !== '')));
        if (!in_array($fy, $fyOptions, true)) {
            $fy = '';
        }
        if ($fy !== '') {
            $rows = array_values(array_filter($rows, static fn (array $r): bool => !empty($r['cleared_at']) && FinancialYear::label(substr((string) $r['cleared_at'], 0, 10)) === $fy));
        }
        if ($q !== '') {
            $needle = mb_strtolower($q);
            $rows = array_values(array_filter($rows, static fn (array $r): bool => str_contains(mb_strtolower(implode(' ', [(string) ($r['buyer_inquiry_ref'] ?? ''), (string) ($r['company_legal_name'] ?? ''), (string) ($r['firc_reference'] ?? '')])), $needle)));
        }
        $perPage = 30;
        $total = count($rows);
        $pages = max(1, (int) ceil($total / $perPage));
        $page = min($pages, max(1, (int) ($_GET['page'] ?? 1)));

        View::render('ca/index', [
            'settlements' => array_slice($rows, ($page - 1) * $perPage, $perPage),
            'registerQ' => $q,
            'registerFy' => $fy,
            'fyOptions' => $fyOptions,
            'paging' => ['page' => $page, 'pages' => $pages, 'total' => $total, 'from' => $total === 0 ? 0 : ($page - 1) * $perPage + 1, 'to' => min($total, $page * $perPage)],
            'summary' => $summary,
            'show' => $show,
            'attention' => \App\Services\CaOverviewService::attention(
                $summary,
                $canManageCa,
                \App\Services\ReportAccess::can('ca_reports', \App\Services\ReportAccess::ALL),
                date('Y-m-d')
            ),
            'usersById' => $this->usersById(),
            'canManageCa' => $canManageCa,
        ], 'layout/base');
    }

    /**
     * FY-wise or calendar-year-wise revenue report. Deliberately its own
     * report engine, sharing only the FinancialYear date-bucketing helper
     * with the order-pipeline Reports module — no shared tables, no shared
     * queries (Section 9 of the CA module brief: the two must never
     * intersect).
     */
    public function reports(array $params): void
    {
        $mode = ($_GET['mode'] ?? 'fy') === 'calendar' ? 'calendar' : 'fy';
        $availableFy = CaRepository::availableFinancialYears();
        $availableCalendar = CaRepository::availableCalendarYears();

        $period = trim((string) ($_GET['period'] ?? ''));
        if ($period === '') {
            $period = $mode === 'fy'
                ? ($availableFy[0] ?? FinancialYear::current())
                : (string) ($availableCalendar[0] ?? date('Y'));
        }

        $report = CaRepository::revenueReport($mode, $period, 'ca_reports'); // D-379: rows and totals within the person's level

        // 90-item backlog item #13: the CA section had zero CSV export
        // anywhere — the CSV code that existed there was all for
        // IMPORTING a bank statement, not exporting a report. Same
        // format=csv convention as ReportController's reports, and the
        // exact same columns the table below shows, so it can never
        // disagree with what's on screen.
        if (($_GET['format'] ?? '') === 'csv') {
            ['headers' => $headers, 'rows' => $rows] = self::settlementRegisterCsvRows($report['rows']);
            Csv::stream("ca_inr_settlement_register_{$period}.csv", $headers, $rows);
        }

        View::render('ca/reports', [
            'mode' => $mode,
            'period' => $period,
            'availableFy' => $availableFy,
            'availableCalendar' => $availableCalendar,
            'report' => $report,
            'gstRefundsCredited' => \App\Repositories\GstRefundRepository::creditedBetween((string) $report['from'], (string) $report['to']),
            'usersById' => $this->usersById(),
            'gstin' => CompanySettingsRepository::get('gstin'),
            'lutNumber' => CompanySettingsRepository::get('lut_number'),
            'lutValidFy' => CompanySettingsRepository::get('lut_valid_fy'),
        ], 'layout/base');
    }

    /**
     * Zoho Books sync status page — config status, the "Sync Now" button,
     * and the independent zoho_sync_log history. Gated on ca_module_manage
     * (see public_html/index.php), a step up from ca_module_view, since
     * this exposes sync error detail and can call an external API.
     */
    public function zohoSync(array $params): void
    {
        $startDate = ZohoBooksService::syncStartDate();
        $log = ZohoSyncLogRepository::recent(100);
        // App redesign (5 Dec 2026, mockup a08): the one-line status — last run and the errors of the last 24 hours, from the log already read.
        $since = date('Y-m-d H:i:s', time() - 86400);
        $syncStatus = [
            'lastRun' => $log[0]['created_at'] ?? null,
            'errors24h' => count(array_filter($log, static fn (array $r): bool => $r['status'] === 'error' && (string) $r['created_at'] >= $since)),
        ];
        View::render('ca/zoho_sync', [
            'syncStatus' => $syncStatus,
            'isEnabled' => ZohoBooksService::isEnabled(),
            'startDate' => $startDate,
            'pendingCount' => count(array_filter(CaRepository::legsPendingZohoSync(), static fn (array $leg): bool => $startDate === null || substr((string) $leg['cleared_at'], 0, 10) >= $startDate))
                + count(array_filter(\App\Repositories\OrderLcDetailRepository::receiptsForZohoSync(), static fn (array $lc): bool => $lc['lc_zoho_synced_at'] === null && ($startDate === null || (string) $lc['lc_received_at'] >= $startDate))),
            'heldCount' => count(CaRepository::legsHeldInZoho()) + count(array_filter(\App\Repositories\OrderLcDetailRepository::receiptsForZohoSync(), static fn (array $lc): bool => $lc['lc_zoho_synced_at'] !== null)),
            'purchasesPendingCount' => count(\App\Repositories\ZohoPurchaseRepository::billsToSync($startDate)) + count(\App\Repositories\ZohoPurchaseRepository::paymentsToSync($startDate)) + count(\App\Repositories\ZohoPurchaseRepository::expensesToSync($startDate))
                + count(array_filter(\App\Repositories\ZohoPurchaseRepository::costEntriesToSync($startDate), static fn (array $c): bool => $c['zoho_expense_id'] === null)),
            'benefitsPendingCount' => count(array_filter(\App\Repositories\CaExportBenefitRepository::forZohoSync($startDate), static fn (array $b): bool => $b['zoho_journal_id'] === null)),
            // Owner decision 2 Nov 2026 (D-233): everything the next sync would send.
            'waiting' => \App\Services\ZohoPendingService::counts(null),
            'log' => $log,
            // Owner decision 2 Nov 2026 (D-239): this app's Zoho API calls today / this minute.
            'apiUsage' => \App\Services\ZohoApiBudget::usage(),
        ], 'layout/base');
    }

    /**
     * Owner decision 2026-10-29: the per-order "App vs Zoho" check — every
     * record of the order in the app beside what Zoho Books holds for it.
     * Reads only.
     */
    public function orderZohoCheck(array $params): void
    {
        $orderId = (int) $params['id'];
        $order = \App\Repositories\OrderRepository::find($orderId);
        if ($order === null || !\App\Services\OrderAccessService::currentUserMayOpenOrderId($orderId)) {
            http_response_code(404);
            echo 'Order not found.';
            return;
        }
        $result = null;
        $error = null;
        if (!ZohoBooksService::isEnabled()) {
            $error = 'Zoho Books is not enabled on this server, so there is nothing to compare with.';
        } else {
            try {
                $result = \App\Services\OrderZohoMatchService::check($orderId);
            } catch (\Throwable $e) {
                $error = 'Could not read Zoho Books: ' . $e->getMessage();
            }
        }
        View::render('ca/order_zoho_check', ['order' => $order, 'result' => $result, 'error' => $error, 'startDate' => ZohoBooksService::syncStartDate()], 'layout/base');
    }

    /**
     * D-257 Zoho: the "App vs Zoho" check of a Domestic Trade order, an
     * import or a merchant trade deal (reads only). The record's own
     * controller checks access first.
     */
    public static function divisionZohoCheck(string $kind, int $id, string $back, string $title, string $party): void
    {
        $result = null;
        $error = null;
        if (!ZohoBooksService::isEnabled()) {
            $error = 'Zoho Books is not enabled on this server, so there is nothing to compare with.';
        } else {
            try {
                $result = \App\Services\DivisionZohoSync::check($kind, $id);
            } catch (\Throwable $e) {
                $error = 'Could not read Zoho Books: ' . $e->getMessage();
            }
        }
        View::render('ca/division_zoho_check', ['back' => $back, 'title' => $title, 'party' => $party, 'result' => $result, 'error' => $error], 'layout/base');
    }

    /**
     * Owner 2 Nov 2026 (point 16): "Sync this order to Zoho now" — the same
     * pushes as Sync Now, limited to this order's records (same duplicate
     * guards; every record logged in the Zoho Sync Log).
     */
    public function syncOrderToZoho(array $params): void
    {
        $orderId = (int) $params['id'];
        $order = \App\Repositories\OrderRepository::find($orderId);
        if ($order === null || !\App\Services\OrderAccessService::currentUserMayOpenOrderId($orderId)) {
            http_response_code(404);
            echo 'Order not found.';
            return;
        }
        $back = "/orders/{$orderId}#order-financials";
        if (!ZohoBooksService::isEnabled()) {
            Flash::set('warning', 'Zoho is not connected — Settings → Zoho Books. Nothing was synced.');
            header("Location: {$back}");
            return;
        }
        $user = AuthService::currentUser();
        // QA batch 4, ZOH-20: a manual sync is never cut off halfway (between a Zoho write and the app marking it sent).
        ignore_user_abort(true);
        set_time_limit(0);
        $r = CaSyncService::runForOrder($orderId, (int) $user['id']);
        $rev = $r['revenue'];
        $pur = $r['purchases'];
        $ben = $r['benefits'];
        $sent = $rev['invoices'] + $rev['synced'] + $rev['applied'] + $pur['bills'] + $pur['payments'] + $pur['applied'] + $pur['expenses'] + $ben['journals'] + $ben['removed'];
        $failed = $rev['failed'] + $pur['failed'] + $ben['failed'];
        $summary = "{$rev['invoices']} invoice(s), {$rev['synced']} buyer payment(s) ({$rev['applied']} applied), {$pur['bills']} bill(s), {$pur['payments']} vendor payment(s) ({$pur['applied']} applied), {$pur['expenses']} expense(s) / cost(s), {$ben['journals']} export benefit journal(s)";
        if (!empty($r['stopped'])) {
            // Owner decision 2 Nov 2026 (D-239): stopped at once — the rest waits for the next sync.
            Flash::set('warning', "Order sync stopped: {$r['stopped']} Sent before it stopped: {$summary}.");
        } elseif ($failed > 0) {
            Flash::set('warning', "Order sync finished: {$summary} sent or updated; {$failed} failed — see the Zoho Sync Log.");
        } elseif ($sent > 0) {
            Flash::set('success', "Order sync finished: {$summary} sent or updated.");
        } else {
            Flash::set('success', 'Order sync ran — nothing on this order was waiting for Zoho Books.');
        }
        AuditLogRepository::log((int) $user['id'], 'CA_ZOHO_SYNC_RUN', 'orders', $orderId, null, null, "order {$orderId} only: {$summary}; {$failed} failed");
        header("Location: {$back}");
    }

    public function runZohoSync(array $params): void
    {
        $user = AuthService::currentUser();
        // QA batch 4, ZOH-20: a manual sync is never cut off halfway (between a Zoho write and the app marking it sent).
        ignore_user_abort(true);
        set_time_limit(0);
        $result = CaSyncService::runFullSync('manual', (int) $user['id']);
        $revenue = $result['revenue'];
        $expenses = $result['expenses'];
        $purchases = $result['purchases'];
        $benefits = $result['benefits'];
        $gstRefunds = $result['gst_refunds'];
        $payoutCosts = $result['payout_costs'] ?? ['journals' => 0, 'failed' => 0, 'skipped' => 0];
        $divisions = $result['divisions'] ?? ['sent' => 0, 'failed' => 0, 'skipped' => 0];
        $master = $result['master_data'] ?? ['clients' => 0, 'products' => 0, 'inactivated' => 0, 'failed' => 0];

        $done = ($master['clients'] + $master['products'] + $master['inactivated'] > 0 ? "{$master['clients']} client(s) and {$master['products']} product(s) sent or updated, {$master['inactivated']} marked inactive, " : '') . "{$revenue['invoices']} invoice(s) sent or updated, {$revenue['synced']} payment(s) pushed, {$revenue['applied']} payment(s) applied to invoices, "
            . "{$purchases['bills']} bill(s), {$purchases['payments']} vendor payment(s) ({$purchases['applied']} applied to bills) and {$purchases['expenses']} order expense(s) / cost(s) sent, {$benefits['journals']} export benefit journal(s) sent or updated, {$gstRefunds['journals']} GST refund journal(s) sent, {$payoutCosts['journals']} associate payout cost journal(s) sent or updated, {$expenses['imported']} expense(s) imported, {$expenses['updated']} updated and {$expenses['removed']} removed as in Zoho Books"
            . ($divisions['sent'] > 0 ? ", {$divisions['sent']} Domestic Trade / Import & Distribution / Merchant Trade record(s) sent" : '');
        $failed = $revenue['failed'] + $purchases['failed'] + $expenses['failed'] + $benefits['failed'] + $gstRefunds['failed'] + $payoutCosts['failed'] + $master['failed'] + $divisions['failed'];
        if (!empty($result['stopped'])) {
            // Owner decision 2 Nov 2026 (D-239): stopped at once — the rest waits for the next sync.
            Flash::set('warning', "Sync stopped: {$result['stopped']} Sent before it stopped: {$done}.");
        } elseif ($failed > 0) {
            Flash::set('warning', "Sync finished: {$done}, {$failed} failed — see the log below for details.");
        } elseif ($master['clients'] + $master['products'] + $master['inactivated'] > 0 || $revenue['synced'] > 0 || $revenue['invoices'] > 0 || $revenue['applied'] > 0 || $purchases['bills'] + $purchases['payments'] + $purchases['applied'] + $purchases['expenses'] > 0 || $benefits['journals'] + $benefits['removed'] + $gstRefunds['journals'] + $payoutCosts['journals'] > 0 || $expenses['imported'] + $expenses['updated'] + $expenses['removed'] > 0 || $divisions['sent'] > 0) {
            Flash::set('success', "Sync finished: {$done}.");
        } else {
            Flash::set('success', 'Sync ran — nothing was pending (or Zoho Books isn\'t configured yet). See the log below.');
        }
        // External QA report N-08: this action never reached the audit
        // log, so it never notified anyone either.
        AuditLogRepository::log((int) $user['id'], 'CA_ZOHO_SYNC_RUN', 'zoho_sync_log', null, null, null, "revenue: {$revenue['invoices']} invoices, {$revenue['synced']} synced, {$revenue['applied']} applied/{$revenue['failed']} failed, purchases: {$purchases['bills']} bills, {$purchases['payments']} payments, {$purchases['applied']} applied, {$purchases['expenses']} expenses/{$purchases['failed']} failed, benefits: {$benefits['journals']} journals, {$benefits['removed']} removed/{$benefits['failed']} failed, GST refunds: {$gstRefunds['journals']} journals/{$gstRefunds['failed']} failed, payout costs: {$payoutCosts['journals']} journals/{$payoutCosts['failed']} failed, expenses: {$expenses['imported']} imported, {$expenses['updated']} updated, {$expenses['removed']} removed/{$expenses['failed']} failed, divisions: {$divisions['sent']} sent/{$divisions['failed']} failed");
        header('Location: /ca/zoho-sync');
    }

    /**
     * Owner decision 2 Nov 2026 (D-238): "Re-push all" — every client and
     * product is sent to Zoho Books again at the next sync (or Sync now),
     * putting back anything edited directly in Books.
     */
    public function repushMasterData(array $params): void
    {
        $user = AuthService::currentUser();
        if (!\App\Services\ZohoMasterDataSync::clientsOn() && !\App\Services\ZohoMasterDataSync::productsOn()) {
            Flash::set('error', 'Client and product sync are both switched off (Settings → Zoho Books) — nothing to re-push.');
            header('Location: /ca/zoho-sync');
            return;
        }
        \App\Services\ZohoMasterDataSync::forgetHashes();
        AuditLogRepository::log((int) $user['id'], 'ZOHO_MASTER_DATA_REPUSH', 'zoho_sync_log', null, null, null, 'All clients and products queued to be sent to Zoho Books again', null);
        Flash::set('success', 'Every client and product will be sent to Zoho Books again at the next sync (hourly) — or press Sync now.');
        header('Location: /ca/zoho-sync');
    }

    /**
     * Expenses imported one-way from Zoho Books (Phase 4). No create/edit
     * path for the expense data itself here — only the local-only TDS
     * annotation, which never pushes back to Zoho.
     */
    public function expenses(array $params): void
    {
        $user = AuthService::currentUser();
        $roleId = $user['role_id'] !== null ? (int) $user['role_id'] : null;

        $expenses = CaExpenseRepository::all();

        // 90-item backlog item #13: same CSV-export convention as reports()
        // above — columns match ca/expenses.php's table exactly.
        if (($_GET['format'] ?? '') === 'csv') {
            ['headers' => $headers, 'rows' => $rows] = self::expensesCsvRows($expenses);
            Csv::stream('ca_expenses.csv', $headers, $rows);
        }

        View::render('ca/expenses', [
            'expenses' => $expenses,
            'usersById' => $this->usersById(),
            'canEditTds' => PermissionService::can((int) $user['id'], $roleId, 'inr_actual_edit'),
            'canOverrideFyLock' => CaFyLockGuard::canOverride((int) $user['id'], $roleId),
        ], 'layout/base');
    }

    /** TDS Payable Summary — closes a real gap: the per-expense TDS flag existed but was never rolled up for compliance filing. */
    public function tdsSummary(array $params): void
    {
        View::render('ca/tds_summary', [
            'rows' => CaExpenseRepository::tdsSummary(),
        ], 'layout/base');
    }

    public function setExpenseTds(array $params): void
    {
        $id = (int) $params['id'];
        $user = AuthService::currentUser();

        $roleId = $user['role_id'] !== null ? (int) $user['role_id'] : null;
        $expense = CaExpenseRepository::find($id);
        if ($expense === null) {
            Flash::set('error', 'That expense was not found — it may have been removed already. Nothing was changed.');
            header('Location: /ca/expenses');
            return;
        }
        if (!CaFyLockGuard::allow($expense['expense_date'], (int) $user['id'], $roleId, 'ca_expenses', $id, 'tds')) {
            header('Location: /ca/expenses');
            return;
        }

        $isTdsApplicable = !empty($_POST['is_tds_applicable']);
        $tdsAmount = $isTdsApplicable && trim((string) ($_POST['tds_amount'] ?? '')) !== ''
            ? (float) $_POST['tds_amount']
            : null;

        CaExpenseRepository::setTds($id, $isTdsApplicable, $tdsAmount, (int) $user['id']);
        Flash::set('success', 'Expense TDS details updated.');
        header('Location: /ca/expenses');
    }

    /**
     * Point 2 follow-up — links (or, given a blank reference, unlinks) an
     * imported expense to the specific order it was actually incurred
     * for (e.g. ECGC insurance or a third-party inspection fee paid for
     * one shipment). Zoho Books has no concept of this app's order IDs,
     * so this is always a manual, local-only step — never pushed back to
     * Zoho, exactly like recordExportBenefit()'s order-reference lookup.
     */
    public function linkExpenseToOrder(array $params): void
    {
        $id = (int) $params['id'];
        $user = AuthService::currentUser();

        $expense = CaExpenseRepository::find($id);
        if (!$expense) {
            Flash::set('error', 'Expense not found.');
            header('Location: /ca/expenses');
            return;
        }

        $orderRef = trim((string) ($_POST['order_reference'] ?? ''));
        $orderId = null;
        if ($orderRef !== '') {
            $orderId = OrderRepository::findIdByReference($orderRef);
            if ($orderId === null) {
                Flash::set('error', "No order found with reference \"{$orderRef}\" — the expense was not linked. Leave the field blank to unlink.");
                header('Location: /ca/expenses');
                return;
            }
        }

        CaExpenseRepository::linkToOrder($id, $orderId);
        AuditLogRepository::log(
            (int) $user['id'],
            $orderId !== null ? 'CA_EXPENSE_LINKED_TO_ORDER' : 'CA_EXPENSE_UNLINKED_FROM_ORDER',
            'ca_expenses',
            $id,
            'order_id',
            $expense['order_id'] !== null ? (string) $expense['order_id'] : null,
            $orderId !== null ? (string) $orderId : null
        );
        Flash::set('success', $orderId !== null ? "Expense linked to {$orderRef}." : 'Expense unlinked from its order.');
        header('Location: /ca/expenses');
    }

    /**
     * Point 2 follow-up — the one switch that controls whether this
     * order's linked government export benefits/expenses can ever be
     * assembled into a document at all, even an internal-only one. Off
     * by default for every order; gated on ca_internal_doc_manage (NOT
     * ca_module_view/inr_actual_edit) — Admin/MD/ED and Super Admin only,
     * unless explicitly granted to someone else via Roles & Permissions.
     * The document itself, once generated, can never reach a client —
     * see DocumentGenerationService::generateCaInternalAnnexure()'s
     * docblock for the structural (not just permission-based) reason why.
     */
    public function toggleInternalDoc(array $params): void
    {
        $orderId = (int) $params['id'];
        $user = AuthService::currentUser();

        $order = OrderRepository::find($orderId);
        if (!$order) {
            Flash::set('error', 'Order not found.');
            header('Location: /orders');
            return;
        }

        $enabled = !empty($_POST['enabled']);
        OrderRepository::setCaInternalDocEnabled($orderId, $enabled);

        AuditLogRepository::log(
            (int) $user['id'],
            $enabled ? 'CA_INTERNAL_DOC_ENABLED' : 'CA_INTERNAL_DOC_DISABLED',
            'orders',
            $orderId,
            'ca_internal_doc_enabled',
            (string) (int) !empty($order['ca_internal_doc_enabled']),
            (string) (int) $enabled
        );

        Flash::set('success', $enabled
            ? 'Internal CA financial annexure enabled for this order — it can now be generated below.'
            : 'Internal CA financial annexure disabled for this order.');
        header("Location: /orders/{$orderId}");
    }

    /**
     * Generates (or regenerates) the internal-only CA Financial Annexure
     * for one order. Owner request 2026-10-27: CAFIN can be generated at
     * any stage, whatever toggleInternalDoc() last set. Same permission as
     * the toggle; downloading it needs view_cafin (see DocumentController::
     * download()'s CAFIN-specific check), and it never reaches the client.
     */
    public function generateInternalDoc(array $params): void
    {
        $orderId = (int) $params['id'];
        $user = AuthService::currentUser();

        $order = OrderRepository::find($orderId);
        if (!$order) {
            Flash::set('error', 'Order not found.');
            header('Location: /orders');
            return;
        }
        $result = \App\Services\DocumentGenerationService::generateCaInternalAnnexure($orderId, (int) $user['id']);

        AuditLogRepository::log(
            (int) $user['id'],
            'CA_INTERNAL_DOC_GENERATED',
            'orders',
            $orderId,
            'document_reference',
            null,
            $result['document_reference']
        );

        Flash::set('success', "Internal CA financial annexure generated: {$result['document_reference']}.");
        header("Location: /orders/{$orderId}#order-cafin");
    }

    /**
     * CA / Accounting module (Phase 8) — government export benefit/
     * incentive claims (RODTEP + whatever else Admin adds to
     * dropdown_options('export_benefit_scheme')). Unlike ca_expenses this
     * is money owed TO the company, entered locally since there's no Zoho
     * Books import for it.
     */
    public function exportBenefits(array $params): void
    {
        $user = AuthService::currentUser();
        $roleId = $user['role_id'] !== null ? (int) $user['role_id'] : null;

        $benefits = CaExportBenefitRepository::all();
        $totalClaimed = CaExportBenefitRepository::totalClaimed();
        $totalReceived = CaExportBenefitRepository::totalReceived();
        // D-379: below All, only the claims of orders in the person's CA reports level (company-level claims with no order: All only),
        // and the totals over those claims.
        $caLevel = \App\Services\ReportAccess::level('ca_reports');
        if ($caLevel === \App\Services\ReportAccess::OWN || $caLevel === \App\Services\ReportAccess::DEPARTMENT) {
            $benefits = \App\Services\ReportAccess::visibleRows('ca_reports', $benefits);
            $totalClaimed = array_sum(array_map(static fn (array $b): float => (float) ($b['claimed_amount'] ?? 0), $benefits));
            $totalReceived = array_sum(array_map(static fn (array $b): float => (float) ($b['received_amount'] ?? 0), $benefits));
        }

        // 90-item backlog item #13: same CSV-export convention as reports()
        // above — columns match ca/export_benefits.php's table exactly.
        if (($_GET['format'] ?? '') === 'csv') {
            ['headers' => $headers, 'rows' => $rows] = self::exportBenefitsCsvRows($benefits);
            Csv::stream('ca_export_benefits.csv', $headers, $rows);
        }

        View::render('ca/export_benefits', [
            'benefits' => $benefits,
            'schemeOptions' => LookupRepository::dropdownOptions('export_benefit_scheme'),
            'totalClaimed' => $totalClaimed,
            'totalReceived' => $totalReceived,
            'canOverrideFyLock' => CaFyLockGuard::canOverride((int) $user['id'], $roleId),
        ], 'layout/base');
    }

    public function recordExportBenefit(array $params): void
    {
        $user = AuthService::currentUser();

        $schemeName = trim((string) ($_POST['scheme_name'] ?? ''));
        $validSchemes = array_column(LookupRepository::dropdownOptions('export_benefit_scheme'), 'option_value');
        if (!in_array($schemeName, $validSchemes, true)) {
            Flash::set('error', 'Choose a valid scheme.');
            header('Location: /ca/export-benefits');
            return;
        }

        $claimedAmount = trim((string) ($_POST['claimed_amount'] ?? ''));
        if ($claimedAmount === '' || !is_numeric($claimedAmount) || (float) $claimedAmount <= 0) {
            Flash::set('error', 'Enter a valid claimed amount.');
            header('Location: /ca/export-benefits');
            return;
        }

        $claimedAt = trim((string) ($_POST['claimed_at'] ?? ''));
        if ($claimedAt === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $claimedAt)) {
            Flash::set('error', 'Enter a valid claim date.');
            header('Location: /ca/export-benefits');
            return;
        }

        $roleId = $user['role_id'] !== null ? (int) $user['role_id'] : null;
        if (!CaFyLockGuard::allow($claimedAt, (int) $user['id'], $roleId, 'ca_export_benefits', 0, 'record')) {
            header('Location: /ca/export-benefits');
            return;
        }

        $orderId = null;
        $orderRef = trim((string) ($_POST['order_reference'] ?? ''));
        if ($orderRef !== '') {
            $orderId = OrderRepository::findIdByReference($orderRef);
            if ($orderId === null) {
                Flash::set('error', "No order found with reference \"{$orderRef}\" — the claim was not recorded. Leave the field blank if this benefit isn't tied to one order.");
                header('Location: /ca/export-benefits');
                return;
            }
        }

        $referenceNumber = trim((string) ($_POST['reference_number'] ?? '')) ?: null;
        $notes = trim((string) ($_POST['notes'] ?? '')) ?: null;
        // QA batch 4, MON-5 (owner double-confirmed 5 Nov 2026): an export benefit (RoDTEP, drawback, …) is credited in rupees.
        $currencyCode = 'INR';

        $id = CaExportBenefitRepository::record($orderId, $schemeName, $referenceNumber, (float) $claimedAmount, $claimedAt, $currencyCode, $notes, (int) $user['id']);
        AuditLogRepository::log((int) $user['id'], 'CA_EXPORT_BENEFIT_RECORDED', 'ca_export_benefits', $id, null, null, $schemeName);
        Flash::set('success', "{$schemeName} claim recorded.");
        header('Location: /ca/export-benefits');
    }

    public function markExportBenefitReceived(array $params): void
    {
        $id = (int) $params['id'];
        $user = AuthService::currentUser();
        $roleId = $user['role_id'] !== null ? (int) $user['role_id'] : null;

        $benefit = CaExportBenefitRepository::find($id);
        if (!$benefit) {
            http_response_code(404);
            echo 'Claim not found.';
            return;
        }

        $receivedAmount = trim((string) ($_POST['received_amount'] ?? ''));
        if ($receivedAmount === '' || !is_numeric($receivedAmount) || (float) $receivedAmount < 0) {
            Flash::set('error', 'Enter a valid received amount.');
            header('Location: /ca/export-benefits');
            return;
        }
        $receivedAt = trim((string) ($_POST['received_at'] ?? ''));
        if ($receivedAt === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $receivedAt)) {
            Flash::set('error', 'Enter a valid received date.');
            header('Location: /ca/export-benefits');
            return;
        }

        $receivedReference = trim((string) ($_POST['received_reference'] ?? ''));
        if ($error = \App\Helpers\FieldValidator::bankReference($receivedReference, 'How it was credited (bank UTR / e-scrip no.)')) {
            Flash::set('error', $error);
            header('Location: /ca/export-benefits');
            return;
        }

        if (!CaFyLockGuard::allow($receivedAt, (int) $user['id'], $roleId, 'ca_export_benefits', $id, 'mark_received')) {
            header('Location: /ca/export-benefits');
            return;
        }

        CaExportBenefitRepository::markReceived($id, (float) $receivedAmount, $receivedAt, $receivedReference);
        AuditLogRepository::log((int) $user['id'], 'CA_EXPORT_BENEFIT_RECEIVED', 'ca_export_benefits', $id, 'received_amount', null, $receivedAmount);
        Flash::set('success', 'Marked as received.');
        header('Location: /ca/export-benefits');
    }

    /**
     * Bank statement lines (Phase 5) — upload a CSV export, then match each
     * line to a revenue leg or an expense. The two pickers only ever list
     * items not already matched to some other line, so the same revenue
     * leg/expense can't accidentally be double-matched.
     */
    public function bankStatement(array $params): void
    {
        $user = AuthService::currentUser();
        $roleId = $user['role_id'] !== null ? (int) $user['role_id'] : null;
        $canOverride = CaFyLockGuard::canOverride((int) $user['id'], $roleId);

        $matchedRevenueKeys = CaBankStatementRepository::matchedRevenueKeys();
        $matchedExpenseIds = CaBankStatementRepository::matchedExpenseIds();

        // Phase 6: a leg/expense whose own date falls in a locked financial
        // year is left off the matching pickers entirely — matching it now
        // would be a new entry against a year the CA has already closed,
        // exactly the kind of backdated change the lock exists to prevent.
        // Phase 7: unless the viewer holds ca_fy_lock_override, in which
        // case they can still see (and, on submit, log an override for)
        // a locked-FY item.
        $unmatchedRevenueLegs = array_values(array_filter(
            CaRepository::legsWithInrActualUnmatched($matchedRevenueKeys),
            static fn(array $leg): bool => $canOverride || CaFyLockRepository::lockMessageForDate($leg['cleared_at']) === null
        ));
        $unmatchedExpenses = array_values(array_filter(
            CaExpenseRepository::all(),
            static fn(array $e): bool => !in_array((int) $e['id'], $matchedExpenseIds, true)
                && ($canOverride || CaFyLockRepository::lockMessageForDate($e['expense_date']) === null)
        ));

        View::render('ca/bank_statement', [
            'lines' => CaBankStatementRepository::all(),
            'unmatchedRevenueLegs' => $unmatchedRevenueLegs,
            'unmatchedExpenses' => $unmatchedExpenses,
            'canOverrideFyLock' => $canOverride,
        ], 'layout/base');
    }

    public function uploadBankStatement(array $params): void
    {
        $user = AuthService::currentUser();
        if (empty($_FILES['statement']) || $_FILES['statement']['error'] !== UPLOAD_ERR_OK) {
            Flash::set('error', \App\Services\FileUploadService::missingFileMessage('statement')); // QA R11-N13: Node's wording for a file under another field
            header('Location: /ca/bank-statement');
            return;
        }
        $extension = strtolower((string) pathinfo($_FILES['statement']['name'], PATHINFO_EXTENSION));
        if ($extension !== 'csv') {
            Flash::set('error', 'Only .csv files are supported — export your bank statement as CSV first.');
            header('Location: /ca/bank-statement');
            return;
        }

        try {
            $parsed = BankStatementCsvParser::parse($_FILES['statement']['tmp_name']);
        } catch (\RuntimeException $e) {
            Flash::set('error', 'Could not read the file: ' . Flash::describeException($e, 'read failed — check the server error log.'));
            header('Location: /ca/bank-statement');
            return;
        }

        $imported = 0;
        $duplicates = 0;
        foreach ($parsed['rows'] as $row) {
            $hash = hash('sha256', implode('|', [$row['date'], (string) $row['description'], (string) $row['reference'], (string) $row['credit'], (string) $row['debit']]));
            $inserted = CaBankStatementRepository::insertLine($hash, $row['date'], $row['description'], $row['reference'], $row['credit'], $row['debit'], (int) $user['id']);
            if ($inserted) {
                $imported++;
            } else {
                $duplicates++;
            }
        }

        // External QA report N-08: this action never reached the audit
        // log, so it never notified anyone either.
        AuditLogRepository::log((int) $user['id'], 'CA_BANK_STATEMENT_UPLOADED', 'ca_bank_statement_lines', null, null, null, "imported: {$imported}, duplicates: {$duplicates}, skipped: {$parsed['skipped']}");
        Flash::set('success', "Imported {$imported} line(s). {$duplicates} already-imported duplicate(s) skipped, {$parsed['skipped']} unparseable row(s) skipped.");
        header('Location: /ca/bank-statement');
    }

    public function matchBankLineToRevenue(array $params): void
    {
        $lineId = (int) $params['id'];
        $user = AuthService::currentUser();
        $orderId = (int) ($_POST['order_id'] ?? 0);
        $leg = (string) ($_POST['leg'] ?? '');
        if ($orderId <= 0 || !in_array($leg, ['advance', 'balance', 'freight', 'lc'], true)) {
            Flash::set('error', 'Choose a revenue leg to match.');
            header('Location: /ca/bank-statement');
            return;
        }
        // QA ACC-5: the bank line must exist, and the order must exist and be one of the user's divisions.
        if (\App\Helpers\RecordCheck::missing('ca_bank_statement_lines', $lineId, '/ca/bank-statement', 'bank line')) {
            return;
        }
        if (OrderRepository::find($orderId) === null || !\App\Services\DivisionService::allowsOrderId($orderId)) {
            Flash::set('error', 'That order was not found.');
            header('Location: /ca/bank-statement');
            return;
        }

        $roleId = $user['role_id'] !== null ? (int) $user['role_id'] : null;
        $ops = OrderPaymentStatusRepository::find($orderId) ?? [];
        $clearedAt = $leg === 'lc' ? (\App\Repositories\OrderLcDetailRepository::find($orderId)['lc_received_at'] ?? null) : ($ops[$leg . '_cleared_at'] ?? null);
        if (!CaFyLockGuard::allow($clearedAt, (int) $user['id'], $roleId, 'order_payment_status', $orderId, "{$leg}_bank_match")) {
            header('Location: /ca/bank-statement');
            return;
        }

        CaBankStatementRepository::matchToRevenue($lineId, $orderId, $leg, (int) $user['id']);
        Flash::set('success', 'Bank line matched to the settlement leg.');
        header('Location: /ca/bank-statement');
    }

    public function matchBankLineToExpense(array $params): void
    {
        $lineId = (int) $params['id'];
        $user = AuthService::currentUser();
        $expenseId = (int) ($_POST['expense_id'] ?? 0);
        if (\App\Helpers\RecordCheck::missing('ca_bank_statement_lines', $lineId, '/ca/bank-statement', 'bank line')) {
            return;
        }
        if ($expenseId <= 0) {
            Flash::set('error', 'Choose an expense to match.');
            header('Location: /ca/bank-statement');
            return;
        }

        $roleId = $user['role_id'] !== null ? (int) $user['role_id'] : null;
        $expense = CaExpenseRepository::find($expenseId);
        if (!CaFyLockGuard::allow($expense !== null ? $expense['expense_date'] : null, (int) $user['id'], $roleId, 'ca_expenses', $expenseId, 'bank_match')) {
            header('Location: /ca/bank-statement');
            return;
        }

        CaBankStatementRepository::matchToExpense($lineId, $expenseId, (int) $user['id']);
        Flash::set('success', 'Bank line matched to the expense.');
        header('Location: /ca/bank-statement');
    }

    public function unmatchBankLine(array $params): void
    {
        $lineId = (int) $params['id'];
        $user = AuthService::currentUser();
        $roleId = $user['role_id'] !== null ? (int) $user['role_id'] : null;
        $line = CaBankStatementRepository::find($lineId);
        if ($line === null) {
            Flash::set('error', 'That bank line was not found — it may have been removed already. Nothing was changed.');
            header('Location: /ca/bank-statement');
            return;
        }
        $allowed = true;
        if ($line['matched_order_id'] !== null && $line['matched_leg'] !== null) {
            $ops = OrderPaymentStatusRepository::find((int) $line['matched_order_id']) ?? [];
            $matchedDate = $line['matched_leg'] === 'lc' ? (\App\Repositories\OrderLcDetailRepository::find((int) $line['matched_order_id'])['lc_received_at'] ?? null) : ($ops[$line['matched_leg'] . '_cleared_at'] ?? null);
            $allowed = CaFyLockGuard::allow($matchedDate, (int) $user['id'], $roleId, 'order_payment_status', (int) $line['matched_order_id'], "{$line['matched_leg']}_bank_unmatch");
        } elseif ($line['matched_expense_id'] !== null) {
            $expense = CaExpenseRepository::find((int) $line['matched_expense_id']);
            $allowed = CaFyLockGuard::allow($expense !== null ? $expense['expense_date'] : null, (int) $user['id'], $roleId, 'ca_expenses', (int) $line['matched_expense_id'], 'bank_unmatch');
        }
        if (!$allowed) {
            header('Location: /ca/bank-statement');
            return;
        }

        CaBankStatementRepository::unmatch($lineId);
        Flash::set('success', 'Match removed.');
        header('Location: /ca/bank-statement');
    }

    /**
     * All-time reconciliation summary: bank statement totals vs. recorded
     * revenue/expense totals, plus what's still unmatched on each side.
     * Deliberately all-time rather than period-filtered for now — see
     * ca-05-bank-reconciliation.md.
     */
    public function reconciliation(array $params): void
    {
        $bankTotals = CaBankStatementRepository::totals();
        $matchedRevenueKeys = CaBankStatementRepository::matchedRevenueKeys();
        $matchedExpenseIds = CaBankStatementRepository::matchedExpenseIds();

        View::render('ca/reconciliation', [
            'bankTotals' => $bankTotals,
            'totalRevenue' => CaRepository::totalInrActualAll(),
            'totalExpenses' => CaExpenseRepository::totalAll(),
            'unmatchedRevenueLegs' => CaRepository::legsWithInrActualUnmatched($matchedRevenueKeys),
            'unmatchedExpenses' => array_values(array_filter(
                CaExpenseRepository::all(),
                static fn(array $e): bool => !in_array((int) $e['id'], $matchedExpenseIds, true)
            )),
            'unmatchedBankLines' => array_values(array_filter(
                CaBankStatementRepository::all(),
                static fn(array $l): bool => $l['matched_order_id'] === null && $l['matched_expense_id'] === null
            )),
        ], 'layout/base');
    }

    /**
     * Year-end financial year lock (Phase 6) — gated on ca_module_manage,
     * the same admin tier as the Zoho Books sync page, since locking a year
     * is an administrative action with a wider blast radius than routine
     * CA data entry.
     */
    public function fyLocks(array $params): void
    {
        $years = array_values(array_unique(array_merge(
            CaRepository::availableFinancialYears(),
            CaExpenseRepository::availableFinancialYears(),
            [FinancialYear::current()]
        )));
        rsort($years);

        $lockedYears = CaFyLockRepository::lockedYears();

        // FY-Close Readiness (closes a real gap: locking previously showed
        // nothing about whether a year was actually ready to close) — only
        // computed for still-open years, since a locked year's readiness is
        // moot.
        $readinessByYear = [];
        foreach ($years as $fy) {
            if (!in_array($fy, $lockedYears, true)) {
                $readinessByYear[$fy] = CaRepository::fyReadiness($fy);
            }
        }

        View::render('ca/fy_locks', [
            'years' => $years,
            'lockedYears' => $lockedYears,
            'readinessByYear' => $readinessByYear,
            'history' => CaFyLockRepository::history(),
            'recentOverrides' => AuditLogRepository::search(actionType: 'CA_FY_LOCK_OVERRIDDEN', limit: 20),
            'usersById' => $this->usersById(),
        ], 'layout/base');
    }

    public function lockFinancialYear(array $params): void
    {
        $user = AuthService::currentUser();
        $fy = trim((string) ($_POST['financial_year'] ?? ''));
        if (!preg_match('/^\d{4}-\d{2}$/', $fy)) {
            Flash::set('error', 'Choose a valid financial year to lock.');
            header('Location: /ca/fy-locks');
            return;
        }
        if (CaFyLockRepository::isLocked($fy)) {
            Flash::set('error', "FY {$fy} is already locked.");
            header('Location: /ca/fy-locks');
            return;
        }
        CaFyLockRepository::lock($fy, (int) $user['id']);
        // External QA report N-08: this action never reached the audit
        // log, so it never notified anyone either.
        AuditLogRepository::log((int) $user['id'], 'CA_FINANCIAL_YEAR_LOCKED', 'ca_fy_locks', null, 'financial_year', null, $fy);
        Flash::set('success', "FY {$fy} locked. No CA data entry against that year will be accepted until it's reopened.");
        header('Location: /ca/fy-locks');
    }

    public function unlockFinancialYear(array $params): void
    {
        $user = AuthService::currentUser();
        $fy = trim((string) ($_POST['financial_year'] ?? ''));
        $reason = trim((string) ($_POST['unlock_reason'] ?? ''));
        if (!preg_match('/^\d{4}-\d{2}$/', $fy) || $reason === '') {
            Flash::set('error', 'Enter a reason for reopening this financial year.');
            header('Location: /ca/fy-locks');
            return;
        }
        if (!CaFyLockRepository::isLocked($fy)) {
            Flash::set('error', "FY {$fy} isn't currently locked.");
            header('Location: /ca/fy-locks');
            return;
        }
        CaFyLockRepository::unlock($fy, (int) $user['id'], $reason);
        // External QA report N-08: this action never reached the audit
        // log, so it never notified anyone either.
        AuditLogRepository::log((int) $user['id'], 'CA_FINANCIAL_YEAR_UNLOCKED', 'ca_fy_locks', null, 'financial_year', $fy, null, $reason);
        Flash::set('success', "FY {$fy} reopened for CA data entry.");
        header('Location: /ca/fy-locks');
    }
}
