<?php
use App\Helpers\Csrf;
use App\Repositories\IncentiveRepository;
use App\Services\IncentiveService;

$__staff = 0.0;
$__assocInr = 0.0;
$__assocFc = [];
$__dueIds = [];
foreach ($rows as $r) {
    if ($r['payee_kind'] === 'staff') {
        $__staff += (float) $r['amount_inr'];
    } else {
        $__assocInr += (float) $r['amount_inr'];
        if ($r['currency_code'] !== null && $r['currency_code'] !== 'INR') {
            $__assocFc[$r['currency_code']] = ($__assocFc[$r['currency_code']] ?? 0) + (float) $r['amount_fc'];
        }
    }
    if ($r['status'] === 'due') {
        $__dueIds[] = (int) $r['id'];
    }
}
$__assocDue = array_values(array_filter($rows, static fn (array $r): bool => $r['payee_kind'] !== 'staff' && $r['status'] === 'due'));
$__assocPaid = array_values(array_filter($rows, static fn (array $r): bool => $r['payee_kind'] !== 'staff' && $r['status'] !== 'due'));
$__staffRows = array_values(array_filter($rows, static fn (array $r): bool => $r['payee_kind'] === 'staff'));
$__tdsS = \App\Services\AssociateTds::settings();
$__inr = static fn ($v, int $d = 2): string => '&#8377;' . \App\Helpers\MoneyFormat::indian((float) $v, $d);
// One cell per thing (whole-app redesign bug fix, 5 Dec 2026): Status holds only the badge; the paid date, the amount
// paid and the TDS go in their own "Paid on · amount paid · TDS" column (they used to sit in the Status cell, leaving
// that column empty for paid rows).
$__person = static function (array $r): string {
    $s = htmlspecialchars((string) ($r['user_name'] ?? $r['associate_name']));
    if ($r['payee_kind'] === 'associate') {
        $s .= '<span class="cell-sub">' . htmlspecialchars($r['based_in'] === 'india' ? 'India' : ((string) ($r['country'] ?: 'abroad'))) . '</span>';
    }
    return $s;
};
$__amount = static fn (array $r): string => $__inr($r['amount_inr'])
    . ($r['payee_kind'] === 'associate' && $r['currency_code'] !== null && $r['currency_code'] !== 'INR' ? '<span class="cell-sub">' . htmlspecialchars((string) $r['currency_code']) . ' ' . number_format((float) $r['amount_fc'], 2) . ' (order currency)</span>' : '');
