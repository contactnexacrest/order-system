<?php
use App\Repositories\IncentiveRepository;
use App\Services\IncentiveService;

$__year = date('Y');
$__paidThisYear = 0.0;
$__due = [];
foreach ($payouts as $p) {
    if ($p['status'] === 'paid' && substr((string) $p['paid_on'], 0, 4) === $__year) {
        $__paidThisYear += (float) $p['paid_inr'];
    }
    if ($p['status'] === 'due') {
        $__due[(string) $p['incentive_month']] = ($__due[(string) $p['incentive_month']] ?? 0) + (float) $p['amount_inr'];
    }
}
?>
<div class="card">
  <h1>My incentives</h1>
  <div class="kv-grid">
    <div><span class="k">Paid in <?= $__year ?></span><span class="v">&#8377;<?= \App\Helpers\MoneyFormat::indian($__paidThisYear, 0) ?></span></div>
    <?php foreach ($__due as $month => $amount): ?>
      <div><span class="k">Your <?= htmlspecialchars(IncentiveService::monthLabel($month)) ?> payout run</span><span class="v">&#8377;<?= \App\Helpers\MoneyFormat::indian($amount, 0) ?></span></div>
    <?php endforeach; ?>
  </div>
  <div class="table-scroll" style="margin-top:12px"><table class="list">
    <tr><th>Order</th><th>Client</th><th>Your role</th><th>Amount (&#8377;)</th><th>Status</th></tr>
    <?php foreach ($payouts as $p): ?>
      <tr>
        <td><?= htmlspecialchars((string) ($p['buyer_inquiry_ref'] ?: $p['order_reference'])) ?></td>
        <td><?= htmlspecialchars((string) $p['company_legal_name']) ?></td>
        <td><?= htmlspecialchars(IncentiveRepository::roleLabel((string) $p['role'])) ?></td>
        <td><?= \App\Helpers\MoneyFormat::indian((float) ($p['status'] === 'paid' ? $p['paid_inr'] : $p['amount_inr']), 0) ?></td>
        <td><?= $p['status'] === 'paid'
            ? '<span class="badge badge-success">' . htmlspecialchars(IncentiveService::monthLabel((string) $p['incentive_month'])) . ' incentive — paid</span>'
            : '<span class="badge badge-warning">' . htmlspecialchars(IncentiveService::monthLabel((string) $p['incentive_month'])) . ' incentive</span>' ?></td>
      </tr>
    <?php endforeach; ?>
    <?php if ($payouts === []): ?><tr><td colspan="5" class="muted">Nothing yet. Your incentives appear here once an order you worked on is locked by the MD.</td></tr><?php endif; ?>
  </table></div>
  <p class="muted small">An order appears here once the MD has locked it (after the buyer has fully paid). Each incentive is paid in the payout run after the lock (<?= htmlspecialchars(\App\Services\AssociateCommission::runLabel()) ?>).</p>
</div>
