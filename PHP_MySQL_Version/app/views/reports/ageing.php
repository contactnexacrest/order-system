<?php use App\Helpers\Dates; ?>
<div class="card page-wide">
  <h1>Debtors / receivables ageing</h1>
  <p class="muted">Every payment not yet cleared — advance, balance or freight — grouped by how overdue it is.</p>
  <details class="how-it-works">
    <summary>How it works</summary>
    <ul class="muted small">
      <li>Advance and freight count as overdue from the date the order was created (they are due promptly once invoiced).</li>
      <li>The balance uses its own due date when one is set.</li>
    </ul>
  </details>
  <div class="btn-row">
    <a class="btn-sm btn-secondary js-slow-download" data-loading-text="Exporting…" href="/reports/ageing?format=csv">Export CSV</a>
  </div>

  <div class="section">
    <h2>Summary by age</h2>
    <div class="table-scroll"><table class="list">
      <tr><th>How overdue</th><th>Outstanding (by currency)</th></tr>
      <?php foreach ($buckets as $bucket): ?>
        <tr>
          <td><?= htmlspecialchars($bucket) ?></td>
          <td>
            <?php if (empty($by_bucket[$bucket])): ?>
              <span class="muted">—</span>
            <?php else: ?>
              <?php foreach ($by_bucket[$bucket] as $cc => $total): ?>
                <?= htmlspecialchars($cc) ?> <?= number_format($total, 2) ?><br>
              <?php endforeach; ?>
            <?php endif; ?>
          </td>
        </tr>
      <?php endforeach; ?>
    </table></div>
  </div>

  <div class="section">
    <h2>Outstanding payments (oldest first)</h2>
    <div class="table-scroll"><table class="list">
      <tr><th>Order</th><th>Client</th><th>Payment</th><th>Currency</th><th class="num">Amount</th><th>Due date</th><th class="num">Days overdue</th><th>How overdue</th></tr>
      <?php foreach ($rows as $r): ?>
      <tr>
        <td><a href="/orders/<?= (int) $r['order_id'] ?>"><?= htmlspecialchars($r['order_reference']) ?></a></td>
        <td><?= htmlspecialchars($r['company_legal_name']) ?></td>
        <td><?= htmlspecialchars(ucfirst((string) $r['leg'])) ?></td>
        <td><?= htmlspecialchars($r['currency_code']) ?></td>
        <td class="num"><?= number_format($r['amount'], 2) ?></td>
        <td class="nowrap"><?= htmlspecialchars($r['due_date'] ? Dates::short((string) $r['due_date']) : '—') ?></td>
        <td class="num"><?= (int) $r['days_overdue'] ?></td>
        <td><?= htmlspecialchars($r['bucket']) ?></td>
      </tr>
      <?php endforeach; ?>
      <?php if (empty($rows)): ?><tr><td colspan="8" class="muted">Nothing outstanding — every invoiced leg has been cleared.</td></tr><?php endif; ?>
    </table></div>
  </div>
</div>
