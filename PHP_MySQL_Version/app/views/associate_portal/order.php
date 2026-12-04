<div class="card">
  <h1>Order <?= htmlspecialchars((string) $o['order_reference']) ?></h1>
  <table class="kv">
    <tr><th>Client</th><td><?= htmlspecialchars((string) $o['company_legal_name']) ?></td></tr>
    <tr><th>Ordered on</th><td><?= htmlspecialchars(\App\Helpers\Dates::short(substr((string) $o['created_at'], 0, 10))) ?><?= $o['buyer_po_received_on'] ? ' · purchase order received ' . htmlspecialchars(\App\Helpers\Dates::short((string) $o['buyer_po_received_on'])) : '' ?></td></tr>
    <tr><th>Products</th><td><?= htmlspecialchars((string) $o['products']) ?></td></tr>
    <?php if (!empty($access['fob_value'])): // D-261 ?><tr><th>Value of the goods (FOB, without freight)</th><td><?= htmlspecialchars((string) $o['currency_code']) ?> <?= number_format((float) $o['fob_value'], 2) ?></td></tr><?php endif; ?>
    <tr><th>Stage</th><td><?= htmlspecialchars((string) $o['stage']) ?></td></tr>
    <tr><th>Buyer paid in full</th><td><?= $o['buyer_paid_in_full'] ? 'Yes' : 'Not yet' ?></td></tr>
    <?php if (!empty($access['commission'])): ?><tr><th>Your commission</th><td><?php require __DIR__ . '/_commission_cell.php'; ?></td></tr><?php endif; ?>
  </table>
  <?php if (!empty($access['commission']) && !empty($o['commission']['detail'])): $c = $o['commission']['detail']; ?>
  <h2>Commission statement</h2>
  <?php // D-441 point 4 (2 Dec 2026): what a lower agreed price cost the associate — his own commission only.
    $__rows = [];
    if ($c['rate'] !== null) {
        $__byNo = []; foreach ($c['lines'] as $__cl) { $__byNo[(int) $__cl['line_no']] = (float) $__cl['commission']; }
        foreach (\App\Services\OrderLinePricing::forOrder((int) $o['id'])['lines'] as $__chk) {
            $__ln = $__chk['line']; $__f = $__chk['figures'] ?? null;
            if (!is_array($__f) || !isset($__f['quote']) || $__ln['unit_price'] === null || (float) $__ln['unit_price'] >= (float) $__f['quote'] - 0.004 || ($__ln['line_type'] ?? 'goods') !== 'goods') { continue; }
            $__rows[] = [(int) $__ln['line_no'], (float) $__f['quote'], (float) $__ln['unit_price'], (float) $__f['quote'] * (float) $__ln['quantity'] * (float) $c['rate'] / 100, $__byNo[(int) $__ln['line_no']] ?? 0.0];
        }
    }
    if ($__rows !== []): ?>
    <table class="list" data-price-and-commission>
      <caption><b>This order's price and your commission</b></caption>
      <tr><th>Line</th><th class="r">Normal price</th><th class="r">Agreed price</th><th class="r">Your commission at the normal price</th><th class="r">At the agreed price</th><th class="r">Difference</th></tr>
      <?php foreach ($__rows as [$__no, $__q, $__p, $__cn, $__ca]): ?>
        <tr><td><?= $__no ?></td><td class="r"><?= number_format($__q, 2) ?></td><td class="r"><?= number_format($__p, 2) ?></td><td class="r"><?= number_format($__cn, 2) ?></td><td class="r"><?= number_format($__ca, 2) ?></td><td class="r"><b><?= number_format($__ca - $__cn, 2) ?></b></td></tr>
      <?php endforeach; ?>
    </table>
    <p class="small muted">The client asked for a lower price and we agreed it to win the order. Selling at the normal price earns you more.</p>
  <?php endif; ?>
  <?php require __DIR__ . '/_statement.php'; ?>
  <?php endif; ?>
  <h2>What happened</h2>
  <table class="list">
    <?php foreach ($events as $e): ?><tr><td><?= htmlspecialchars(\App\Helpers\Dates::short(substr((string) $e['created_at'], 0, 10))) ?></td><td><?= htmlspecialchars((string) $e['message']) ?></td></tr><?php endforeach; ?>
    <?php if ($events === []): ?><tr><td class="muted">No notices about this order yet.</td></tr><?php endif; ?>
  </table>
  <p><a href="/associate/orders">All orders</a></p>
</div>
