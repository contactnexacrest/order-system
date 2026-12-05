<?php use App\Helpers\Csrf; use App\Helpers\AuditWords;
// App audit 5 Dec 2026: h1 = the menu name; one plain line + How it works; dates "04 Dec 2026, 22:12"; navy Accept, red-outline Reject. ?>
<div class="card page-wide">
  <h1>PI-stage details</h1>
  <?php if (!empty($kanbanUser)): ?><div class="btn-row"><a class="btn-sm btn-secondary" href="/pi-intake-review">Switch to board view</a></div><?php endif; ?>
  <p class="muted">What buyers confirm on an order's PI-stage form. Accept to copy the confirmed details onto the client and the order before you generate the PI.</p>
  <details class="how-it-works"><summary>How it works</summary>
    <p>Each order's page can send the buyer a PI-stage form link. Accepting a reply overwrites the client's identity details (consignee, notify party, VAT / EORI, phone, confirmed contact and billing address) with what the buyer confirmed — these must match the official documents — and sets the order's Buyer PO ref if the buyer gave one.</p>
    <p>Everything else the buyer confirmed (payment terms, quotation acceptance, Incoterm, port, certificate of origin, changes and special requirements) stays on the reply for you to read before you generate the PI. Rejecting needs a reason.</p>
  </details>

  <div class="section">
    <h2>Waiting (<?= count($pending) ?>)</h2>
    <div class="table-scroll">
    <table class="list">
      <tr><th>Order</th><th>Company</th><th>Consignee</th><th>Confirmation</th><th>Submitted</th><th>Action</th></tr>
      <?php foreach ($pending as $s): ?>
      <tr>
        <td><a href="/orders/<?= (int) $s['order_id'] ?>"><?= htmlspecialchars($s['order_reference']) ?></a></td>
        <td><?= htmlspecialchars((string) ($s['company_legal_name'] ?? '')) ?><br><span class="muted small"><?= htmlspecialchars((string) ($s['contact_person'] ?? '')) ?> · <?= htmlspecialchars((string) ($s['email'] ?? '')) ?></span></td>
        <td><?= htmlspecialchars((string) $s['consignee_name']) ?><br><span class="muted small">Notify: <?= htmlspecialchars((string) ($s['notify_party'] ?: '—')) ?></span></td>
        <td>
          <span class="muted small">Incoterm: <?= htmlspecialchars((string) $s['incoterm_confirmed']) ?></span><br>
          <span class="muted small">Port: <?= htmlspecialchars((string) $s['port_of_discharge_text']) ?></span><br>
          <span class="muted small"><?= htmlspecialchars((string) $s['quotation_acceptance_reference']) ?></span><br>
          <span class="muted small"><?= htmlspecialchars((string) $s['payment_terms_confirmation']) ?></span>
          <?php if ($s['changes_from_quotation']): ?><br><span class="muted small">Changes: <?= htmlspecialchars((string) $s['changes_from_quotation']) ?></span><?php endif; ?>
          <?php if ($s['buyer_po_ref']): ?><br><span class="muted small">Buyer PO: <?= htmlspecialchars((string) $s['buyer_po_ref']) ?></span><?php endif; ?>
        </td>
        <td class="nowrap"><?= htmlspecialchars(AuditWords::when((string) $s['submitted_at'])) ?></td>
        <td>
          <form method="post" action="/pi-intake-review/<?= (int) $s['id'] ?>/accept" style="display:inline" onsubmit="return confirm('Accept and apply these details to the client and order?');">
            <?= Csrf::field() ?>
            <button type="submit" class="btn-sm">Accept &amp; Apply</button>
          </form>
          <form method="post" action="/pi-intake-review/<?= (int) $s['id'] ?>/reject" style="display:inline" onsubmit="return confirm('Reject this PI-stage submission?');">
            <?= Csrf::field() ?>
            <input type="text" name="reason" placeholder="Reason — e.g. Wrong consignee" required style="width:200px" aria-label="Reason for rejecting">
            <button type="submit" class="btn-sm btn-danger-outline">Reject</button>
          </form>
        </td>
      </tr>
      <?php endforeach; ?>
      <?php if (empty($pending)): ?>
        <tr><td colspan="6" class="muted">No replies waiting. When a buyer sends the PI-stage form from an order's link, the reply appears here.</td></tr>
      <?php endif; ?>
    </table>
    </div>
  </div>

  <div class="section">
    <h2>Recently resolved</h2>
    <div class="table-scroll">
    <table class="list">
      <tr><th>Order</th><th>Company</th><th>Status</th><th>Resolved by</th><th>When</th><th>Result</th></tr>
      <?php foreach ($resolved as $s): ?>
      <tr>
        <td><a href="/orders/<?= (int) $s['order_id'] ?>"><?= htmlspecialchars($s['order_reference']) ?></a></td>
        <td><?= htmlspecialchars($s['company_legal_name'] ?? $s['client_company_legal_name']) ?></td>
        <td><?= htmlspecialchars(ucfirst($s['status'])) ?></td>
        <td><?= htmlspecialchars($s['reviewed_by_name'] ?? '—') ?></td>
        <td class="nowrap"><?= htmlspecialchars(AuditWords::when((string) $s['reviewed_at'])) ?></td>
        <td><?= $s['status'] === 'rejected' ? htmlspecialchars($s['rejection_reason'] ?? '') : '—' ?></td>
      </tr>
      <?php endforeach; ?>
      <?php if (empty($resolved)): ?>
        <tr><td colspan="6" class="muted">No resolved replies yet. A reply you accept or reject moves here.</td></tr>
      <?php endif; ?>
    </table>
    </div>
  </div>
</div>
