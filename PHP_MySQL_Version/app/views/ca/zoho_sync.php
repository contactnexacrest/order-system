<?php // App redesign (owner "approve all", 5 Dec 2026, mockup a08): one-line intro, a status line (connected / last run /
      // errors) and a "Next step" line from data already on the page; plain words, setting keys only small and grey;
      // the rules in How it works. Node twin: zoho_sync.njk.
$__dt = static fn (?string $v): string => $v ? \App\Helpers\Dates::short($v) . ', ' . substr($v, 11, 5) : '';
$__pendingAll = (int) $pendingCount + (int) $purchasesPendingCount + (int) $benefitsPendingCount;
if (!$isEnabled) {
    $__next = 'ask an admin to fill in the Zoho Books settings and switch Zoho Books on (Admin → Settings → Zoho Books).';
} elseif ($startDate === null) {
    $__next = 'set the go-live date (Admin → Settings → Zoho Books); nothing is sent on the live server until it is set.';
} elseif ((int) $syncStatus['errors24h'] > 0) {
    $__next = 'read the errors in the sync log below, correct the record named there, then click Sync now.';
} elseif ($__pendingAll > 0) {
    $__next = 'click Sync now, or wait for the hourly sync, to send the ' . $__pendingAll . ' waiting record' . ($__pendingAll === 1 ? '' : 's') . '.';
} else {
    $__next = 'nothing to do — everything due has been sent.';
}
?>
<div class="card page-wide">
  <h1>Zoho Books sync</h1>
  <p class="muted">Sends the app's invoices, payments, bills, expenses and export benefits to Zoho Books, and brings in the expenses recorded there.</p>
  <p class="zoho-sync-status" data-zoho-status>
    <?= $isEnabled ? '<span class="badge badge-success">Connected</span>' : '<span class="badge badge-muted">Not set up</span>' ?>
    <span class="muted">Last run <?= $syncStatus['lastRun'] !== null ? htmlspecialchars($__dt((string) $syncStatus['lastRun'])) : 'never' ?> · <?= (int) $syncStatus['errors24h'] ?> error<?= (int) $syncStatus['errors24h'] === 1 ? '' : 's' ?> in the last 24 hours</span>
  </p>
  <p class="zoho-next-step"><strong>Next step:</strong> <?= htmlspecialchars($__next) ?></p>
  <details class="how-it-works">
    <summary>How it works</summary>
    <ul class="muted small">
      <li>One way, app → Zoho Books: approved Commercial Invoices and Debit Notes go as export invoices; settlement legs with a recorded INR actual go as customer payments and are applied to them (the advance is held until the Commercial Invoice is there); suppliers' and logistics partners' tax invoices, the payments made to them, the order expenses and the real paid order costs go as bills, vendor payments and expenses; money paid under an LC goes as a customer payment; received export benefits go as journals.</li>
      <li>One way, Zoho Books → app: expenses recorded in Zoho Books are brought in here (see <a href="/ca/expenses">Expenses</a>).</li>
      <li>It runs when you click <strong>Sync now</strong>, and every hour by itself. If Zoho Books is not set up, nothing is sent and the rest of the app works as usual.</li>
      <li>Only records dated on or after the go-live date go to Zoho Books; the CA books everything earlier as the opening position.</li>
    </ul>
  </details>

  <div class="section">
    <h2>Status</h2>
    <div class="kv-grid">
      <div><span class="k">Zoho Books</span><span class="v"><?= $isEnabled ? '<span class="badge badge-success">Connected</span>' : '<span class="badge badge-muted">Not set up</span>' ?></span></div>
      <div><span class="k">Go-live date</span><span class="v"><?= $startDate !== null ? htmlspecialchars(date('d M Y', strtotime($startDate))) : '<span class="muted">Not set</span>' ?><span class="cell-sub">Admin → Settings → Zoho Books · zoho_books_sync_start_date</span></span></div>
      <div><span class="k">Payments waiting to be sent</span><span class="v"><?= (int) $pendingCount ?></span></div>
      <div><span class="k">Payments held (not yet applied to an invoice)</span><span class="v"><?= (int) $heldCount ?></span></div>
      <div><span class="k">Bills, vendor payments, order expenses and costs waiting</span><span class="v"><?= (int) $purchasesPendingCount ?></span></div>
      <div><span class="k">Export benefits waiting</span><span class="v"><?= (int) $benefitsPendingCount ?></span></div>
      <?php if (!empty($apiUsage)): // D-239: this app's share of the Zoho API calls ?>
      <div><span class="k">Zoho API calls (this app)</span><span class="v zoho-api-usage">Zoho calls today: <?= (int) $apiUsage['today'] ?> of <?= (int) $apiUsage['daily_limit'] ?> · this minute: <?= (int) $apiUsage['minute'] ?> of <?= (int) $apiUsage['minute_limit'] ?><?php if ($apiUsage['exhausted']): ?> <span class="badge badge-danger">Paused: daily allowance used — resumes tomorrow</span><?php endif; ?> <span class="muted small">(<?= htmlspecialchars($apiUsage['environment']) ?> organisation; limits in Settings → Zoho Books; other Zoho apps of the company share Zoho's own limit)</span></span></div>
      <?php endif; ?>
      <?php if (!empty($waiting['enabled'])): // D-233 ?>
      <div><span class="k">Waiting for Zoho (all records)</span><span class="v"><span class="badge <?= (int) $waiting['total'] === 0 ? 'badge-success' : 'badge-warning' ?> zoho-waiting" data-zoho-waiting="<?= (int) $waiting['total'] ?>">Waiting for Zoho: <?= (int) $waiting['total'] ?></span><?php if ((int) $waiting['total'] > 0): ?> <span class="muted small"><?= htmlspecialchars(\App\Services\ZohoPendingService::summary($waiting['by_type'])) ?> — <?= \App\Services\ZohoPendingService::pausedText() ?? 'sent at the next sync (hourly, or Sync now)' ?>.</span><?php endif; ?></span></div>
      <?php endif; ?>
    </div>
    <form method="post" action="/ca/zoho-sync/run" style="margin-top:10px;">
      <?= \App\Helpers\Csrf::field() ?>
      <button type="submit" class="btn-sm">Sync now</button>
    </form>
    <?php $__cOn = \App\Services\ZohoMasterDataSync::clientsOn(); $__pOn = \App\Services\ZohoMasterDataSync::productsOn(); ?>
    <p class="muted small" style="margin-top:10px;">Clients to Zoho: <strong><?= $__cOn ? 'on' : 'off' ?></strong> &middot; Products to Zoho: <strong><?= $__pOn ? 'on' : 'off' ?></strong> (Admin &rarr; Settings &rarr; Zoho Books <span class="cell-sub" style="display:inline">zoho_sync_clients · zoho_sync_products</span>). One way, app &rarr; Zoho: new or changed clients and products go at the next sync; anything no longer active is marked inactive in Zoho, never deleted. A client goes once its first order has set its currency; products go with rate 0 &mdash; costs are never sent.</p>
    <?php if ($__cOn || $__pOn): ?>
    <form method="post" action="/ca/zoho-sync/repush-master-data" onsubmit="return confirm('Send every client and product to Zoho Books again at the next sync? Edits made directly in Zoho are overwritten with the app\'s values.');">
      <?= \App\Helpers\Csrf::field() ?>
      <button type="submit" class="btn-sm btn-secondary">Re-push all clients and products</button>
    </form>
    <?php endif; ?>
    <?php if (!empty($apiUsage)): // D-239: the last 7 days of this app's Zoho API calls ?>
    <h3 style="margin-top:14px;">Zoho API calls — last 7 days (this app)</h3>
    <p class="muted small">Every call counts — reads, the login token and sends. The scheduled sync waits when this minute's limit is reached; Sync now and the order buttons stop and say so. When the day's allowance is used, syncing pauses until midnight (India time). Zoho's own limit is shared with the company's other Zoho apps, so keep the allowance below it.</p>
    <table class="list zoho-api-history">
      <thead><tr><th>Day</th><th>Calls</th><th>Allowance</th></tr></thead>
      <tbody>
      <?php if ($apiUsage['history'] === []): ?>
        <tr><td colspan="3" class="muted">No Zoho calls in the last 7 days.</td></tr>
      <?php else: foreach ($apiUsage['history'] as $__d): ?>
        <tr><td><?= htmlspecialchars($__d['day']) ?></td><td><?= (int) $__d['calls'] ?></td><td><?= (int) $apiUsage['daily_limit'] ?></td></tr>
      <?php endforeach; endif; ?>
      </tbody>
    </table>
    <?php endif; ?>
  </div>

  <div class="section">
    <h2>Sync log</h2>
    <p class="muted small">Every sync attempt (Sync now or the hourly run), success or failure, is one row here — separate from the Audit Log.</p>
    <?php if (empty($log)): ?>
      <p class="muted">No sync attempts yet — they appear here after the first Sync now or hourly run.</p>
    <?php else: ?>
      <div class="table-scroll"><table class="list">
        <tr><th>When</th><th>Started by</th><th>Record</th><th>Status</th><th>Zoho reference</th><th>Message</th></tr>
        <?php foreach ($log as $row): ?>
        <tr>
          <td><?= htmlspecialchars($__dt((string) $row['created_at'])) ?></td>
          <td><?= htmlspecialchars(ucfirst((string) $row['triggered_by'])) ?><?= $row['triggered_by_name'] ? ' (' . htmlspecialchars($row['triggered_by_name']) . ')' : '' ?></td>
          <?php // Only rows about an order link to it; an imported expense (entity ca_expenses) is an expense, not an order. ?>
          <td><?php if (!$row['entity_id']): ?><span class="muted">—</span><?php elseif ($row['entity_type'] === 'ca_expenses'): ?><a href="/ca/expenses">Expense #<?= (int) $row['entity_id'] ?></a><?php elseif ($row['entity_type'] === 'import_shipment'): ?><a href="/import/<?= (int) $row['entity_id'] ?>">Import #<?= (int) $row['entity_id'] ?></a><?php elseif ($row['entity_type'] === 'merchant_deal'): ?><a href="/merchant/<?= (int) $row['entity_id'] ?>">Deal #<?= (int) $row['entity_id'] ?></a><?php else: ?><?= (\App\Services\OrderAccessService::currentUserMayOpenOrderId((int) $row['entity_id']) ? '<a href="/orders/' . (int) $row['entity_id'] . '">Order #' . (int) $row['entity_id'] . '</a>' : 'Order #' . (int) $row['entity_id']) . ($row['leg'] ? ' — ' . htmlspecialchars(\App\Services\ZohoInvoiceData::KIND_LABELS[$row['leg']] ?? ucfirst($row['leg'])) : '') ?><?php endif; ?></td>
          <td>
            <?php if ($row['status'] === 'success'): ?>
              <span class="badge badge-success">Success</span>
            <?php elseif ($row['status'] === 'error'): ?>
              <span class="badge badge-danger">Error</span>
            <?php else: ?>
              <span class="badge badge-muted">Skipped</span>
            <?php endif; ?>
          </td>
          <td><?= htmlspecialchars((string) ($row['zoho_reference'] ?? '—')) ?></td>
          <td class="muted small"><?= htmlspecialchars((string) ($row['message'] ?? '')) ?></td>
        </tr>
        <?php endforeach; ?>
      </table></div>
    <?php endif; ?>
  </div>
</div>
