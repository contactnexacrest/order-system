<?php // Redesign (owner "approve all", 5 Dec 2026, mockup a09): plain intro, optional From / To on the PO date. Node twin: reports/suppliers.njk ?>
<div class="card page-wide">
  <h1>Supplier performance</h1>
  <p class="muted">How quickly each supplier signs our purchase orders and how often the goods are ready on time.</p>
  <details class="how-it-works">
    <summary>How it works</summary>
    <ul class="muted small">
      <li><strong>Average days to sign</strong>: from the day the supplier PO is made to the day its signature is confirmed.</li>
      <li><strong>On time</strong>: the order's packing date compared with the delivery date the PO asked for.</li>
      <li>Leave From and To empty to see all time; otherwise only the supplier POs made in that period count.</li>
    </ul>
  </details>
  <form method="get" action="/reports/suppliers" class="filter-row" style="display:flex;flex-wrap:wrap;gap:.6rem;align-items:flex-end;margin:.8rem 0">
    <label>From<input type="date" name="date_from" value="<?= htmlspecialchars($filters['dateFrom'] ?? '') ?>"></label>
    <label>To<input type="date" name="date_to" value="<?= htmlspecialchars($filters['dateTo'] ?? '') ?>"></label>
    <button type="submit" class="btn-sm">Run</button>
    <a class="btn-sm btn-secondary js-slow-download" data-loading-text="Exporting…" href="/reports/suppliers?<?= htmlspecialchars(http_build_query(array_filter(['date_from' => $filters['dateFrom'] ?? null, 'date_to' => $filters['dateTo'] ?? null]))) ?>&format=csv">Export CSV</a>
  </form>

  <div class="section">
    <div class="table-scroll"><table class="list">
      <tr><th>Supplier</th><th class="num">POs</th><th class="num">Signed</th><th class="num">Average days to sign</th><th class="num">Delivery tracked</th><th class="num">On time</th></tr>
      <?php foreach ($rows as $s): ?>
      <tr>
        <td><?= htmlspecialchars($s['supplier_name']) ?></td>
        <td class="num"><?= (int) $s['po_count'] ?></td>
        <td class="num"><?= (int) $s['signed_count'] ?></td>
        <td class="num"><?= $s['avg_signing_days'] !== null ? $s['avg_signing_days'] : '—' ?></td>
        <td class="num"><?= (int) $s['delivery_tracked_count'] ?></td>
        <td class="num"><?= $s['on_time_pct'] !== null ? $s['on_time_pct'] . '%' : '—' ?></td>
      </tr>
      <?php endforeach; ?>
      <?php if (empty($rows)): ?><tr><td colspan="6" class="muted">No supplier POs in this period. Supplier POs appear here once they are made on an order.</td></tr><?php endif; ?>
    </table></div>
  </div>
</div>
