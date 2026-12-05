<div class="card page-wide">
  <?php // App redesign (owner "approve all", 5 Dec 2026, mockup a08): the claims list first; "+ Record claim" (navy) opens the form; amounts in ₹ with Indian grouping; dates "04 Dec 2026". Node twin: export_benefits.njk. ?>
  <h1>Government export benefits</h1>
  <p class="muted">RoDTEP and other export incentives claimed against a shipping bill, and what the government has paid.</p>
  <details class="how-it-works">
    <summary>How it works</summary>
    <ul class="muted small">
      <li>Unlike Expenses, this is money owed <strong>to</strong> the company by the government, so it is entered here (it does not come from Zoho Books).</li>
      <li>Record the claim when it is filed; when the money or e-scrip arrives, fill in the amount, the date and the bank UTR / e-scrip no. on its row and click <strong>Mark received</strong>.</li>
      <li>Export benefits are credited in rupees (₹).</li>
    </ul>
  </details>

  <p class="ca-totals">Claimed: <strong>&#8377;<?= \App\Helpers\MoneyFormat::indian((float) $totalClaimed, 2) ?></strong> &middot; Received: <strong>&#8377;<?= \App\Helpers\MoneyFormat::indian((float) $totalReceived, 2) ?></strong> &middot; Outstanding: <strong>&#8377;<?= \App\Helpers\MoneyFormat::indian((float) $totalClaimed - (float) $totalReceived, 2) ?></strong></p>

  <div class="section">
    <h2>Claims</h2>
    <?php $__canRecord = \App\Helpers\PermittedLinks::currentUserHas('inr_actual_edit'); // QA Round 5, R5-20: the route needs inr_actual_edit ?>
    <div class="btn-row">
      <?php if ($__canRecord): ?><a href="#record-claim" class="btn-sm" data-open-details="record-claim">+ Record claim</a><?php endif; ?>
      <a class="btn-sm btn-secondary js-slow-download" data-loading-text="Exporting…" href="/ca/export-benefits?format=csv">Export CSV</a>
    </div>
    <?php if ($__canRecord): ?>
    <details class="add-offer-panel" id="record-claim">
      <summary>Record a claim</summary>
    <form method="post" action="/ca/export-benefits">
      <?= \App\Helpers\Csrf::field() ?>
      <div class="field-grid">
        <label>Scheme
          <select name="scheme_name" required>
            <option value="">Choose…</option>
            <?php foreach ($schemeOptions as $opt): ?>
              <option value="<?= htmlspecialchars($opt['option_value']) ?>" <?= $opt['is_default'] ? 'selected' : '' ?>><?= htmlspecialchars($opt['option_value']) ?></option>
            <?php endforeach; ?>
          </select>
        </label>
        <label>Order reference (optional)
          <input type="text" name="order_reference" placeholder="e.g. NC/2026/0042" maxlength="60">
        </label>
        <label>Shipping bill / scroll no. (optional)
          <input type="text" name="reference_number" placeholder="e.g., SB-2026-00417" maxlength="100">
        </label>
        <label>Claimed amount (₹)
          <input type="number" step="0.01" min="0.01" name="claimed_amount" placeholder="e.g., 15000.00" required>
        </label>
        <p class="muted small">Currency: INR (₹) — export benefits are credited in rupees.</p>
        <label>Claim date
          <input type="date" name="claimed_at" required>
        </label>
        <label class="full">Notes (optional)
          <input type="text" name="notes" placeholder="Any extra context for this claim" style="width:100%;">
        </label>
      </div>
      <div class="btn-row"><button type="submit">Record claim</button> <a href="/ca/export-benefits" class="btn-sm btn-secondary">Cancel</a></div>
    </form>
    </details>
    <?php endif; ?>
    <?php if (empty($benefits)): ?>
      <p class="muted">No claims recorded yet<?= $__canRecord ? ' — record the first one with "+ Record claim".' : '.' ?></p>
    <?php else: ?>
      <div class="table-scroll"><table class="list">
        <tr><th>Claimed</th><th>Scheme</th><th>Order</th><th>Reference</th><th class="num">Claimed amount</th><th>Received</th><th>Status</th></tr>
        <?php foreach ($benefits as $b): ?>
        <tr>
          <td><?= htmlspecialchars(\App\Helpers\Dates::short((string) $b['claimed_at'])) ?></td>
          <td><?= htmlspecialchars($b['scheme_name']) ?></td>
          <td><?= $b['order_id'] === null ? '<span class="muted">—</span>' : (\App\Services\OrderAccessService::currentUserMayOpenOrderId((int) $b['order_id']) ? '<a href="/orders/' . (int) $b['order_id'] . '">' . htmlspecialchars($b['order_reference']) . '</a>' : htmlspecialchars($b['order_reference'])) ?></td>
          <td class="muted small"><?= htmlspecialchars((string) ($b['reference_number'] ?? '—')) ?></td>
          <td class="num"><?= $b['currency_code'] === 'INR' ? '&#8377;' . \App\Helpers\MoneyFormat::indian((float) $b['claimed_amount'], 2) : htmlspecialchars($b['currency_code']) . ' ' . number_format((float) $b['claimed_amount'], 2) ?></td>
          <td>
            <?php if ($b['received_amount'] !== null): ?>
              <?= $b['currency_code'] === 'INR' ? '&#8377;' . \App\Helpers\MoneyFormat::indian((float) $b['received_amount'], 2) : htmlspecialchars($b['currency_code']) . ' ' . number_format((float) $b['received_amount'], 2) ?>
              <span class="cell-sub"><?= htmlspecialchars(\App\Helpers\Dates::short((string) $b['received_at'])) ?></span>
            <?php else: ?>
              <?php $benefitLockMessage = \App\Repositories\CaFyLockRepository::lockMessageForDate($b['claimed_at']); ?>
              <?php if ($benefitLockMessage === null || $canOverrideFyLock): ?>
                <?php if ($benefitLockMessage !== null): ?>
                  <span class="muted small" style="display:block;">&#9888; <?= htmlspecialchars($benefitLockMessage) ?> Saving will log an override.</span>
                <?php endif; ?>
                <form method="post" action="/ca/export-benefits/<?= (int) $b['id'] ?>/mark-received" style="display:flex; gap:6px; align-items:center; flex-wrap:wrap;">
                  <?= \App\Helpers\Csrf::field() ?>
                  <input type="number" step="0.01" min="0" name="received_amount" placeholder="Amount" required style="width:100px;" aria-label="Amount">
                  <input type="date" name="received_at" required aria-label="Received at">
                  <input type="text" name="received_reference" required minlength="4" maxlength="100" pattern="[A-Za-z0-9][A-Za-z0-9 .\/_#:\(\)\-]*" placeholder="Credited by: bank UTR / e-scrip no." aria-label="How it was credited (bank UTR / e-scrip no.)" title="Bank UTR for cash, e-scrip no. for RoDTEP / RoSCTL" style="width:200px;">
                  <button type="submit" class="btn-sm">Mark received</button>
                </form>
              <?php else: ?>
                <span class="muted small">Pending — <?= htmlspecialchars($benefitLockMessage) ?></span>
              <?php endif; ?>
            <?php endif; ?>
          </td>
          <td><?= $b['received_amount'] !== null ? '<span class="badge badge-success">Received</span>' : '<span class="badge badge-warning">Claimed</span>' ?></td>
        </tr>
        <?php endforeach; ?>
      </table></div>
    <?php endif; ?>
  </div>
</div>
