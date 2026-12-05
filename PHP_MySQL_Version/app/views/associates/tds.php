<?php
use App\Helpers\Csrf;

/**
 * Owner decision 2 Nov 2026 (D-235): TDS on associate commission, by
 * financial-year quarter, with the challan Accounts deposited it with.
 * @var list<array> $rows, string $fyStart, string $fyLabel, ?int $quarter, bool $canEditChallan
 */
$__gross = 0.0;
$__tds = 0.0;
foreach ($rows as $r) {
    $__gross += (float) $r['paid_inr'] + (float) ($r['tds_inr'] ?? 0);
    $__tds += (float) ($r['tds_inr'] ?? 0);
}
$__fyYear = (int) substr($fyStart, 0, 4);
?>
<div class="card">
  <h1>TDS on associate commission</h1>
  <p class="muted">The TDS kept back from each associate payment, by quarter, with the challan it was deposited with.</p>
  <p class="related-pages">Related pages: <a href="/reports/associates">Associates report →</a> <a href="/settings/associate-tds">Associate TDS settings →</a></p>
  <details class="how-it-works"><summary>How it works</summary>
    <p>Deposit each month's TDS by the 7th of the next month (challan 281) and enter the challan here; file Form 26Q after each quarter (by 31 Jul, 31 Oct, 31 Jan, 31 May) and upload each associate's Form 16A on their Documents tab — they see it in their portal. The section, rate and threshold come from the Associate TDS settings.</p>
  </details>
  <form method="get" action="/associates/tds" class="filter-bar">
    <select name="fy" aria-label="Financial year">
        <?php for ($y = (int) date('Y') + 1; $y >= 2025; $y--): $v = sprintf('%04d-04-01', $y - 1); ?>
          <option value="<?= $v ?>"<?= $v === $fyStart ? ' selected' : '' ?>>FY <?= $y - 1 ?>-<?= substr((string) $y, 2) ?></option>
        <?php endfor; ?>
    </select>
    <select name="q" aria-label="Quarter">
        <option value="">Whole year</option>
        <?php foreach ([1 => 'Q1 Apr–Jun', 2 => 'Q2 Jul–Sep', 3 => 'Q3 Oct–Dec', 4 => 'Q4 Jan–Mar'] as $qk => $ql): ?>
          <option value="<?= $qk ?>"<?= $quarter === $qk ? ' selected' : '' ?>><?= $ql ?></option>
        <?php endforeach; ?>
    </select>
    <button type="submit" class="btn-sm">Show</button>
    <a class="btn-sm btn-secondary" href="/associates/tds?fy=<?= rawurlencode($fyStart) ?><?= $quarter !== null ? '&amp;q=' . $quarter : '' ?>&amp;format=csv">Download (CSV)</a>
  </form>
  <?php // Whole-app redesign (5 Dec 2026): 7 columns so Challan and Form 16A show at 1366px — quarter, PAN, order, section and reason fold into grey sub-lines; the challan form folds into "Enter challan…". ?>
  <div class="table-scroll"><table class="list" data-tds-register>
    <tr><th>Paid on</th><th>Associate</th><th class="num">Gross</th><th class="num">TDS</th><th class="num">Net paid</th><th>Challan</th><th>Form 16A</th></tr>
    <?php foreach ($rows as $r): $__sec = trim((string) ($r['tds_section'] ?? '') . ((float) ($r['tds_rate'] ?? 0) > 0 ? ' · ' . \App\Services\AssociateTds::pct((float) $r['tds_rate']) : ''), ' ·'); ?>
      <tr>
        <td><?= htmlspecialchars(\App\Helpers\Dates::short((string) $r['paid_on'])) ?><span class="cell-sub">Q<?= (int) $r['quarter'] ?></span></td>
        <td><a href="/associates/<?= (int) $r['associate_id'] ?>"><?= htmlspecialchars((string) $r['name']) ?></a>
          <span class="cell-sub">PAN <?= htmlspecialchars((string) ($r['pan'] ?: '—')) ?><?= $r['based_in'] !== 'india' ? ' · abroad, ' . htmlspecialchars((string) $r['country']) : '' ?> · <?= htmlspecialchars((string) ($r['buyer_inquiry_ref'] ?: $r['order_reference'])) ?></span></td>
        <td class="num">&#8377;<?= \App\Helpers\MoneyFormat::indian((float) $r['paid_inr'] + (float) ($r['tds_inr'] ?? 0), 2) ?></td>
        <td class="num">&#8377;<?= \App\Helpers\MoneyFormat::indian((float) ($r['tds_inr'] ?? 0), 2) ?><span class="cell-sub"><?= htmlspecialchars($__sec !== '' ? $__sec : '—') ?><?= !empty($r['tds_reason']) ? ' · ' . htmlspecialchars((string) $r['tds_reason']) : '' ?></span></td>
        <td class="num">&#8377;<?= \App\Helpers\MoneyFormat::indian((float) $r['paid_inr'], 2) ?></td>
        <td>
          <?php if ((float) ($r['tds_inr'] ?? 0) <= 0): ?>
            <span class="muted">—</span>
          <?php else: ?>
            <?= !empty($r['tds_challan_no']) ? htmlspecialchars((string) $r['tds_challan_no']) . (!empty($r['tds_challan_date']) ? '<span class="cell-sub">' . htmlspecialchars(\App\Helpers\Dates::short((string) $r['tds_challan_date'])) . '</span>' : '') : '<span class="badge badge-warning">Not yet deposited</span>' ?>
            <?php if ($canEditChallan): ?>
            <details class="row-challan"><summary class="btn-sm btn-secondary"><?= !empty($r['tds_challan_no']) ? 'Change…' : 'Enter challan…' ?></summary>
            <form method="post" action="/associates/tds/<?= (int) $r['id'] ?>/challan" style="display:flex;gap:4px;flex-wrap:wrap;margin-top:4px">
              <?= Csrf::field() ?>
              <input type="hidden" name="fy" value="<?= htmlspecialchars($fyStart) ?>">
              <input type="text" name="tds_challan_no" required minlength="5" maxlength="40" pattern="[0-9A-Za-z\/ \-]+" value="<?= htmlspecialchars((string) ($r['tds_challan_no'] ?? '')) ?>" placeholder="e.g. 0510308 07112026 00045" aria-label="Challan no. (BSR code, date, serial)" style="width:12em;max-width:100%">
              <input type="date" name="tds_challan_date" required min="<?= htmlspecialchars((string) $r['paid_on']) ?>" max="<?= date('Y-m-d') ?>" value="<?= htmlspecialchars((string) ($r['tds_challan_date'] ?? '')) ?>" aria-label="Challan date">
              <button type="submit" class="btn-sm">Save</button>
            </form>
            </details>
            <?php endif; ?>
          <?php endif; ?>
        </td>
        <td><?= (int) $r['form16a_count'] > 0 ? '<span class="badge badge-success">Uploaded</span>' : ((float) ($r['tds_inr'] ?? 0) > 0 ? '<span class="badge badge-warning">Not yet</span>' : '—') ?></td>
      </tr>
    <?php endforeach; ?>
    <?php if ($rows === []): ?><tr><td colspan="7" class="muted">No associate commission paid in <?= htmlspecialchars($fyLabel) ?><?= $quarter !== null ? ' Q' . $quarter : '' ?>. Payments appear here once marked paid on Payouts.</td></tr><?php endif; ?>
  </table></div>
  <p><strong>Total:</strong> gross &#8377;<?= \App\Helpers\MoneyFormat::indian($__gross, 2) ?> &middot; TDS &#8377;<?= \App\Helpers\MoneyFormat::indian($__tds, 2) ?> &middot; net paid &#8377;<?= \App\Helpers\MoneyFormat::indian($__gross - $__tds, 2) ?></p>
</div>