$__status = static fn (array $r): string => $r['status'] === 'paid' ? '<span class="badge badge-success">Paid</span>' : '<span class="badge badge-warning">Due</span>';
$__paidCell = static function (array $r) use ($__inr): string {
    if ($r['status'] !== 'paid') {
        return '<span class="muted">—</span>';
    }
    $s = '<span data-paid-details>' . htmlspecialchars(\App\Helpers\Dates::short((string) $r['paid_on'])) . ' · ' . $__inr($r['paid_inr'])
        . ($r['tds_inr'] !== null ? ' · TDS ' . $__inr($r['tds_inr']) : '') . '</span>';
    if ($r['payee_kind'] === 'associate' && !empty($r['tds_reason'])) {
        $s .= '<span class="cell-sub">TDS: ' . htmlspecialchars((string) $r['tds_reason']) . '</span>';
    }
    return $s;
};
$__markPaid = static function (array $r) use ($tdsCalc, $month): void {
    $__t = $tdsCalc[(int) $r['id']] ?? null;
    ?>
          <details class="row-mark-paid">
            <summary class="btn-sm">Mark paid…</summary>
            <form method="post" action="/incentives/payouts/<?= (int) $r['id'] ?>/paid"<?= $__t !== null && $__t['abroad'] ? ' enctype="multipart/form-data"' : '' ?>>
              <?= Csrf::field() ?>
              <input type="hidden" name="month" value="<?= htmlspecialchars($month) ?>">
              <?php if ($__t !== null): ?>
                <p class="small" data-associate-tds style="margin:0 0 4px">Gross &#8377;<?= \App\Helpers\MoneyFormat::indian($__t['gross'], 2) ?> &middot; TDS &#8377;<?= \App\Helpers\MoneyFormat::indian($__t['tds'], 2) ?> <span class="muted">(<?= htmlspecialchars($__t['reason']) ?>)</span> &middot; <strong>Net to pay &#8377;<?= \App\Helpers\MoneyFormat::indian($__t['net'], 2) ?></strong></p>
                <?php if ($__t['abroad'] && ($__t['missing_foreign'] !== [] || $__t['missing_payout'] !== [])): ?>
                  <p class="small" style="margin:0 0 4px;color:#9a3412">Before paying: <?= htmlspecialchars(implode(', ', array_merge($__t['missing_foreign'], $__t['missing_payout']))) ?> must be on file.<?= $__t['missing_foreign'] !== [] ? ' Accept the TRC / Form 10F / no-PE on the associate\'s Documents tab first.' : '' ?></p>
                <?php endif; ?>
              <?php endif; ?>
              <div style="display:flex;flex-wrap:wrap;gap:6px;align-items:flex-start">
                <input type="date" name="paid_on" required min="<?= \App\Services\IncentiveService::earliestPaidOn((string) $r['incentive_month']) ?>" max="<?= date('Y-m-d') ?>" value="<?= date('Y-m-d') ?>" aria-label="Paid on" title="Paid on" style="width:10.5em;max-width:100%">
                <input type="number" name="paid_inr" required min="<?= $__t !== null ? '0' : '0.01' ?>" max="<?= number_format((float) $r['amount_inr'], 2, '.', '') ?>" step="0.01" value="<?= number_format($__t !== null ? $__t['net'] : (float) $r['amount_inr'], 2, '.', '') ?>" aria-label="Amount paid (₹)" title="<?= $__t !== null ? 'Net amount paid (₹) — the commission less TDS' : 'Amount paid (₹)' ?>" style="width:8.5em;max-width:100%" placeholder="e.g. 25000.00">
                <input type="number" name="tds_inr" min="0" step="0.01" placeholder="TDS ₹" aria-label="TDS (₹)" title="TDS (₹)<?= $__t !== null ? ' — worked out by the app; change it only with a reason' : ', if any' ?>" style="width:7em;max-width:100%"<?= $__t !== null ? ' value="' . number_format($__t['tds'], 2, '.', '') . '"' : '' ?> data-not-more-than="[name=paid_inr]" data-not-more-than-message="TDS cannot be more than the amount paid.">
                <?php if ($__t !== null): ?>
                  <input type="text" name="tds_override_reason" minlength="10" maxlength="255" placeholder="Only if you change the TDS: why (e.g. CA advice)" aria-label="Reason for a different TDS" title="Needed only when the TDS differs from the amount worked out" style="width:16em;max-width:100%">
                  <?php if ($__t['abroad']): ?>
                    <label class="small">Form 15CA <input type="file" name="form_15ca_file" accept=".pdf,.jpg,.jpeg,.png"></label>
                    <?php if (\App\Services\AssociateTds::settings()['cb_required']): ?><label class="small">Form 15CB <input type="file" name="form_15cb_file" accept=".pdf,.jpg,.jpeg,.png"></label><?php endif; ?>
                  <?php endif; ?>
                <?php endif; ?>
                <?php if ($r['payee_kind'] === 'associate'): // D-264: what the payment cost — never deducted from the commission. D-469: abroad too, the fixed rupees are sent. ?>
                  <input type="number" name="bank_charges_inr" min="0" step="0.01" placeholder="<?= $r['based_in'] !== 'india' ? 'Our + intermediary charges ₹' : 'Our bank charges ₹' ?>" aria-label="Bank charges (₹)" title="Paid by NexaCrest — not deducted from the commission" style="width:11em;max-width:100%">
                <?php endif; ?>
                <select name="paid_via" required aria-label="Paid via" title="Paid via"><option value="">Paid via…</option><?php foreach (IncentiveRepository::PAID_VIA as $__k => $__v): ?><option value="<?= $__k ?>"><?= htmlspecialchars(ucfirst($__v)) ?></option><?php endforeach; ?></select>
                <input type="text" name="paid_reference" required minlength="4" maxlength="100" pattern="[A-Za-z0-9][A-Za-z0-9 .\/_#:\(\)\-]*" placeholder="Payroll Nov-2026 / UTR / cheque no." aria-label="Payment reference" title="Payment reference: payroll month, UTR or cheque no." style="width:13em;max-width:100%">
                <button type="submit" class="btn-sm" name="return_tab" value="<?= $r['payee_kind'] === 'staff' ? 'payouts-staff' : 'payouts-associates' ?>">Mark paid</button>
              </div>
            </form>
          </details>
<?php
};
?>
<div class="card">
  <h1>Payouts</h1>
  <p class="muted">Commission and incentives of the <?= htmlspecialchars(IncentiveService::monthLabel($month)) ?> payout run — mark each one paid once the money has gone.</p>
  <p class="related-pages">Related pages: <a href="/associates/ladder#payout-run">Commission settings →</a> <a href="/settings/associate-tds">Associate TDS →</a> <a href="/associates/tds">TDS register →</a></p>
  <details class="how-it-works"><summary>How it works</summary>
    <p>Pay these in the <?= htmlspecialchars(IncentiveService::monthLabel($month)) ?> payout run (<?= htmlspecialchars(\App\Services\AssociateCommission::runLabel()) ?>; staff with the salary, associates against their invoice on or after their due date), then mark them paid. Each order's incentive then goes to Zoho Books as Commission Expense.</p>
    <p>Staff incentives go through payroll (salary TDS). For associates the app works out the TDS (section <?= htmlspecialchars($__tdsS['section']) ?> at <?= htmlspecialchars(\App\Services\AssociateTds::pct($__tdsS['rate'])) ?> once the financial year passes &#8377;<?= \App\Helpers\MoneyFormat::indian($__tdsS['threshold'], 0) ?>) — pay the net amount and deposit the TDS by the 7th of next month.</p>
  </details>
  <form method="get" action="/incentives/payouts" class="filter-bar">
    <select name="month" onchange="this.form.submit()" aria-label="Payout run">
      <?php foreach ($months as $m): ?>
        <option value="<?= htmlspecialchars($m) ?>"<?= $m === $month ? ' selected' : '' ?>><?= htmlspecialchars(IncentiveService::monthLabel($m)) ?> payout run — orders locked before it</option>
      <?php endforeach; ?>
    </select>
    <?php if (!empty($brands)): // D-431 ?>
    <select name="brand" onchange="this.form.submit()" data-brand-filter aria-label="Brand"><option value="">All (staff and associates)</option><option value="none"<?= $brand === 'none' ? ' selected' : '' ?>>Associates of NexaCrest (no brand)</option>
      <?php foreach ($brands as $__b): ?><option value="<?= (int) $__b['id'] ?>"<?= $brand === (string) $__b['id'] ? ' selected' : '' ?>>Associates of <?= htmlspecialchars((string) $__b['name']) ?></option><?php endforeach; ?>
    </select>
    <?php endif; ?>
    <noscript><button type="submit" class="btn-sm">Show</button></noscript>
  </form>

  <div data-page-tabs>
  <nav class="tabs-nav" role="tablist">
    <button type="button" class="tab-btn" data-tab-target="payouts-associates" aria-selected="true">Associates — due <span class="nav-badge"><?= count($__assocDue) ?></span></button>
    <button type="button" class="tab-btn" data-tab-target="payouts-associates-paid" aria-selected="false">Associates — paid (<?= count($__assocPaid) ?>)</button>
    <button type="button" class="tab-btn" data-tab-target="payouts-staff" aria-selected="false">Staff incentives (<?= count($__staffRows) ?>)</button>
    <button type="button" class="tab-btn" data-tab-target="bank-transfers" aria-selected="false">Bank transfers (<?= count($transfers ?? []) ?>)</button>
    <button type="button" class="tab-btn" data-tab-target="associate-payouts" aria-selected="false">Payout costs (<?= count($payoutCosts ?? []) ?>)</button>
  </nav>

  <div id="payouts-associates" data-page-tab-panel>
  <div class="table-scroll"><table class="list" data-payouts-associates-due>
    <tr><th>Associate</th><th>Order</th><th>Amount</th><th>Status</th><th>Mark paid</th></tr>
    <?php foreach ($__assocDue as $r): ?>
      <tr>
        <td><?= $__person($r) ?></td>
        <td><?= htmlspecialchars((string) ($r['buyer_inquiry_ref'] ?: $r['order_reference'])) ?></td>
        <td><?= $__amount($r) ?></td>
        <td><?= $__status($r) ?></td>
        <td><?php $__markPaid($r); ?></td>
      </tr>
    <?php endforeach; ?>
    <?php if ($__assocDue === []): ?><tr><td colspan="5" class="muted">No associate commission is due in this run. It appears here once an order's buyer has paid in full.</td></tr><?php endif; ?>
  </table></div>
  </div>

  <div id="payouts-associates-paid" data-page-tab-panel>
  <div class="table-scroll"><table class="list" data-payouts-associates-paid>
    <tr><th>Associate</th><th>Order</th><th>Amount</th><th>Status</th><th>Paid on · amount paid · TDS</th></tr>
    <?php foreach ($__assocPaid as $r): ?>
      <tr>
        <td><?= $__person($r) ?></td>
        <td><?= htmlspecialchars((string) ($r['buyer_inquiry_ref'] ?: $r['order_reference'])) ?></td>
        <td><?= $__amount($r) ?></td>
        <td><?= $__status($r) ?></td>
        <td><?= $__paidCell($r) ?></td>
      </tr>
    <?php endforeach; ?>
    <?php if ($__assocPaid === []): ?><tr><td colspan="5" class="muted">No associate commission paid in this run yet. A payout moves here when it is marked paid.</td></tr><?php endif; ?>
  </table></div>
  </div>

  <div id="payouts-staff" data-page-tab-panel>
  <div class="table-scroll"><table class="list" data-payouts-staff>
    <tr><th>Person</th><th>Order</th><th>Role</th><th>Amount</th><th>Status</th><th>Paid on · amount paid · TDS</th></tr>
    <?php foreach ($__staffRows as $r): ?>
      <tr>
        <td><?= $__person($r) ?></td>
        <td><?= htmlspecialchars((string) ($r['buyer_inquiry_ref'] ?: $r['order_reference'])) ?></td>
        <td><?= htmlspecialchars(IncentiveRepository::roleLabel((string) $r['role'])) ?></td>
        <td><?= $__amount($r) ?></td>
        <td><?= $__status($r) ?></td>
        <td><?php if ($r['status'] === 'due') { $__markPaid($r); } else { echo $__paidCell($r); } ?></td>
      </tr>
    <?php endforeach; ?>
    <?php if ($__staffRows === []): ?><tr><td colspan="6" class="muted">No staff incentives in this run. They appear here once an order's incentive is locked.</td></tr><?php endif; ?>
  </table></div>
  </div>

  <div id="bank-transfers" data-page-tab-panel>
  <p class="small muted">One line per bank transfer to an associate in the <?= htmlspecialchars(IncentiveService::monthLabel($month)) ?> run, with its Commission Payment Advice (sent to the associate's portal).</p>
  <?php if (empty($transfers)): ?><p class="muted">No bank transfer to an associate in this run yet. Each "Mark paid" for an associate adds one here.</p><?php else: // D-410 (8) ?>
  <div class="table-scroll"><table class="list" data-bank-transfers>
    <tr><th>Paid on</th><th>Associate</th><th>Bank reference</th><th class="num">Paid</th><th>Payment advice</th></tr>
    <?php foreach ($transfers as $__t): ?>
      <tr><td><?= htmlspecialchars(\App\Helpers\Dates::short((string) $__t['paid_on'])) ?></td><td><a href="/associates/<?= (int) $__t['associate_id'] ?>#payment-advices"><?= htmlspecialchars((string) $__t['associate_name']) ?></a> <small class="muted"><?= htmlspecialchars(\App\Services\AssociatePaymentAdvice::associateNo((int) $__t['associate_id'])) ?></small></td>
        <td><?= htmlspecialchars((string) ($__t['paid_reference'] ?? '—')) ?></td><td class="num"><?= htmlspecialchars(($__t['currency_code'] === 'INR' ? '₹' . \App\Helpers\MoneyFormat::indian((float) $__t['total_paid']) : $__t['currency_code'] . ' ' . number_format((float) $__t['total_paid'], 2))) ?></td>
        <td><?= htmlspecialchars((string) $__t['advice_no']) ?><?= (int) $__t['revision'] > 0 ? ' Rev ' . (int) $__t['revision'] : '' ?><?= !empty($__t['superseded_at']) ? ' <small class="muted">(superseded)</small>' : '' ?></td></tr>
    <?php endforeach; ?>
  </table></div>
  <?php endif; ?>
  </div>

  <div id="associate-payouts" data-page-tab-panel>
  <p class="small muted">What paying associates cost on top of their fixed commission (exchange difference and transfer charges) — a company cost of the month; the orders keep the fixed commission.</p>
  <?php if (empty($payoutCosts)): ?><p class="muted">No payout costs in this run. A transfer abroad or a bank charge adds one here.</p><?php else: ?>
  <?php if (\App\Services\AssociateCommission::settings()['zoho_payout_costs_account_id'] === ''): ?><div class="alert alert-warning small" data-payout-costs-unmapped><?= htmlspecialchars(\App\Services\CaSyncService::PAYOUT_COSTS_UNMAPPED) ?></div><?php endif; ?>
  <div class="table-scroll"><table class="list" data-payout-costs>
    <tr><th>Payout</th><th class="r">Payout difference (₹)</th><th>Zoho Books</th></tr>
    <?php foreach ($payoutCosts as $__pc): ?><tr><td><?= htmlspecialchars((string) $__pc['description']) ?></td><td class="r"><?= \App\Helpers\MoneyFormat::indian((float) $__pc['payout_difference_inr'], 2) ?></td><td class="small"><?= (float) $__pc['payout_difference_inr'] == 0.0 ? '—' : (!empty($__pc['zoho_cost_journal_id']) ? 'Sent<span class="cell-sub">Journal ' . htmlspecialchars((string) $__pc['zoho_cost_journal_id']) . '</span>' : 'Goes at the next sync') ?></td></tr><?php endforeach; ?>
    <tr><td><b>Total</b></td><td class="r"><b><?= \App\Helpers\MoneyFormat::indian(array_sum(array_map(static fn (array $x): float => (float) $x['payout_difference_inr'], $payoutCosts)), 2) ?></b></td><td></td></tr>
  </table></div>
  <?php endif; ?>
  </div>
  </div>

  <p><strong>Total <?= htmlspecialchars(IncentiveService::monthLabel($month)) ?> incentive:</strong> staff &#8377;<?= \App\Helpers\MoneyFormat::indian($__staff, 0) ?> · associates &#8377;<?= \App\Helpers\MoneyFormat::indian($__assocInr, 0) ?><?php foreach ($__assocFc as $cur => $amt): ?> (<?= htmlspecialchars($cur) ?> <?= number_format($amt, 2) ?>)<?php endforeach; ?></p>
  <div class="btn-row">
    <?php if ($__dueIds !== []): ?>
      <details class="mark-all-paid"><summary class="btn-sm btn-secondary">Mark every due payout paid…</summary>
      <form method="post" action="/incentives/payouts/paid-all" data-confirm="Mark every due payout of this month as paid, at the amounts shown?">
        <?= Csrf::field() ?>
        <input type="hidden" name="month" value="<?= htmlspecialchars($month) ?>">
        <?php foreach ($__dueIds as $id): ?><input type="hidden" name="payout_ids[]" value="<?= $id ?>"><?php endforeach; ?>
        <label class="small">Paid on <input type="date" name="paid_on" required min="<?= \App\Services\IncentiveService::earliestPaidOn($month) ?>" max="<?= date('Y-m-d') ?>" value="<?= date('Y-m-d') ?>"></label>
        <label class="small">Paid via <select name="paid_via" required aria-label="Paid via" title="Paid via"><option value="">Paid via…</option><?php foreach (IncentiveRepository::PAID_VIA as $__k => $__v): ?><option value="<?= $__k ?>"><?= htmlspecialchars(ucfirst($__v)) ?></option><?php endforeach; ?></select></label>
        <label class="small">Payment reference <input type="text" name="paid_reference" required minlength="4" maxlength="100" pattern="[A-Za-z0-9][A-Za-z0-9 .\/_#:\(\)\-]*" placeholder="Payroll Nov-2026 / UTR / cheque no." title="Payment reference: payroll month, UTR or cheque no." style="width:13em;max-width:100%"></label>
        <button type="submit" class="btn-sm">Mark all paid</button>
      </form>
      </details>
    <?php endif; ?>
    <a class="btn-sm btn-secondary" href="/incentives/payouts?month=<?= rawurlencode($month) ?>&amp;format=csv">Download list (CSV)</a>
  </div>
</div>