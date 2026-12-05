<?php
// External QA report U-01: see views/ca/index.php's own comment on $canViewOrders.
$__caReportsUser = \App\Services\AuthService::currentUser();
$__caReportsRoleId = $__caReportsUser['role_id'] !== null ? (int) $__caReportsUser['role_id'] : null;
$canViewOrders = \App\Services\PermissionService::can((int) $__caReportsUser['id'], $__caReportsRoleId, 'manage_orders')
    || \App\Services\PermissionService::can((int) $__caReportsUser['id'], $__caReportsRoleId, 'view_orders');
?>
<div class="card page-wide">
  <h1>Revenue report</h1>
  <p class="muted">Revenue by financial or calendar year, from the INR settlement register. It is worked out separately from the order Reports, so the two can differ.</p>

  <form method="get" action="/ca/reports" class="section">
    <div class="list-filters" style="display:flex;gap:12px;align-items:flex-end;flex-wrap:wrap;">
      <label style="width:auto;">View by
        <select name="mode" onchange="this.form.submit()">
          <option value="fy" <?= $mode === 'fy' ? 'selected' : '' ?>>Financial year (1 Apr – 31 Mar)</option>
          <option value="calendar" <?= $mode === 'calendar' ? 'selected' : '' ?>>Calendar year</option>
        </select>
      </label>
      <label style="width:auto;"><?= $mode === 'fy' ? 'Financial year' : 'Calendar year' ?>
        <select name="period" onchange="this.form.submit()">
          <?php $periods = $mode === 'fy' ? $availableFy : $availableCalendar; ?>
          <?php if (empty($periods)): ?>
            <option value="<?= htmlspecialchars($period) ?>"><?= htmlspecialchars($period) ?> (no data yet)</option>
          <?php endif; ?>
          <?php foreach ($periods as $p): ?>
            <option value="<?= htmlspecialchars((string) $p) ?>" <?= (string) $p === $period ? 'selected' : '' ?>><?= $mode === 'fy' ? 'FY ' . htmlspecialchars((string) $p) : htmlspecialchars((string) $p) ?></option>
          <?php endforeach; ?>
        </select>
      </label>
      <noscript><button type="submit" class="btn-sm">Run</button></noscript>
    </div>
  </form>

  <div class="section">
    <h2>GST / LUT export declaration</h2>
    <p class="muted small">This business exports under LUT (Letter of Undertaking) — every revenue entry below is a zero-rated export invoice, not a domestic taxable sale.</p>
    <div class="kv-grid">
      <div><span class="k">GSTIN</span><span class="v"><?= htmlspecialchars($gstin ?? '—') ?></span></div>
      <div><span class="k">LUT number</span><span class="v"><?= htmlspecialchars($lutNumber ?? '—') ?></span></div>
      <div><span class="k">LUT valid for</span><span class="v"><?= htmlspecialchars($lutValidFy ?? '—') ?></span></div>
    </div>
  </div>

  <div class="section">
    <h2>Summary — <?= $mode === 'fy' ? 'FY ' . htmlspecialchars($period) : htmlspecialchars($period) ?> (<?= htmlspecialchars(\App\Helpers\Dates::short((string) $report['from'])) ?> to <?= htmlspecialchars(\App\Helpers\Dates::short((string) $report['to'])) ?>)</h2>
    <div class="kv-grid">
      <div><span class="k">Settlement legs</span><span class="v"><?= (int) $report['legCount'] ?></span></div>
      <div><span class="k">Total INR realised</span><span class="v">&#8377;<?= \App\Helpers\MoneyFormat::indian($report['totalInrActual'], 2) ?></span></div>
      <div><span class="k">Net forex gain/(loss)</span><span class="v">&#8377;<?= \App\Helpers\MoneyFormat::indian(abs($report['totalForexGainLoss']), 2) ?> <?= $report['totalForexGainLoss'] >= 0 ? 'gain' : 'loss' ?></span></div>
      <?php if ((float) ($report['totalBankCharges'] ?? 0) > 0): // D-244 ?>
      <div><span class="k">Bank charges deducted from credits</span><span class="v">&#8377;<?= \App\Helpers\MoneyFormat::indian((float) $report['totalBankCharges'], 2) ?> <span class="muted small">(booked as Bank Charges cost, not forex)</span></span></div>
      <?php endif; ?>
      <div><span class="k">Legs missing INR actual</span><span class="v"><?= (int) $report['legsMissingInr'] ?><?php if ((float) ($report['totalInrEstimated'] ?? 0) > 0): // D-244 ?> <span class="muted small">(&#8377;<?= \App\Helpers\MoneyFormat::indian((float) $report['totalInrEstimated'], 2) ?> estimated at recorded rate, not in the total)</span><?php endif; ?></span></div>
      <?php // Owner decision 2026-10-31: GST refunds under LUT are company-level income, not any one order's. ?>
      <div><span class="k">GST refunds credited (LUT)</span><span class="v">&#8377;<?= \App\Helpers\MoneyFormat::indian((float) ($gstRefundsCredited ?? 0), 2) ?> <a class="small" href="/ca/gst-refunds">details</a></span></div>
    </div>

    <?php if (!empty($report['byCurrency'])): ?>
      <div class="table-scroll" style="margin-top:12px;"><table class="list">
        <tr><th>Currency</th><th>Foreign total</th><th>INR realised</th><th>Legs</th></tr>
        <?php foreach ($report['byCurrency'] as $cc => $b): ?>
        <tr>
          <td><strong><?= htmlspecialchars($cc) ?></strong></td>
          <td><?= number_format($b['foreign_total'], 2) ?></td>
          <td>&#8377;<?= \App\Helpers\MoneyFormat::indian($b['inr_actual_total'], 2) ?></td>
          <td><?= (int) $b['leg_count'] ?></td>
        </tr>
        <?php endforeach; ?>
      </table></div>
    <?php else: ?>
      <p class="muted">No settlement legs cleared in this period.</p>
    <?php endif; ?>
  </div>

  <div class="section">
    <h2>Legs in this period</h2>
    <p><a class="btn-sm btn-secondary js-slow-download" data-loading-text="Exporting…" href="/ca/reports?mode=<?= htmlspecialchars($mode) ?>&period=<?= htmlspecialchars($period) ?>&format=csv">Export CSV</a></p>
    <?php if (empty($report['rows'])): ?>
      <p class="muted">Nothing to show.</p>
    <?php else: ?>
      <div class="table-scroll"><table class="list">
        <tr><th>Order ref</th><th>Client</th><th>Leg</th><th>Cleared on</th><th>Foreign amount</th><th>INR actual</th><th>Forex gain/(loss)</th></tr>
        <?php foreach ($report['rows'] as $r): ?>
        <tr>
          <td><?= \App\Services\OrderAccessService::currentUserMayOpenOrderId((int) $r['order_id']) ? '<a href="/orders/' . (int) $r['order_id'] . '">' . htmlspecialchars($r['buyer_inquiry_ref']) . '</a>' : htmlspecialchars($r['buyer_inquiry_ref']) ?></td>
          <td><?= htmlspecialchars($r['company_legal_name']) ?></td>
          <td><?= htmlspecialchars(\App\Repositories\CaRepository::legLabel($r['leg'])) ?></td>
          <td><?= htmlspecialchars(\App\Helpers\Dates::short((string) $r['cleared_at'])) ?></td>
          <td><?= $r['foreign_amount'] !== null ? number_format((float) $r['foreign_amount'], 2) : '—' ?> <?= htmlspecialchars($r['currency_code']) ?></td>
          <td><?= $r['inr_actual'] !== null ? '&#8377;' . \App\Helpers\MoneyFormat::indian((float) $r['inr_actual'], 2) : (($r['inr_estimated'] ?? null) !== null ? '&#8377;' . \App\Helpers\MoneyFormat::indian((float) $r['inr_estimated'], 2) . ' <span class="muted small">estimated at recorded rate</span>' : '<span class="muted">—</span>') ?></td>
          <?php $bankCharges = $r['bank_charges_inr'] ?? null; // D-244: rupees the bank kept, booked as Bank Charges ?>
          <td><?php if ($r['forex_gain_loss'] !== null && ($bankCharges === null || abs($r['forex_gain_loss']) >= 0.005)): ?>&#8377;<?= \App\Helpers\MoneyFormat::indian(abs($r['forex_gain_loss']), 2) ?> <?= $r['forex_gain_loss'] >= 0 ? 'gain' : 'loss' ?><?php endif; ?><?php if ($bankCharges !== null): ?><div>&#8377;<?= \App\Helpers\MoneyFormat::indian((float) $bankCharges, 2) ?> bank charges</div><?php elseif ($r['forex_gain_loss'] === null): ?><span class="muted">—</span><?php endif; ?></td>
        </tr>
        <?php endforeach; ?>
      </table></div>
    <?php endif; ?>
  </div>
</div>
