<div class="card page-wide">
  <h1>Freight cost</h1>
  <p class="muted">Confirmed freight and insurance and the freight invoiced to buyers, per forwarder, for orders created in the period you choose.</p>

  <form method="get" action="/reports/freight-cost" class="filter-row" style="display:flex;flex-wrap:wrap;gap:.6rem;align-items:flex-end;margin:.8rem 0">
      <label>Created from<input type="date" name="date_from" value="<?= htmlspecialchars($filters['dateFrom'] ?? '') ?>"></label>
      <label>Created to<input type="date" name="date_to" value="<?= htmlspecialchars($filters['dateTo'] ?? '') ?>"></label>
    <button type="submit" class="btn-sm">Run</button>
      <a class="btn-sm btn-secondary js-slow-download" data-loading-text="Exporting…" href="/reports/freight-cost?<?= htmlspecialchars(http_build_query(array_filter(['date_from' => $filters['dateFrom'] ?? null, 'date_to' => $filters['dateTo'] ?? null]))) ?>&format=csv">Export CSV</a>
  </form>

  <div class="section">
    <h2>By forwarder</h2>
    <div class="table-scroll"><table class="list">
      <tr><th>Forwarder</th><th>Currency</th><th class="num">Orders</th><th class="num">Total confirmed rate</th><th class="num">Total insurance</th><th class="num">Total cleared</th></tr>
      <?php foreach ($byForwarder as $forwarder => $byCurrency): ?>
        <?php foreach ($byCurrency as $cc => $b): ?>
        <tr>
          <td><?= htmlspecialchars($forwarder) ?></td>
          <td><?= htmlspecialchars($cc) ?></td>
          <td class="num"><?= (int) $b['order_count'] ?></td>
          <td class="num"><?= number_format($b['total_rate'], 2) ?></td>
          <td class="num"><?= number_format($b['total_insurance'], 2) ?></td>
          <td class="num"><?= number_format($b['total_cleared'], 2) ?></td>
        </tr>
        <?php endforeach; ?>
      <?php endforeach; ?>
      <?php if (empty($byForwarder)): ?><tr><td colspan="6" class="muted">No orders with freight terms recorded match these filters.</td></tr><?php endif; ?>
    </table></div>
  </div>

  <div class="section">
    <h2>Orders</h2>
    <div class="table-scroll"><table class="list">
      <tr><th>Order</th><th>Client</th><th>Currency</th><th>Forwarder</th><th class="num">Confirmed rate</th><th class="num">Insurance</th><th class="num">Invoiced</th><th>Cleared</th></tr>
      <?php foreach ($rows as $r): ?>
      <tr>
        <td><a href="/orders/<?= (int) $r['id'] ?>"><?= htmlspecialchars($r['order_reference']) ?></a><span class="cell-sub"><?= htmlspecialchars((string) $r['incoterm_code']) ?></span></td>
        <td><?= htmlspecialchars($r['company_legal_name']) ?></td>
        <td><?= htmlspecialchars($r['currency_code']) ?></td>
        <td><?= htmlspecialchars($r['freight_forwarder_name'] ?? '—') ?></td>
        <td class="num"><?= $r['confirmed_freight_rate'] !== null ? number_format((float) $r['confirmed_freight_rate'], 2) : '—' ?></td>
        <td class="num"><?= $r['insurance_amount'] !== null ? number_format((float) $r['insurance_amount'], 2) : '—' ?></td>
        <td class="num"><?= $r['freight_amount'] !== null ? number_format((float) $r['freight_amount'], 2) : '—' ?></td>
        <td><?= $r['payment_cleared_at'] ? 'Yes' : 'No' ?></td>
      </tr>
      <?php endforeach; ?>
      <?php if (empty($rows)): ?><tr><td colspan="8" class="muted">No orders with freight terms recorded match these filters.</td></tr><?php endif; ?>
    </table></div>
  </div>
</div>
