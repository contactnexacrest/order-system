<?php
use App\Helpers\AuditWords;
use App\Helpers\Dates;
use App\Helpers\Mask;
// Redesign (owner "approve all", 5 Dec 2026, mockup a09): document names instead of codes, status badges, dates in words.
$__orderStatus = ['active' => ['Active', 'badge-success'], 'shipped_docs_sent' => ['Shipped, documents sent', 'badge-success'], 'complete' => ['Complete', 'badge-muted'],
    'disputed' => ['Disputed', 'badge-danger'], 'lost' => ['Lost', 'badge-muted'], 'cancelled' => ['Cancelled', 'badge-muted']];
$__docStatus = ['draft' => ['Draft', 'badge-muted'], 'in_review' => ['In review', 'badge-warning'], 'approved' => ['Approved', 'badge-success'],
    'sent' => ['Sent', 'badge-success'], 'superseded' => ['Superseded', 'badge-muted']];
$__badge = static function (array $map, ?string $key): string {
    [$label, $class] = $map[(string) $key] ?? [ucfirst(str_replace('_', ' ', (string) $key)), 'badge-muted'];
    return '<span class="badge ' . $class . '">' . htmlspecialchars($label) . '</span>';
};
$__day = static fn ($v): string => $v ? Dates::short((string) $v) : '—';
?>
<div class="card page-wide">
  <h1>Client report — <?= htmlspecialchars($client['company_legal_name']) ?></h1>
  <p class="muted">Buyer inquiry ref: <strong><?= htmlspecialchars($client['client_unique_number']) ?></strong></p>
  <div class="btn-row">
    <a class="btn-sm btn-secondary js-slow-download" data-loading-text="Exporting…" href="/reports/client/<?= (int) $client['id'] ?>?format=csv">Export orders CSV</a>
    <a class="btn-sm btn-secondary" href="/clients/<?= (int) $client['id'] ?>">View client</a>
  </div>

  <div class="section">
    <h2>Totals</h2>
    <p class="muted small">Totals are broken down by currency — a client's orders can be in different currencies, so a single combined number would be meaningless.</p>
    <div class="kv-grid">
      <div>
        <span class="k">Total FOB value (all orders)</span>
        <span class="v">
          <?php if (empty($total_fob_value_by_currency)): ?>—<?php else: ?>
            <?php foreach ($total_fob_value_by_currency as $cc => $amt): ?>
              <?= htmlspecialchars($cc) ?> <?= number_format($amt, 2) ?><br>
            <?php endforeach; ?>
          <?php endif; ?>
        </span>
      </div>
      <?php if ($seesPayments): /* D-498: only for who may see buyer payments (D-497) */ ?>
      <div>
        <span class="k">Total payments cleared</span>
        <span class="v">
          <?php if (empty($total_cleared_by_currency)): ?>—<?php else: ?>
            <?php foreach ($total_cleared_by_currency as $cc => $amt): ?>
              <?= htmlspecialchars($cc) ?> <?= number_format($amt, 2) ?><br>
            <?php endforeach; ?>
          <?php endif; ?>
        </span>
      </div>
      <?php endif; ?>
      <div><span class="k">Orders</span><span class="v"><?= count($orders) ?></span></div>
      <div><span class="k">Contact e-mail</span><span class="v"><?= $canViewFullEmail ? htmlspecialchars($client['email'] ?? '—') : htmlspecialchars(Mask::email($client['email'] ?? null)) ?></span></div>
    </div>
  </div>

  <div class="section">
    <h2>Order history</h2>
    <div class="table-scroll"><table class="list">
      <tr><th>Order</th><th>Status</th><th>Stage</th><th>Incoterm</th><th>Currency</th><th>Created</th><th></th></tr>
      <?php foreach ($orders as $o): ?>
      <tr>
        <td><?= htmlspecialchars($o['order_reference']) ?></td>
        <td><?= $__badge($__orderStatus, $o['status']) ?></td>
        <td><?= htmlspecialchars($o['current_stage_name'] ?? 'Quotation') ?></td>
        <td><?= htmlspecialchars($o['incoterm_code']) ?></td>
        <td><?= htmlspecialchars($o['currency_code']) ?></td>
        <td class="nowrap"><?= $__day($o['created_at']) ?></td>
        <td><a href="/orders/<?= (int) $o['id'] ?>">View</a> · <a href="/reports/order/<?= (int) $o['id'] ?>">Full report</a></td>
      </tr>
      <?php endforeach; ?>
      <?php if (empty($orders)): ?><tr><td colspan="7" class="muted">No orders yet.</td></tr><?php endif; ?>
    </table></div>
  </div>

  <div class="section">
    <h2>Documents (all orders)</h2>
    <div class="table-scroll"><table class="list">
      <tr><th>Document</th><th>Reference</th><th>Revision</th><th>Status</th><th>Made on</th></tr>
      <?php foreach ($documents as $d): ?>
      <tr>
        <td><?= htmlspecialchars((string) ($d['type_name'] ?? $d['type_code'])) ?></td>
        <td><?= htmlspecialchars($d['document_reference'] ?? '—') ?></td>
        <td><?= (int) $d['revision_number'] ?></td>
        <td><?= $__badge($__docStatus, $d['status']) ?></td>
        <td class="nowrap"><?= htmlspecialchars(AuditWords::when((string) $d['generated_at'])) ?></td>
      </tr>
      <?php endforeach; ?>
      <?php if (empty($documents)): ?><tr><td colspan="5" class="muted">No documents yet.</td></tr><?php endif; ?>
    </table></div>
  </div>

  <?php if ($seesPayments): ?>
  <div class="section" data-testid="client-report-payments">
    <h2>Payments</h2>
    <div class="table-scroll"><table class="list">
      <tr><th>Currency</th><th>Advance</th><th>Advance cleared</th><th>Balance</th><th>Balance cleared</th><th>Freight</th><th>Freight cleared</th></tr>
      <?php foreach ($payments as $p): ?>
      <tr>
        <td><?= htmlspecialchars($p['currency_code']) ?></td>
        <td><?= $p['advance_amount'] !== null ? number_format((float) $p['advance_amount'], 2) : '—' ?></td>
        <td class="nowrap"><?= $__day($p['advance_cleared_at'] ?? null) ?></td>
        <td><?= $p['balance_amount'] !== null ? number_format((float) $p['balance_amount'], 2) : '—' ?></td>
        <td class="nowrap"><?= $__day($p['balance_cleared_at'] ?? null) ?></td>
        <td><?= $p['freight_amount'] !== null ? number_format((float) $p['freight_amount'], 2) : '—' ?></td>
        <td class="nowrap"><?= $__day($p['freight_cleared_at'] ?? null) ?></td>
      </tr>
      <?php endforeach; ?>
      <?php if (empty($payments)): ?><tr><td colspan="7" class="muted">No payment records yet.</td></tr><?php endif; ?>
    </table></div>
  </div>
  <?php endif; ?>

  <div class="section">
    <h2>Products (all orders)</h2>
    <div class="table-scroll"><table class="list">
      <tr><th>Description</th><th>Qty</th><th>Unit</th><th>Unit price</th><th>FOB value</th><th>Currency</th></tr>
      <?php foreach ($products as $p): ?>
      <tr>
        <td><?= htmlspecialchars($p['description']) ?></td>
        <td><?= $p['quantity_is_tbc'] ? 'To be confirmed' : rtrim(rtrim(number_format((float) $p['quantity'], 3), '0'), '.') ?></td>
        <td><?= htmlspecialchars($p['unit'] ?? '—') ?></td>
        <td><?= $p['unit_price'] !== null ? number_format((float) $p['unit_price'], 2) : '—' ?></td>
        <td><?= $p['fob_value'] !== null ? number_format((float) $p['fob_value'], 2) : '—' ?></td>
        <td><?= htmlspecialchars($p['currency_code']) ?></td>
      </tr>
      <?php endforeach; ?>
      <?php if (empty($products)): ?><tr><td colspan="6" class="muted">No product lines yet.</td></tr><?php endif; ?>
    </table></div>
  </div>
</div>
