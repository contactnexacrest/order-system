<?php
// Whole-app redesign bug fix (5 Dec 2026): rupee amounts with ₹ in Indian grouping (MoneyFormat::indian — the report used
// Western number_format with no ₹), statuses as badges in plain words, dates and months formatted; the TDS table that
// repeated /associates/tds is now a link to it (the CSV stays). Node twin: views/associates/report.njk.
use App\Helpers\MoneyFormat;
$__m = static fn ($v): string => '₹' . MoneyFormat::indian((float) $v, 2);
$__q = static fn (): string => 'fy=' . urlencode((string) $year) . ($brand !== '' ? '&amp;brand=' . urlencode((string) $brand) : '');
$__waitBadge = static fn (string $st): string => $st === 'held' ? '<span class="badge badge-danger">Held</span>' : '<span class="badge badge-warning">Due</span>';
?>
<div class="card page-wide">
  <h1>Associates report — FY <?= htmlspecialchars($year) ?>–<?= substr((string) ((int) $year + 1), 2) ?></h1>
  <p class="muted">How each associate did in the financial year, and the commission still waiting to be paid.</p>
  <p class="related-pages">Related pages: <a href="/associates/tds">TDS register by quarter →</a> <a href="/incentives/payouts#payouts-associates">Payouts →</a></p>
  <form method="get" action="/reports/associates" class="filter-bar"><label>Financial year from April <input type="number" name="fy" min="2020" max="2100" required value="<?= htmlspecialchars($year) ?>" placeholder="e.g. 2026" style="width:7rem"></label><?php if (!empty($brands)): // D-431 ?><select name="brand" data-brand-filter aria-label="Brand"><option value="">All brands</option><option value="none"<?= $brand === 'none' ? ' selected' : '' ?>>NexaCrest (no brand)</option><?php foreach ($brands as $__b): ?><option value="<?= (int) $__b['id'] ?>"<?= $brand === (string) $__b['id'] ? ' selected' : '' ?>><?= htmlspecialchars((string) $__b['name']) ?></option><?php endforeach; ?></select><?php endif; ?><button type="submit" class="btn-sm">Show</button></form>

  <div class="section"><h2>Performance <a class="btn-sm btn-secondary" href="/reports/associates?<?= $__q() ?>&amp;format=performance">CSV</a></h2>
    <div class="table-scroll"><table class="list" data-report-performance><tr><th>Associate</th><th>Status</th><th class="num">Clients</th><th class="num">Orders in year</th><th class="num">FOB value of orders</th><th class="num">Paid</th><th class="num">TDS</th><th class="num">Waiting</th></tr>
      <?php foreach ($perf as $r): ?><tr><td><a href="/associates/<?= (int) $r['id'] ?>"><?= htmlspecialchars((string) $r['name']) ?></a></td><td><?php $__st = (string) $r['status']; require __DIR__ . '/_status_badge.php'; ?></td><td class="num"><?= (int) $r['clients'] ?></td><td class="num"><?= (int) $r['orders'] ?></td><td class="num"><?= $__m($r['fob']) ?></td><td class="num"><?= $__m($r['paid']) ?></td><td class="num"><?= $__m($r['tds']) ?></td><td class="num"><?= $__m($r['waiting']) ?></td></tr><?php endforeach; ?>
      <?php if ($perf === []): ?><tr><td colspan="8" class="muted">No associates yet. They appear here once added under Associates.</td></tr><?php endif; ?>
    </table></div></div>

  <div class="section"><h2>Commission waiting (ageing) <a class="btn-sm btn-secondary" href="/reports/associates?<?= $__q() ?>&amp;format=ageing">CSV</a></h2>
    <div class="table-scroll"><table class="list" data-report-ageing><tr><th>Associate</th><th>Order</th><th>Payout run</th><th class="num">Amount</th><th>Status</th><th class="num">Days</th></tr>
      <?php foreach ($ageing as $r): ?><tr><td><?= htmlspecialchars((string) $r['name']) ?></td><td><?= htmlspecialchars((string) $r['order_reference']) ?></td><td><?= htmlspecialchars(\App\Services\IncentiveService::monthLabel((string) $r['incentive_month'])) ?></td><td class="num"><?= $__m($r['amount_inr']) ?></td><td><?= $__waitBadge((string) $r['status']) ?><?= $r['hold_reason'] ? '<span class="cell-sub">' . htmlspecialchars((string) $r['hold_reason']) . '</span>' : '' ?></td><td class="num"><?= (int) $r['age_days'] ?></td></tr><?php endforeach; ?>
      <?php if ($ageing === []): ?><tr><td colspan="6" class="muted">Nothing waiting. Commission due or held appears here until it is paid.</td></tr><?php endif; ?>
    </table></div></div>

  <div class="section" data-report-tds><h2>TDS register</h2>
    <p class="muted"><?= count($tds) ?> payment<?= count($tds) === 1 ? '' : 's' ?> with TDS in this year — TDS <?= $__m(array_sum(array_map(static fn (array $r): float => (float) $r['tds_inr'], $tds))) ?>. The full register, by quarter with challans and Form 16A, is on its own page.</p>
    <div class="btn-row"><a class="btn-sm" href="/associates/tds">Open the TDS register</a> <a class="btn-sm btn-secondary" href="/reports/associates?<?= $__q() ?>&amp;format=tds">CSV</a></div>
  </div>
</div>
