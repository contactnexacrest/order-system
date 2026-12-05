<?php
// External QA report U-01: "CA: order pages" — the CA / Chartered
// Accountant role (ca_module_view, inr_actual_view only — "No
// order-management access" per its own seeded description) sees order
// references throughout this module; each one used to link straight to
// /orders/{id}, which requires manage_orders or view_orders (neither of
// which the CA role holds) and so 403'd. Computed inline here (rather
// than threaded through every CaController method) since it's the exact
// same self-contained pattern views/orders/show.php already uses for
// its own permission checks.
$__caViewOrdersUser = \App\Services\AuthService::currentUser();
$__caViewOrdersRoleId = $__caViewOrdersUser['role_id'] !== null ? (int) $__caViewOrdersUser['role_id'] : null;
$canViewOrders = \App\Services\PermissionService::can((int) $__caViewOrdersUser['id'], $__caViewOrdersRoleId, 'manage_orders')
    || \App\Services\PermissionService::can((int) $__caViewOrdersUser['id'], $__caViewOrdersRoleId, 'view_orders');
?>
<?php
// App redesign (owner "approve all", 5 Dec 2026, mockup a08): two tabs — Needs attention (the D-395 boxes and the
// link cards) and Register (summary, Find + financial year + show selects, 30 rows a page, 8 columns: the client
// under the order, FIRC and Zoho as badges in one Status column; dates as "04 Dec 2026"). Node twin: index.njk.
$__attnCount = count(array_filter($attention, static fn (array $b): bool => ($b['tone'] ?? 'ok') !== 'ok'));
$__dt = static function (?string $v): string {
    if ($v === null || $v === '') { return ''; }
    $t = substr($v, 11, 5);
    return \App\Helpers\Dates::short($v) . ($t !== '' && $t !== '00:00' ? ', ' . $t : '');
};
$__regQs = static function (array $over) use ($show, $registerQ, $registerFy): string {
    $p = array_filter(array_merge(['show' => $show !== 'all' ? $show : '', 'q' => $registerQ, 'fy' => $registerFy], $over), static fn ($x) => $x !== '' && $x !== null && $x !== 1);
    return '/ca' . ($p !== [] ? '?' . http_build_query($p) : '') . '#register';
};
?>
<div class="card page-wide">
  <h1>CA / Accounting</h1>
  <p class="muted">The accounting side of the business — separate from order stages; nothing here moves an order forward.</p>

  <div class="staff-tabs" data-page-tabs>
  <div class="tabs-nav" role="tablist">
    <button type="button" class="tab-btn" data-tab-target="ca-attention" aria-selected="true">Needs attention <span class="nav-badge"><?= (int) $__attnCount ?></span></button>
    <button type="button" class="tab-btn" data-tab-target="register" aria-selected="false">Register <span class="nav-badge"><?= (int) $summary['legs'] ?></span></button>
  </div>

  <div id="ca-attention" data-page-tab-panel>
  <?php // D-395 (20 Nov 2026, Option B): what needs doing first. Each box shows only to a person who may open the page it leads to. ?>
  <div class="ca-attention" data-ca-attention>
    <h2>Needs attention</h2>
    <div class="ca-attention-grid">
      <?php foreach ($attention as $box): ?>
      <div class="ca-att tone-<?= htmlspecialchars($box['tone']) ?>" data-ca-box="<?= htmlspecialchars($box['key']) ?>">
        <span class="ca-att-value"><?= htmlspecialchars($box['value']) ?></span>
        <span class="ca-att-label"><?= htmlspecialchars($box['label']) ?></span>
        <a class="btn-sm btn-secondary" href="<?= htmlspecialchars($box['href']) ?>"><?= htmlspecialchars($box['button']) ?> &rsaquo;</a>
      </div>
      <?php endforeach; ?>
    </div>
  </div>
  <div class="ca-cards">
    <div class="ca-card">
      <div class="ca-card-head"><span class="ca-ico" aria-hidden="true">&#8599;</span><h2>Revenue &amp; benefits</h2></div>
      <p class="muted small">Revenue by financial or calendar year, and the export-benefit claims (RoDTEP etc.) per order.</p>
      <div class="btn-row">
        <a class="btn btn-sm" href="/ca/reports">Revenue reports</a>
        <a class="btn-sm btn-secondary" href="/ca/export-benefits">Export benefits</a>
        <a class="btn-sm btn-secondary" href="/ca/gst-refunds">GST refunds (LUT)</a>
        <?php $__cu = \App\Services\AuthService::currentUser(); if ($__cu && \App\Services\PermissionService::can((int) $__cu['id'], $__cu['role_id'] !== null ? (int) $__cu['role_id'] : null, 'view_cafin')): ?>
          <a class="btn-sm btn-secondary" href="/ca/cafin-export">CAFIN export (CSV, all orders) <span class="badge badge-internal">management</span></a>
        <?php endif; ?>
      </div>
    </div>

    <div class="ca-card">
      <div class="ca-card-head"><span class="ca-ico" aria-hidden="true">%</span><h2>Expenses &amp; TDS</h2></div>
      <p class="muted small">Every recorded expense (ECGC, inspection, CHA, transport …) with its TDS, and the TDS payable by month.</p>
      <div class="btn-row">
        <a class="btn btn-sm" href="/ca/expenses">Expenses</a>
        <a class="btn-sm btn-secondary" href="/ca/tds-summary">TDS payable summary</a>
      </div>
    </div>

    <div class="ca-card">
      <div class="ca-card-head"><span class="ca-ico" aria-hidden="true">&#8644;</span><h2>Bank &amp; reconciliation</h2></div>
      <p class="muted small">Upload a bank statement and match its lines to receipts and expenses.</p>
      <div class="btn-row">
        <a class="btn btn-sm" href="/ca/bank-statement">Bank statement</a>
        <a class="btn-sm btn-secondary" href="/ca/reconciliation">Reconciliation</a>
      </div>
    </div>

    <?php if ($canManageCa): ?>
    <div class="ca-card">
      <div class="ca-card-head"><span class="ca-ico" aria-hidden="true">&#10227;</span><h2>Zoho Books &amp; year lock</h2></div>
      <p class="muted small">Send settlements and expenses to Zoho Books; lock a financial year once it is reconciled. Needs the CA Manage permission.</p>
      <div class="btn-row">
        <a class="btn btn-sm" href="/ca/zoho-sync">Zoho Books sync</a>
        <a class="btn-sm btn-secondary" href="/ca/fy-locks">Financial year lock</a>
      </div>
    </div>
    <?php endif; ?>
  </div>
  </div>

  <div class="section" id="register" data-page-tab-panel>
    <h2>INR settlement register</h2>
    <p class="muted small">Every advance, balance or freight leg marked cleared on an order: the INR actually credited, the forex gain or loss against the order's assumed rate, and its FIRC / eBRC proof.</p>
    <details class="how-it-works">
      <summary>How it works</summary>
      <ul class="muted small">
        <li>A leg appears here once it is marked cleared in the order's Payment Status section. The INR actually credited is recorded there by whoever holds the "Add/edit INR actual" permission.</li>
        <li>Until the INR credited is recorded, the amount at the recorded rate is shown as an estimate.</li>
        <li>The figures in the summary are for the whole register, whatever is chosen below.</li>
      </ul>
    </details>
    <div class="ca-summary" data-ca-summary>
      <div><strong><?= (int) $summary['legs'] ?></strong>legs cleared</div>
      <div><strong>&#8377;<?= \App\Helpers\MoneyFormat::indian($summary['inr_credited'], 2) ?></strong>INR credited</div>
      <div><strong class="<?= $summary['forex_net'] < 0 ? 'loss' : 'gain' ?>"><?= $summary['forex_known'] ? '&#8377;' . \App\Helpers\MoneyFormat::indian(abs($summary['forex_net']), 2) . ($summary['forex_net'] < 0 ? ' loss' : ' gain') : '—' ?></strong>forex, net</div>
      <div><strong class="<?= $summary['firc_pending'] > 0 ? 'bad' : '' ?>"><?= (int) $summary['firc_pending'] ?></strong>FIRC / eBRC pending</div>
      <div><strong><?= (int) $summary['not_in_zoho'] ?></strong>not yet in Zoho</div>
    </div>
    <form method="get" action="/ca#register" class="list-filters ca-filters" style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;margin:8px 0;">
      <input type="search" name="q" value="<?= htmlspecialchars($registerQ) ?>" placeholder="Find an order, client or FIRC — e.g. NC/SC/26" aria-label="Find an order, client or FIRC" style="width:auto;min-width:240px;">
      <select name="fy" aria-label="Financial year" onchange="this.form.submit()" style="width:auto;">
        <option value="">All financial years</option>
        <?php foreach ($fyOptions as $__fy): ?><option value="<?= htmlspecialchars($__fy) ?>"<?= $registerFy === $__fy ? ' selected' : '' ?>>FY <?= htmlspecialchars($__fy) ?></option><?php endforeach; ?>
      </select>
      <select name="show" aria-label="Show" onchange="this.form.submit()" style="width:auto;">
        <?php foreach (['all' => 'All legs (' . $summary['legs'] . ')', 'firc' => 'FIRC pending (' . $summary['firc_pending'] . ')', 'zoho' => 'Not in Zoho (' . $summary['not_in_zoho'] . ')', 'estimated' => 'Estimated only (' . $summary['estimated'] . ')'] as $__k => $__label): ?>
          <option value="<?= $__k ?>"<?= $show === $__k ? ' selected' : '' ?>><?= htmlspecialchars($__label) ?></option>
        <?php endforeach; ?>
      </select>
      <button type="submit" class="btn-sm btn-secondary">Find</button>
      <?php if ($show !== 'all' || $registerQ !== '' || $registerFy !== ''): ?><a class="btn-sm btn-secondary" href="/ca#register">Clear</a><?php endif; ?>
    </form>
    <?php if (empty($settlements)): ?>
      <p class="muted"><?= ($show === 'all' && $registerQ === '' && $registerFy === '') ? 'No settlement legs have been cleared yet. A leg appears here once it is marked cleared on an order.' : 'No leg matches this filter.' ?></p>
    <?php else: ?>
      <div class="table-scroll">
      <table class="list" id="ca-register-table">
        <tr><th>Order</th><th>Leg</th><th class="num">Foreign amount</th><th class="num">Exchange rate</th><th>Cleared on</th><th class="num">INR actual</th><th class="num">Forex gain/(loss)</th><th>FIRC / Zoho</th></tr>
        <?php foreach ($settlements as $s): ?>
        <tr>
          <td><?= \App\Services\OrderAccessService::currentUserMayOpenOrderId((int) $s['order_id']) ? '<a href="/orders/' . (int) $s['order_id'] . '">' . htmlspecialchars($s['buyer_inquiry_ref']) . '</a>' : htmlspecialchars($s['buyer_inquiry_ref']) ?>
            <span class="cell-sub"><?= htmlspecialchars($s['company_legal_name']) ?></span></td>
          <td><?= htmlspecialchars(\App\Repositories\CaRepository::legLabel($s['leg'])) ?></td>
          <td class="num"><?= $s['foreign_amount'] !== null ? htmlspecialchars($s['currency_code']) . ' ' . number_format((float) $s['foreign_amount'], 2) : '—' ?></td>
          <td class="num"><?= $s['exchange_rate'] !== null ? number_format((float) $s['exchange_rate'], 4) : '—' ?></td>
          <td><?= htmlspecialchars(\App\Helpers\Dates::short((string) $s['cleared_at'])) ?></td>
          <td class="num">
            <?php if ($s['inr_actual'] !== null): ?>
              &#8377;<?= \App\Helpers\MoneyFormat::indian((float) $s['inr_actual'], 2) ?>
              <?php if ($s['inr_actual_recorded_at'] !== null): ?>
                <span class="cell-sub"><?= htmlspecialchars($__dt((string) $s['inr_actual_recorded_at'])) ?><?php if ($s['inr_actual_recorded_by'] !== null): ?> by <?= htmlspecialchars($usersById[$s['inr_actual_recorded_by']] ?? ('User #' . $s['inr_actual_recorded_by'])) ?><?php endif; ?></span>
              <?php endif; ?>
            <?php elseif (($s['inr_estimated'] ?? null) !== null): // D-244: INR not known yet — the amount at the recorded rate ?>
              &#8377;<?= \App\Helpers\MoneyFormat::indian((float) $s['inr_estimated'], 2) ?>
              <span class="cell-sub">estimated at recorded rate — INR credited not recorded yet</span>
            <?php else: ?>
              <span class="muted">Not yet recorded</span>
            <?php endif; ?>
          </td>
          <td class="num">
            <?php $bankCharges = $s['bank_charges_inr'] ?? null; // D-244: rupees the bank kept, booked as Bank Charges ?>
            <?php if ($s['forex_gain_loss'] !== null && ($bankCharges === null || abs($s['forex_gain_loss']) >= 0.005)): ?>
              <span class="<?= $s['forex_gain_loss'] >= 0 ? '' : 'muted' ?>">&#8377;<?= \App\Helpers\MoneyFormat::indian(abs($s['forex_gain_loss']), 2) ?> <?= $s['forex_gain_loss'] >= 0 ? 'gain' : 'loss' ?></span>
            <?php endif; ?>
            <?php if ($bankCharges !== null): ?>
              <span class="cell-sub">&#8377;<?= \App\Helpers\MoneyFormat::indian((float) $bankCharges, 2) ?> bank charges</span>
            <?php elseif ($s['forex_gain_loss'] === null): ?>
              <span class="muted">—</span>
            <?php endif; ?>
          </td>
          <td>
            <?php if ($s['firc_reference'] !== null): ?>
              <span class="badge badge-success">FIRC <?= htmlspecialchars($s['firc_reference']) ?></span><span class="cell-sub"><?= htmlspecialchars(\App\Helpers\Dates::short((string) $s['firc_received_at'])) ?></span>
            <?php elseif ($s['firc_pending']): ?>
              <span class="badge badge-danger">FIRC pending — follow up</span>
            <?php else: ?>
              <span class="badge badge-muted">FIRC not recorded</span>
            <?php endif; ?>
            <span class="cell-sub">
            <?php if ($s['zoho_synced_at'] !== null): ?>
              <span class="badge badge-success">In Zoho</span> <?= htmlspecialchars($__dt((string) $s['zoho_synced_at'])) ?>
            <?php elseif ($s['inr_actual'] !== null): ?>
              <span class="badge badge-warning">Not sent to Zoho</span>
            <?php else: ?>
              Zoho —
            <?php endif; ?>
            </span>
          </td>
        </tr>
        <?php endforeach; ?>
      </table>
      </div>
      <?php if ($paging['pages'] > 1): ?>
      <p class="muted small ca-paging"><?= (int) $paging['from'] ?>–<?= (int) $paging['to'] ?> of <?= (int) $paging['total'] ?>
        <?php if ($paging['page'] > 1): ?> · <a href="<?= htmlspecialchars($__regQs(['page' => $paging['page'] - 1])) ?>">&lsaquo; Previous</a><?php endif; ?>
        <?php if ($paging['page'] < $paging['pages']): ?> · <a href="<?= htmlspecialchars($__regQs(['page' => $paging['page'] + 1])) ?>">Next &rsaquo;</a><?php endif; ?></p>
      <?php endif; ?>
    <?php endif; ?>
  </div>
  </div>
</div>
