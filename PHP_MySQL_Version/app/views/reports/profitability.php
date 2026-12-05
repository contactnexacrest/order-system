<?php
use App\Helpers\Dates;
use App\Helpers\MoneyFormat;
// Redesign (owner "approve all", 5 Dec 2026, mockup a09): at most 7 columns; the cost build-up of each order
// sits behind its "Costs" fold; one "est." marker, explained once under the table. Every figure is the one
// the report always showed (Total cost = cost before + commission + incentive; Profit = profit after).
$__inr = static fn ($v): string => MoneyFormat::indian($v, 2);
$__est = ' <span class="muted small" data-est>est.</span>';
?>
<div class="card page-wide">
  <h1>Order profitability</h1>
  <p class="muted">Revenue, cost and profit per order, for orders created in the period you choose.</p>
  <details class="how-it-works">
    <summary>How it works</summary>
    <ul class="muted small">
      <li>Orders are picked by the date they were created. Choose <strong>Locked orders only</strong> to leave out orders whose commission and incentive are still estimates.</li>
      <li>The associate commission and team incentive are estimated until the MD locks the order; then the locked figure replaces the estimate (never both).</li>
      <li>Click <strong>Costs</strong> on a row to see how its total cost is made up. The order's own page shows the full cost breakdown.</li>
      <li>A cancelled or lost order counts only money that actually moved: what the buyer paid minus any refund already paid back, what we paid the supplier, and real bills and expenses.</li>
    </ul>
  </details>

  <form method="get" action="/reports/order-profitability" class="filter-row" style="display:flex;flex-wrap:wrap;gap:.6rem;align-items:flex-end;margin:.8rem 0">
    <label>Created from<input type="date" name="date_from" value="<?= htmlspecialchars($filters['dateFrom'] ?? '') ?>"></label>
    <label>Created to<input type="date" name="date_to" value="<?= htmlspecialchars($filters['dateTo'] ?? '') ?>"></label>
    <label>Orders
      <select name="scope" style="min-width:17rem">
        <option value="all"<?= ($filters['scope'] ?? 'all') === 'all' ? ' selected' : '' ?>>Include open orders (estimated)</option>
        <option value="locked"<?= ($filters['scope'] ?? '') === 'locked' ? ' selected' : '' ?>>Locked orders only</option>
      </select>
    </label>
    <button type="submit" class="btn-sm">Run</button>
    <a class="btn-sm btn-secondary js-slow-download" data-loading-text="Exporting…" href="/reports/order-profitability?<?= htmlspecialchars(http_build_query(array_filter(['date_from' => $filters['dateFrom'] ?? null, 'date_to' => $filters['dateTo'] ?? null, 'scope' => $filters['scope'] ?? 'all']))) ?>&format=csv">Export CSV</a>
  </form>

  <div class="section">
    <h2>Totals for this period <span class="muted small">(<?= ($filters['scope'] ?? 'all') === 'locked' ? 'locked orders only' : 'open orders included — their commission and incentive are estimates' ?>)</span></h2>
    <div class="kv-grid">
      <div><span class="k">Total revenue (₹)</span><span class="v"><?= $__inr($totals['revenue_inr']) ?></span></div>
      <div><span class="k">Cost before commission &amp; incentive (₹)</span><span class="v"><?= $__inr($totals['cost_before_incentives_inr']) ?></span></div>
      <div><span class="k">Profit before commission &amp; incentive (₹)</span><span class="v"><?= $__inr($totals['profit_before_commission_inr']) ?></span></div>
      <?php if (!empty($seeIncentives)): ?>
      <div><span class="k">Associate commission (₹)</span><span class="v"><?= $__inr($totals['commission_inr']) ?></span></div>
      <div><span class="k">Team incentive (₹)</span><span class="v"><?= $__inr($totals['incentive_inr']) ?></span></div>
      <div><span class="k">Profit after commission &amp; incentive (₹)</span><span class="v"><?= $__inr($totals['profit_after_incentive_inr']) ?></span></div>
      <div><span class="k">Overall margin after commission &amp; incentive</span><span class="v"><?= $totals['margin_after_pct'] !== null ? number_format($totals['margin_after_pct'], 2) . '%' : '—' ?></span></div>
      <?php else: ?>
      <div><span class="k">Associate commission &amp; team incentive</span><span class="v muted small">Shown to whoever manages or pays incentives.</span></div>
      <?php endif; ?>
    </div>
  </div>

  <?php if (!empty($divisionProfit)): ?>
  <div class="section" data-testid="division-profit">
    <h2>Profit by division</h2>
    <p class="muted">Company costs not linked to an order or a division (₹<?= htmlspecialchars(\App\Services\GstCalculator::inr($divisionProfit['overhead_inr'])) ?> in this period) are shared out by revenue<?= $divisionProfit['overhead_unshared'] ? ' — not shared: no revenue in this period' : '' ?>. A division's own costs are charged to it alone.</p>
    <div class="table-scroll"><table class="list">
      <tr><th>Division</th><th>Orders / deals</th><th>Revenue (INR)</th><th>Share of revenue</th><th><?= htmlspecialchars($divisionProfit['profit_label']) ?> (INR)</th><th>Division's own costs (INR)</th><th>Share of company overhead (INR)</th><th>Profit after overhead (INR)</th></tr>
      <?php foreach ($divisionProfit['rows'] as $d): ?>
      <tr data-division="<?= htmlspecialchars($d['code']) ?>"><td><?= htmlspecialchars($d['name']) ?></td><td><?= (int) $d['orders'] ?><?= !empty($d['deals']) ? ' + ' . (int) $d['deals'] . ' deal' . ((int) $d['deals'] === 1 ? '' : 's') : '' ?></td><td><?= htmlspecialchars(\App\Services\GstCalculator::inr($d['revenue_inr'])) ?></td><td><?= htmlspecialchars($d['revenue_share_pct']) ?>%</td>
        <td><?= htmlspecialchars(\App\Services\GstCalculator::inr($d['profit_inr'])) ?></td><td><?= htmlspecialchars(\App\Services\GstCalculator::inr($d['own_costs_inr'])) ?></td><td><?= htmlspecialchars(\App\Services\GstCalculator::inr($d['overhead_share_inr'])) ?></td><td><?= htmlspecialchars(\App\Services\GstCalculator::inr($d['profit_after_overhead_inr'])) ?></td></tr>
      <?php endforeach; ?>
    </table></div>
  </div>
  <?php endif; ?>
  <div class="section">
    <div class="table-scroll"><table class="list" data-profitability-table>
      <?php if (!empty($seeIncentives)): ?>
      <tr><th>Order</th><th>Client</th><th class="num">Revenue (₹)</th><th class="num">Total cost (₹)</th><th class="num">Profit (₹)</th><th class="num">Margin</th><th>Costs</th></tr>
      <?php else: ?>
      <tr><th>Order</th><th>Client</th><th class="num">Revenue (₹)</th><th class="num">Cost (₹)<span class="cell-sub">before commission &amp; incentive</span></th><th class="num">Profit (₹)<span class="cell-sub">before commission &amp; incentive</span></th></tr>
      <?php endif; ?>
      <?php foreach ($rows as $r): ?>
      <tr>
        <td><a href="/orders/<?= (int) $r['order_id'] ?>"><?= htmlspecialchars($r['order_reference']) ?></a>
          <span class="cell-sub">Created <?= htmlspecialchars(Dates::short((string) $r['created_at'])) ?></span>
          <?= !empty($r['actual_money_only']) ? '<span class="badge badge-muted" data-actual-money-tag>' . ($r['order_status'] === 'lost' ? 'Lost' : 'Cancelled') . ' — actual money only</span>' : '' ?></td>
        <td><?= htmlspecialchars($r['company_legal_name']) ?></td>
        <td class="num nowrap"><?= $__inr($r['revenue_inr']) ?><?= $r['revenue_is_estimated'] ? $__est : '' ?></td>
        <?php if (!empty($seeIncentives)): ?>
        <?php $__costEst = $r['commission_state'] === 'estimated' || $r['incentive_state'] === 'estimated'; ?>
        <td class="num nowrap" data-total-cost><?= $__inr(round((float) $r['cost_before_incentives_inr'] + (float) $r['commission_inr'] + (float) $r['incentive_inr'], 2)) ?><?= $__costEst ? $__est : '' ?></td>
        <td class="num nowrap"><?= $__inr($r['profit_after_incentive_inr']) ?></td>
        <td class="num nowrap"><?= $r['margin_after_pct'] !== null ? number_format($r['margin_after_pct'], 2) . '%' : '—' ?></td>
        <td><details class="row-costs" data-row-costs><summary style="white-space:nowrap">Costs</summary>
          <dl class="small" style="margin:.4rem 0 0;min-width:15rem">
            <dt class="muted">Cost before commission &amp; incentive</dt><dd>₹<?= $__inr($r['cost_before_incentives_inr']) ?></dd>
            <dt class="muted">Associate commission</dt><dd><?= $r['commission_state'] !== null ? '₹' . $__inr($r['commission_inr']) . ' <span class="muted">· ' . htmlspecialchars(\App\Services\OrderProfitabilityService::stateLabel($r['commission_state'])) . '</span>' : '<span class="muted">No associate</span>' ?></dd>
            <dt class="muted">Team incentive</dt><dd>₹<?= $__inr($r['incentive_inr']) ?> <span class="muted">· <?= htmlspecialchars(\App\Services\OrderProfitabilityService::stateLabel($r['incentive_state'])) ?></span></dd>
            <dt class="muted">Profit before commission &amp; incentive</dt><dd>₹<?= $__inr($r['profit_before_commission_inr']) ?></dd>
          </dl>
          <a class="small" href="/orders/<?= (int) $r['order_id'] ?>">Full breakdown on the order page &rarr;</a>
        </details></td>
        <?php else: ?>
        <td class="num nowrap"><?= $__inr($r['cost_before_incentives_inr']) ?></td>
        <td class="num nowrap"><?= $__inr($r['profit_before_commission_inr']) ?></td>
        <?php endif; ?>
      </tr>
      <?php endforeach; ?>
      <?php if (empty($rows)): ?><tr><td colspan="<?= !empty($seeIncentives) ? 7 : 5 ?>" class="muted">No orders were created in this period — choose other dates and click Run.</td></tr><?php endif; ?>
    </table></div>
    <p class="muted small" data-est-legend><strong>est.</strong> = an estimate: revenue uses the order's exchange rate until the payment has cleared at the bank; commission and incentive are estimated until the MD locks the order.</p>
    <p class="muted small" data-actual-money-legend><span class="badge badge-muted">Cancelled / Lost — actual money only</span> = only money that actually moved is counted: what the buyer paid minus any refund already paid back, what we paid the supplier, and real bills and expenses. Estimates are not counted.</p>
  </div>
</div>
