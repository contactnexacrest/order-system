<div class="card page-wide">
  <h1>Orders of my clients</h1>
  <?php // D-453 (owner 3 Dec 2026): eligible, earned and paid — the same words as the agreement. D-450 / D-452: Option 2 never shows a minimum. ?>
  <?php if (\App\Services\AssociateRateCard::isRateCard($me ?? null)): ?>
  <p class="muted" data-orders-intro>Every order of a client you registered counts while that client's earning period runs. An order becomes eligible once the buyer's advance is in our bank (letter of credit orders: once the letter of credit is accepted). It is earned, and paid, only when the buyer has paid the order in full — never on the quotation, the proforma invoice or the advance alone.</p>
  <?php else: ?>
  <p class="muted" data-orders-intro>Every order of the clients you introduced counts while your agreement is active, when the value of the goods (FOB) is ₹<?= \App\Helpers\MoneyFormat::indian(\App\Services\AssociateRules::minOrderInr(isset($me['id']) ? (int) $me['id'] : null), 0) ?> or more — a client's first order always counts, whatever its size. An order becomes eligible once the buyer's advance is in our bank (letter of credit orders: once the letter of credit is accepted). It is earned, and paid, only when the buyer has paid the order in full — never on the quotation, the proforma invoice or the advance alone.</p>
  <?php endif; ?>
  <p class="small" data-badge-legend><span class="badge badge-waiting">⚪ Waiting for the buyer's advance</span> <span class="badge badge-notyet">🟠 Eligible — waiting for the buyer's full payment</span> <span class="badge badge-tobepaid">🔵 Earned — to be paid on the date shown</span> <span class="badge badge-active">🟢 Paid</span></p>
  <table class="list">
    <?php $__fob = !empty($access['fob_value']); $__com = !empty($access['commission']); // D-261 ?>
    <tr><th>Order</th><th>Client</th><th>Products</th><?php if ($__fob): ?><th>Value of the goods (FOB, without freight)</th><?php endif; ?><th>Stage</th><th>Buyer paid in full</th><?php if ($__com): ?><th>Your commission</th><?php endif; ?></tr>
    <?php foreach ($orders as $o): ?>
      <tr><td><a href="/associate/orders/<?= (int) $o['id'] ?>"><?= htmlspecialchars((string) $o['order_reference']) ?></a><br><small class="muted"><?= htmlspecialchars(\App\Helpers\Dates::short(substr((string) $o['created_at'], 0, 10))) ?></small></td>
        <td><?= htmlspecialchars((string) $o['company_legal_name']) ?></td><td><?= htmlspecialchars((string) $o['products']) ?></td>
        <?php if ($__fob): ?><td><?= htmlspecialchars((string) $o['currency_code']) ?> <?= number_format((float) $o['fob_value'], 2) ?></td><?php endif; ?><td><?= htmlspecialchars((string) $o['stage']) ?></td>
        <td><?= $o['buyer_paid_in_full'] ? 'Yes' : 'Not yet' ?></td><?php if ($__com): ?><td><?php require __DIR__ . '/_commission_cell.php'; ?></td><?php endif; ?></tr>
    <?php endforeach; ?>
    <?php if ($orders === []): ?><tr><td colspan="7" class="muted">No orders yet.</td></tr><?php endif; ?>
  </table>
  <?php if (!$__fob): ?><p class="small muted">Order values are not shown for your account.</p><?php endif; ?>
</div>
