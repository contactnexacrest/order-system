<?php
use App\Helpers\Csrf;
use App\Services\OrderLinePricing;

/**
 * Owner decision D-245 P2: the MD approves one order line's price below the floor (D-440: an associate's extra
 * discount comes out of their commission on this line, never below 0)
 * (never below the minimum price). In: $order, $line, $ctx, $check, $effect.
 * Node twin: views/orders/price_approval.njk.
 */
$__f = $check['figures'];
$__ref = (string) ($order['order_reference'] ?? ('#' . (int) $order['id']));
?>
<div class="container">
  <p><a href="/orders/<?= (int) $order['id'] ?>#price-check" data-focus-link>&larr; Back to order <?= htmlspecialchars($__ref) ?></a></p>
  <div class="section">
    <h1><?= $check['status'] === OrderLinePricing::CBM_CALCULATED ? 'Approve a price from a worked-out CBM price' : 'Approve a price below the floor' ?></h1>
    <p class="muted">Order <?= htmlspecialchars($__ref) ?> · line <?= (int) $line['line_no'] ?> · sold by <?= htmlspecialchars((string) $ctx['label']) ?></p>
    <table class="list">
      <tr><td>Product line</td><td><?= htmlspecialchars((string) $line['description']) ?><?= $line['quantity'] !== null ? ' × ' . htmlspecialchars(rtrim(rtrim((string) $line['quantity'], '0'), '.')) . ' ' . htmlspecialchars((string) ($line['unit'] ?? '')) : '' ?></td></tr>
      <tr><td>Asked price</td><td><strong>USD <?= number_format((float) $line['unit_price'], 2) ?></strong></td></tr>
      <?php if (!empty($check['cbm_reason'])): // Owner decision D-338 (2b) ?>
        <tr><td>Reason</td><td><strong><?= htmlspecialchars((string) $check['cbm_reason']) ?></strong></td></tr>
      <?php endif; ?>
      <?php if ($__f !== null): ?>
        <tr><td>Lowest price for this order (floor)</td><td>USD <?= number_format((float) $__f['floor'], 2) ?><?= $effect['short_per_unit'] > 0 ? ' <span class="muted">(short by USD ' . number_format((float) $effect['short_per_unit'], 2) . ' per unit)</span>' : '' ?></td></tr>
        <tr><td>Staff floor</td><td>USD <?= number_format((float) $__f['staff_floor'], 2) ?></td></tr>
        <tr><td>Minimum price (never below)</td><td>USD <?= number_format((float) $__f['minimum'], 2) ?></td></tr>
        <tr><td>Margin at the asked price</td><td><?= $effect['margin_pct'] !== null ? number_format((float) $effect['margin_pct'], 1) . '%' : '—' ?> <span class="muted">(minimum <?= htmlspecialchars(rtrim(rtrim(number_format((float) $__f['margin_pct'], 2), '0'), '.')) ?>%)</span></td></tr>
        <tr><td>Team incentive on this line</td><td>
          <?php if ($effect['reserve_line'] !== null): ?>
            USD <?= number_format((float) $effect['reserve_line'], 2) ?> → <strong>USD <?= number_format((float) $effect['after_line'], 2) ?></strong>
          <?php else: ?>
            USD <?= number_format((float) $effect['reserve_per_unit'], 2) ?> → <strong>USD <?= number_format((float) $effect['reserve_per_unit'] - (float) $effect['cut_per_unit'], 2) ?></strong> per unit
          <?php endif; ?>
        </td></tr>
        <?php if (!empty($effect['associate'])): $__a = $effect['associate']; // D-440 ?>
          <tr data-commission-effect><td>Associate commission on this line</td><td>
            <?php if ($__a['at_floor_line'] !== null): ?>
              USD <?= number_format((float) $__a['at_floor_line'], 2) ?> at the lowest price − USD <?= number_format((float) $__a['extra_line'], 2) ?> extra discount → <strong>USD <?= number_format((float) $__a['after_line'], 2) ?></strong>
            <?php else: ?>
              USD <?= number_format((float) $__a['at_floor_unit'], 2) ?> → <strong>USD <?= number_format((float) $__a['after_unit'], 2) ?></strong> per unit
            <?php endif; ?>
            <span class="muted">(never below 0; only this line of this order)</span>
          </td></tr>
        <?php endif; ?>
      <?php else: ?>
        <tr><td>Price check</td><td><?= htmlspecialchars((string) $check['note']) ?></td></tr>
      <?php endif; ?>
    </table>

    <?php if ($check['status'] === OrderLinePricing::BELOW_MINIMUM): ?>
      <p class="notice notice-error">⛔ USD <?= number_format((float) $line['unit_price'], 2) ?> is below the minimum price of USD <?= number_format((float) $__f['minimum'], 2) ?>. Nobody can approve it, not even the MD. To sell lower, change the product's margin (Products → pricing) — that change is logged.</p>
    <?php elseif (in_array($check['status'], OrderLinePricing::APPROVABLE, true)): ?>
      <form method="post" action="/orders/<?= (int) $order['id'] ?>/products/<?= (int) $line['id'] ?>/price-approval">
        <?= Csrf::field() ?>
        <?php $__sw = $switch ?? null; $__l = $loss ?? null; // D-441 (mockup B6) ?>
        <?php if ($__sw !== null): ?>
          <fieldset data-market-switch><legend>How to approve</legend>
            <label class="checkbox-label"><input type="radio" name="how" value="switch" checked> <b>Switch line <?= (int) $line['line_no'] ?> to the <?= htmlspecialchars($__sw['name']) ?> market</b> — its range (lowest <?= number_format($__sw['floor'], 2) ?> · quote <?= number_format($__sw['quote'], 2) ?> · minimum <?= number_format($__sw['minimum'], 2) ?>) holds the asked <?= number_format((float) $line['unit_price'], 2) ?>; commission and team incentive are then worked out from that market.</label>
            <input type="hidden" name="switch_market" value="<?= htmlspecialchars($__sw['code']) ?>">
            <label class="checkbox-label"><input type="radio" name="how" value="approve"> Keep this market and approve below the lowest price (D-440: the difference comes out of the commission on this line)</label>
            <p class="help-line">A cheaper market goes with the grade / selection actually shipped — set it in the line's specification so the documents state it as shipped (D-441).</p>
          </fieldset>
        <?php endif; ?>
        <?php if ($__l !== null): ?>
          <table class="list" data-loss-box>
            <caption><b>If you approve this price</b> <small class="muted">(line <?= (int) $line['line_no'] ?>, USD)</small></caption>
            <tr><th></th><th class="num">At the normal price (<?= number_format($__l['normal_price'], 2) ?>)</th><th class="num">At <?= number_format($__l['asked_price'], 2) ?><?= $__l['switched'] ? ' (' . htmlspecialchars($__sw['name']) . ')' : '' ?></th><th class="num">Difference</th></tr>
            <?php if ($__l['commission'] !== null): ?><tr><td>Associate commission</td><td class="num"><?= number_format($__l['commission'][0], 2) ?></td><td class="num"><?= number_format($__l['commission'][1], 2) ?></td><td class="num"><?= number_format($__l['commission'][1] - $__l['commission'][0], 2) ?></td></tr><?php endif; ?>
            <tr><td>Team incentive reserve</td><td class="num"><?= number_format($__l['reserve'][0], 2) ?></td><td class="num"><?= number_format($__l['reserve'][1], 2) ?></td><td class="num"><?= number_format($__l['reserve'][1] - $__l['reserve'][0], 2) ?></td></tr>
            <tr><td>Company profit</td><td class="num"><?= number_format($__l['profit'][0], 2) ?></td><td class="num"><?= number_format($__l['profit'][1], 2) ?></td><td class="num"><?= number_format($__l['profit'][1] - $__l['profit'][0], 2) ?></td></tr>
            <?php // D-493 (owner 4 Dec 2026): the margin at each price, and how much of the market's uplift is given up.
            $__m1 = static fn (?float $v): string => $v === null ? '—' : number_format($v, 1) . '%'; ?>
            <tr data-loss-margin><td>Margin <small class="muted">(price − cost) ÷ price</small></td><td class="num"><?= $__m1($__l['margin'][0]) ?></td><td class="num"><?= $__m1($__l['margin'][1]) ?></td><td class="num"><?= $__l['margin'][0] !== null && $__l['margin'][1] !== null ? number_format($__l['margin'][1] - $__l['margin'][0], 1) . ' pts' : '' ?></td></tr>
            <?php if ($__l['uplift'] !== null): ?><tr data-loss-uplift><td><?= htmlspecialchars($__l['uplift']['market']) ?> uplift given up <small class="muted">(per unit; the market's price − the Standard price = <?= number_format($__l['uplift']['per_unit'], 2) ?>)</small></td><td class="num">0.00</td><td class="num"><?= number_format($__l['uplift']['given_up'], 2) ?></td><td class="num"><?= $__l['uplift']['per_unit'] > 0 ? number_format($__l['uplift']['given_up'] / $__l['uplift']['per_unit'] * 100, 0) : '0' ?>% of it</td></tr><?php endif; ?>
            <?php if ($__l['limit_inr'] !== null): ?><tr><td>Purchase limit <small class="muted">(₹ per unit; MD / ED only)</small></td><td class="num"><?= $__l['supplier_inr'] !== null ? '₹' . \App\Helpers\MoneyFormat::indian($__l['supplier_inr'], 2) . ' normal' : '—' ?></td><td class="num">₹<?= \App\Helpers\MoneyFormat::indian($__l['limit_inr'], 2) ?></td><td class="num small">keeps the <?= htmlspecialchars(rtrim(rtrim(number_format($__l['limit_margin'], 2, '.', ''), '0'), '.')) ?>% margin</td></tr><?php endif; ?>
          </table>
          <p class="help-line">Each person sees only their own line: the associate his commission, staff their incentive share. Procurement does not see the limit — only "above the limit" if it buys above it.</p>
        <?php endif; ?>
        <label>Reason *<textarea name="reason" rows="2" required minlength="10" maxlength="500" placeholder="e.g. Second container for a repeat buyer; matched a competitor offer"></textarea></label>
        <p class="notice notice-warning">
          <?php if ($check['status'] === OrderLinePricing::NO_PRICE): ?>
            This product has no price set, so there is no floor to check against. Approving lets the line go on the Proforma Invoice at USD <?= number_format((float) $line['unit_price'], 2) ?>.
          <?php elseif ($check['status'] === OrderLinePricing::CBM_CALCULATED): ?>
            The price is at or above the floor, but the supplier quoted no <?= (int) ($__f['cbm_from_mm'] ?? 50) ?> mm+ price — the per-CBM price was worked out from a thinner one. Approving lets the line go on the Quotation and Proforma Invoice at USD <?= number_format((float) $line['unit_price'], 2) ?>.
          <?php else: ?>
            <?php if (!empty($effect['associate'])): ?>
              The USD <?= number_format((float) $effect['short_per_unit'], 2) ?> per unit below the associate's lowest price comes out of the associate's commission on this line first (never below 0); only what the commission cannot cover comes out of the team incentive (D-440).
            <?php else: ?>
              The USD <?= number_format((float) $effect['short_per_unit'], 2) ?> per unit below the floor comes out of the team incentive.
            <?php endif; ?>
          <?php endif; ?>
          The approval holds while the line keeps this price; it is logged with your name, the time and the reason.
        </p>
        <button type="submit" name="decision" value="approve">Approve</button>
        <button type="submit" name="decision" value="refuse" class="btn-secondary">Refuse</button>
      </form>
    <?php elseif ($check['status'] === OrderLinePricing::APPROVED): ?>
      <p class="notice notice-success">Already approved — <?= htmlspecialchars((string) $check['approval']['reason']) ?></p>
    <?php else: ?>
      <p class="muted">This line does not need an approval.</p>
    <?php endif; ?>
    <p class="muted small">Only the MD (permission "Manage pricing") sees this page.</p>
  </div>
</div>
