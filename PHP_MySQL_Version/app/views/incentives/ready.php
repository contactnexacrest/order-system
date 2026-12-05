<?php
use App\Helpers\Csrf;
use App\Helpers\Dates;
?>
<div class="card">
  <h1>Ready to lock</h1>
  <?php // App redesign (5 Dec 2026, mockup a08): no decision number in the text; amounts in ₹ with Indian grouping (were 1,234,567.00). ?>
  <p class="muted">Orders fully paid by the buyer with no claim open. Nothing locks by itself: locking fixes the team incentive and the associate's commission; the team is paid in the next payout run (<?= htmlspecialchars(Dates::short($nextRun)) ?> if locked today), the associate on their due date.</p>
  <div class="table-scroll"><table class="list">
    <tr><th>Order</th><th>Client</th><th>Fully paid</th><th class="num">Profit for the incentive</th><th class="num">Team incentive</th><th class="num">Associate</th><th></th></tr>
    <?php foreach ($rows as $r): $o = $r['order']; $c = $r['calc']; ?>
      <tr>
        <td><a href="/orders/<?= (int) $o['id'] ?>#financials-12d"><?= htmlspecialchars((string) ($o['buyer_inquiry_ref'] ?: $o['order_reference'])) ?></a></td>
        <td><?= htmlspecialchars((string) $o['company_legal_name']) ?></td>
        <td><?= htmlspecialchars(Dates::short((string) $r['paid_on'])) ?></td>
        <td class="num">&#8377;<?= \App\Helpers\MoneyFormat::indian((float) $c['basis'], 2) ?></td>
        <td class="num">&#8377;<?= \App\Helpers\MoneyFormat::indian((float) $c['team_total'], 2) ?><?= $c['over_profit'] ? ' <span class="badge badge-danger">More than the profit</span>' : ($c['margin_warning'] ? ' <span class="badge badge-warning">Below minimum margin</span>' : '') ?></td>
        <td class="num"><?= $c['associate'] !== null ? '&#8377;' . \App\Helpers\MoneyFormat::indian((float) $c['associate']['amount_inr'], 2) : '—' ?></td>
        <td><?php if ($canManagePricing): ?><form method="post" action="/orders/<?= (int) $o['id'] ?>/incentive/lock" style="display:inline"><?= Csrf::field() ?><button type="submit" class="btn-sm">Lock</button></form><?php endif; ?></td>
      </tr>
    <?php endforeach; ?>
    <?php if ($rows === []): ?><tr><td colspan="7" class="muted">Nothing is ready to lock. An order appears here once the buyer has fully paid and no claim is open.</td></tr><?php endif; ?>
  </table></div>
  <?php if ($canManagePricing && $rows !== []): ?>
    <form method="post" action="/incentives/ready/lock-all" data-confirm="Lock all <?= count($rows) ?> ready orders?" style="margin-top:10px">
      <?= Csrf::field() ?><button type="submit">Lock all ready (<?= count($rows) ?>)</button>
    </form>
  <?php endif; ?>
</div>
