<?php
use App\Helpers\Csrf;
use App\Helpers\View;
use App\Services\PricingService;

/**
 * Owner decision D-245 (4 Nov 2026), P1: the product's price.
 *  - $pricingFull (view_price_buildup): the whole build-up, every associate level, and
 *    (manage_pricing) this product's own overrides;
 *  - $pricingStaff (may see selling prices only): the quote price and the lowest price;
 *  - nothing for anyone else (Procurement sees supplier prices on Market prices).
 */
$__unit = !empty($product['reference_unit']) ? (string) $product['reference_unit'] : 'unit';
$__usd = static fn (float $v): string => 'USD ' . number_format($v, 2);
?>
<?php if ($pricingFull !== null): $__p = $pricingFull; $__b = $__p['build']; $__e = $__p['effective']; ?>
<div class="section" id="pricing">
  <h2>Price build-up <small class="muted">(per <?= View::e($__unit) ?>, FOB, USD · MD / ED only)</small></h2>
  <?php if ($canMarketPrices): ?><p><a class="btn-sm" href="/products/<?= (int) $product['id'] ?>/market-prices">Market prices</a></p><?php endif; ?>
  <?php if ($__b === null): ?>
    <p class="muted"><?= View::e($__p['missing']) ?> Procurement records supplier prices on the Market prices page.</p>
  <?php else: ?>
    <table class="list" style="max-width:720px">
      <tr><td>Supplier price (<?= View::e($__p['supplier']['supplier_name']) ?>, used for pricing<?= $__p['price_date'] !== null ? ', quoted ' . View::e($__p['price_date']) : '' ?>)
        <?php if ($__p['staleness'] !== null): ?> <span class="badge <?= $__p['staleness'] === 'expired' ? 'badge-danger' : 'badge-warning' ?>"><?= $__p['staleness'] ?></span><?php endif; ?></td>
        <td class="num">&#8377;<?= \App\Helpers\MoneyFormat::indian((float) ($__p['inr_parts']['supplier'] ?? $__p['supplier_inr']), 2) ?></td></tr>
      <?php // D-300 (point 12): FOB cost = supplier price + CHA and transport per unit (+ packing and loading when not included). ?>
      <?php if ((float) ($__p['inr_parts']['cha'] ?? 0) > 0): ?><tr><td>+ CHA + transport per <?= View::e($__unit) ?> <span class="muted small">(per container ÷ what one container holds)</span><?php if (!empty($__p['inr_parts']['cha_source_tag'])): ?> <span class="badge badge-inactive cha-source-tag"><?= View::e((string) $__p['inr_parts']['cha_source_tag']) ?></span><?php endif; ?></td><td class="num">&#8377;<?= \App\Helpers\MoneyFormat::indian((float) $__p['inr_parts']['cha'], 2) ?></td></tr><?php endif; ?>
      <?php if (($__p['inr_parts']['note'] ?? null) === \App\Services\ThicknessPrices::CHA_INSIDE_NOTE): ?><tr><td colspan="2" class="muted small"><?= View::e(\App\Services\ThicknessPrices::CHA_INSIDE_NOTE) ?></td></tr><?php endif; ?>
      <?php if ((float) ($__p['inr_parts']['packing'] ?? 0) > 0): ?><tr><td>+ packing and loading <span class="muted small">(not in the supplier's price)</span></td><td class="num">&#8377;<?= \App\Helpers\MoneyFormat::indian((float) $__p['inr_parts']['packing'], 2) ?></td></tr><?php endif; ?>
      <?php if ((float) ($__p['inr_parts']['cha'] ?? 0) > 0 || (float) ($__p['inr_parts']['packing'] ?? 0) > 0): ?><tr><td>= FOB cost in ₹</td><td class="num">&#8377;<?= \App\Helpers\MoneyFormat::indian((float) $__p['supplier_inr'], 2) ?></td></tr><?php endif; ?>
      <tr><td>÷ pricing exchange rate (&#8377;<?= \App\Helpers\MoneyFormat::indian($__p['settings']['pricing_fx_rate'], 4) ?>)</td><td class="num"><?= $__usd($__b['supplier_usd']) ?></td></tr>
      <tr><td>+ other costs to FOB <span class="muted small">(<?= View::e(PricingService::modeLabel($__e['other_mode'], $__e['other_value'])) ?><?= $product['pricing_other_cost_mode'] === null ? ', global' : ', this product' ?>)</span></td><td class="num"><?= $__usd($__b['other_costs']) ?></td></tr>
      <tr><td><strong>Cost (FOB)</strong></td><td class="num"><strong><?= $__usd($__b['cost']) ?></strong></td></tr>
      <tr><td>Minimum price = cost ÷ (1 − <?= View::e(PricingService::pct($__e['margin_pct'])) ?> margin) <span class="muted small">— nobody goes below this</span></td><td class="num"><strong><?= $__usd($__b['minimum']) ?></strong></td></tr>
      <tr><td>+ team incentive reserve <span class="muted small">(<?= View::e(PricingService::modeLabel($__e['incentive_mode'], $__e['incentive_value'])) ?><?= $__e['incentive_mode'] === 'pct' ? ' of profit' : '' ?>)</span>
        <span class="badge <?= $__p['program_on'] ? 'badge-success' : 'badge-inactive' ?>">program <?= $__p['program_on'] ? 'on' : 'off' ?></span></td><td class="num"><?= $__usd($__b['reserve']) ?></td></tr>
      <tr><td><strong>Staff floor</strong> — staff lowest (lowest price your sales staff may agree)</td><td class="num"><strong><?= $__usd($__b['staff_floor']) ?></strong></td></tr>
      <tr><td>Staff quote price (+ <?= View::e(PricingService::pct($__e['buffer_pct'])) ?> buffer)</td><td class="num"><strong><?= $__usd($__b['staff_quote']) ?></strong></td></tr>
    </table>
    <?php // D-441 (mockup B2): the prices in every destination market, worked out at once from the Standard price.
      $__mt = \App\Services\DestinationMarkets::productTable($product, $__b); $__hold = static fn (bool $h): string => $h ? ' <span class="muted small">held at minimum</span>' : ''; ?>
    <h3 id="destination-markets">Prices by destination market <small class="muted">(worked out automatically)</small>
      <button type="button" class="btn-sm" data-open-dialog="market-explainer" aria-label="How price % and margin % work together">?</button></h3>
    <table class="list" style="max-width:980px" data-market-prices>
      <?php $__mAt = static fn (?float $v): string => $v === null ? '—' : number_format($v, 1) . '%'; // D-493 ?>
      <tr><th>Market</th><th class="num">Minimum margin<br><small class="muted">the floor</small></th><th class="num">Minimum</th><th class="num">Staff quote</th><th class="num">Margin at staff quote</th><th class="num">Staff lowest</th><th class="num">Margin at staff lowest</th><th class="num">Associate quote</th><th class="num">Associate lowest</th></tr>
      <?php foreach ($__mt as $__r): ?>
        <tr data-market="<?= View::e($__r['code']) ?>"><td><b><?= View::e($__r['name']) ?></b> (<?= View::e(\App\Services\DestinationMarkets::pctLabel($__r['price_pct'])) ?>)<?= $__r['price_from'] !== 'company' ? ' <small class="muted">' . View::e($__r['price_from']) . '</small>' : '' ?></td>
          <td class="num"><?= View::e(PricingService::pct($__r['margin_pct'] ?? (float) $__e['margin_pct'])) ?><?= $__r['margin_from'] !== 'company' ? ' <small class="muted">' . View::e($__r['margin_from']) . '</small>' : '' ?></td>
          <td class="num"><?= number_format($__r['minimum'], 2) ?></td>
          <td class="num"><?= number_format($__r['staff_quote'], 2) ?><?= $__hold($__r['held']['staff_quote']) ?></td>
          <td class="num" data-margin-at-quote><b><?= $__mAt($__r['margin_at_quote']) ?></b></td>
          <td class="num"><?= number_format($__r['staff_floor'], 2) ?><?= $__hold($__r['held']['staff_floor']) ?></td>
          <td class="num" data-margin-at-floor><b><?= $__mAt($__r['margin_at_floor']) ?></b></td>
          <td class="num"><?= $__r['assoc_quote'] !== null ? number_format($__r['assoc_quote'], 2) . $__hold($__r['held']['quote']) : '—' ?></td>
          <td class="num"><?= $__r['assoc_floor'] !== null ? number_format($__r['assoc_floor'], 2) . $__hold($__r['held']['floor']) : '—' ?></td></tr>
      <?php endforeach; ?>
    </table>
    <p class="help-line">Per <?= View::e($__unit) ?>, FOB, USD. <b>Minimum margin</b> = the floor: each market's minimum = cost ÷ (1 − its minimum margin) — nobody goes below it. <b>Margin at staff quote / lowest</b> = what we actually earn at that price. Staff negotiate only inside the buffer; below the staff lowest the MD / ED approves, and the approval box shows how much of the market's uplift is given up. The % and margins come from Pricing › <a href="/pricing/markets">Destination markets</a>, this product's category or this product (below).</p>
    <?php if ($__p['levels'] !== []): ?>
      <?php $__rule = \App\Services\AssociateRules::companyPriceRule(); // D-410 ?>
      <h3>Associates <small class="muted">(lowest and quote price per option)</small></h3>
      <p class="small" data-testid="associate-price-rule">Commission in the client's price: <strong><?= View::e(\App\Services\AssociateRules::PRICE_RULES[$__rule['rule']]) ?><?= $__rule['pct'] !== null ? ' — ' . View::e(PricingService::pct($__rule['pct'])) : '' ?></strong> (company setting) — <a href="/pricing/settings#associate-price-rule">change in Pricing settings</a></p>
      <table class="list" style="max-width:900px">
        <?php $__opt2 = \App\Services\AssociateRateCard::productRows($__p['levels'], $__rule['rule'] === 'fixed' && $__rule['pct'] !== null ? (float) $__rule['pct'] : null); // D-493 ?>
        <tr><th>Option · level</th><th>Associate's commission</th><th class="num">Associate lowest (USD)</th><th class="num">Client quote price (USD)</th><th>Paid from our margin</th></tr>
        <tr data-option-group="1"><td colspan="5"><b>Option 1 — the ladder</b> <small class="muted">(D-410 / D-442)</small></td></tr>
        <?php foreach ($__p['levels'] as $l): ?>
          <?php $__room = ($l['included_pct'] ?? null) !== null && preg_match('/^([\d.]+)%/', (string) $l['label'], $__m) && (float) $l['included_pct'] > (float) $__m[1] ? (float) $l['included_pct'] - (float) $__m[1] : 0.0; ?>
          <tr><td><?= View::e($l['name']) ?></td><td><?= View::e($l['label']) ?></td><td class="num"><?= number_format($l['floor'], 2) ?></td><td class="num"><strong><?= number_format($l['quote'], 2) ?></strong></td>
            <td><?= ($l['margin_pct'] ?? 0) > 0 ? View::e(PricingService::pct($l['margin_pct'])) : ($__room > 0 ? '— (we keep ' . View::e(PricingService::pct($__room)) . ')' : '—') ?></td></tr>
        <?php endforeach; ?>
        <?php if ($__opt2 !== []): ?>
        <tr data-option-group="2"><td colspan="5"><b>Option 2 — per-client rate card</b> <small class="muted">(the default, D-450 · company rates; an associate's own card can differ)</small></td></tr>
        <?php foreach ($__opt2 as $__o2): ?>
          <tr data-option2-row><td>Option 2 — <?= View::e($__o2['label']) ?></td><td><?= View::e(PricingService::pct($__o2['pct'])) ?></td><td class="num"><?= number_format($__o2['floor'], 2) ?></td><td class="num"><strong><?= number_format($__o2['quote'], 2) ?></strong></td>
            <td><?= $__o2['paid'] > 0 ? View::e(PricingService::pct($__o2['paid'])) : ($__o2['keep'] > 0 ? '— (we keep ' . View::e(PricingService::pct($__o2['keep'])) . ')' : '—') ?></td></tr>
        <?php endforeach; ?>
        <?php endif; ?>
      </table>
      <p class="help-line">&#8505; <?= View::e(\App\Services\AssociateRules::PRICE_RULE_TEXT[$__rule['rule']]) ?> Staff see only the staff floor and quote. An associate sees only their own quote and lowest price (Get price).</p>
    <?php endif; ?>
  <?php endif; ?>

  <h3>This product's own settings <?= $canManagePricing ? '' : '<small class="muted">(only the MD can change them)</small>' ?></h3>
  <form method="post" action="/products/<?= (int) $product['id'] ?>/pricing" class="field-grid">
    <?= Csrf::field() ?>
    <?php $__ro = $canManagePricing ? '' : ' disabled'; ?>
    <label>Margin %<input type="number" name="pricing_margin_pct" min="0" max="89.99" step="0.01" value="<?= View::e($product['pricing_margin_pct'] === null ? '' : rtrim(rtrim((string) $product['pricing_margin_pct'], '0'), '.')) ?>" placeholder="global <?= View::e(PricingService::pct($__p['settings']['margin_pct'])) ?>"<?= $__ro ?>></label>
    <label>Buffer %<input type="number" name="pricing_buffer_pct" min="0" max="100" step="0.01" value="<?= View::e($product['pricing_buffer_pct'] === null ? '' : rtrim(rtrim((string) $product['pricing_buffer_pct'], '0'), '.')) ?>" placeholder="global <?= View::e(PricingService::pct($__p['settings']['buffer_pct'])) ?>"<?= $__ro ?>></label>
    <label>Other costs to FOB<span class="row" style="display:flex;gap:6px">
      <select name="pricing_other_cost_mode" aria-label="Other costs to FOB: type"<?= $__ro ?>>
        <option value="pct"<?= ($product['pricing_other_cost_mode'] ?? 'pct') === 'pct' ? ' selected' : '' ?>>%</option>
        <option value="usd"<?= ($product['pricing_other_cost_mode'] ?? '') === 'usd' ? ' selected' : '' ?>>USD per unit</option>
      </select>
      <input type="number" name="pricing_other_cost_value" min="0" step="0.0001" aria-label="Other costs to FOB: value" value="<?= View::e($product['pricing_other_cost_value'] === null ? '' : rtrim(rtrim((string) $product['pricing_other_cost_value'], '0'), '.')) ?>" placeholder="global <?= View::e(PricingService::pct($__p['settings']['other_cost_pct'])) ?>"<?= $__ro ?>></span></label>
    <label>Team incentive reserve<span class="row" style="display:flex;gap:6px">
      <select name="pricing_incentive_mode" aria-label="Team incentive reserve: type"<?= $__ro ?>>
        <option value="pct"<?= ($product['pricing_incentive_mode'] ?? 'pct') === 'pct' ? ' selected' : '' ?>>% of profit</option>
        <option value="usd"<?= ($product['pricing_incentive_mode'] ?? '') === 'usd' ? ' selected' : '' ?>>USD per unit</option>
      </select>
      <input type="number" name="pricing_incentive_value" min="0" step="0.0001" aria-label="Team incentive reserve: value" value="<?= View::e($product['pricing_incentive_value'] === null ? '' : rtrim(rtrim((string) $product['pricing_incentive_value'], '0'), '.')) ?>" placeholder="global <?= View::e(PricingService::modeLabel($__p['settings']['incentive_mode'], $__p['settings']['incentive_value'])) ?>"<?= $__ro ?>></span></label>
    <p class="muted small full">Empty = uses the global value (Admin → Pricing). Fill in to override for this product only.<?= $__p['overrides'] !== [] ? ' Overridden now: ' . View::e(implode(', ', $__p['overrides'])) . '.' : '' ?></p>
    <?php if ($canManagePricing): ?><div><button type="submit" class="btn-sm">Save this product's settings</button></div><?php endif; ?>
  </form>
  <?php // D-441: this product's own destination-market % and margin (empty = the category's, else the company's).
    $__own = \App\Services\DestinationMarkets::overrides('product', (int) $product['id']); $__ro2 = $canManagePricing ? '' : ' disabled'; ?>
  <form method="post" action="/pricing/markets/override" data-market-overrides>
    <?= Csrf::field() ?><input type="hidden" name="scope" value="product"><input type="hidden" name="scope_id" value="<?= (int) $product['id'] ?>">
    <h4>Destination markets for this product <small class="muted">(empty = the category's, else the company's)</small></h4>
    <table class="list" style="max-width:640px">
      <tr><th></th><?php foreach (\App\Services\DestinationMarkets::markets() as $__c => $__m): if ($__c === 'standard') { continue; } ?><th><?= View::e((string) $__m['name']) ?></th><?php endforeach; ?></tr>
      <?php foreach (['price_pct' => 'Price %', 'margin_pct' => 'Margin %'] as $__k => $__lab): ?>
        <tr><td><?= $__lab ?></td><?php foreach (\App\Services\DestinationMarkets::markets() as $__c => $__m): if ($__c === 'standard') { continue; } $__v = $__own[$__c][$__k] ?? null; ?>
          <td><input type="number" name="<?= $__k ?>[<?= View::e($__c) ?>]" step="0.01" min="<?= $__k === 'price_pct' ? '-50' : '0' ?>" max="<?= $__k === 'price_pct' ? '50' : '99.99' ?>" value="<?= $__v !== null ? View::e(rtrim(rtrim(number_format((float) $__v, 2, '.', ''), '0'), '.')) : '' ?>" placeholder="empty" aria-label="<?= View::e((string) $__m['name']) ?> <?= $__lab ?>" style="width:90px"<?= $__ro2 ?>></td>
        <?php endforeach; ?></tr>
      <?php endforeach; ?>
    </table>
    <?php if ($canManagePricing): ?><label>Reason for the change * <small class="muted">(Audit Log)</small><input type="text" name="reason" required minlength="10" maxlength="300" placeholder="e.g. quartz to the USA: US duties, Premium +5"></label><button type="submit" class="btn-sm">Save destination markets</button><?php endif; ?>
  </form>
  <?php $explainer = ['cost' => $__b['cost'] ?? 40, 'margin' => (float) $__e['margin_pct'], 'reserve' => (float) ($__e['incentive_value'] ?? 15), 'buffer' => (float) $__e['buffer_pct']];
    require __DIR__ . '/../pricing/_market_explainer.php'; ?>
</div>
<?php elseif ($pricingStaff !== null): ?>
<div class="section" id="pricing">
  <h2>Price <small class="muted">(per <?= View::e($__unit) ?>, FOB, USD)</small></h2>
  <?php if ($pricingStaff['build'] === null): ?>
    <p class="muted">No price yet — ask Procurement to record the supplier price.</p>
  <?php else: ?>
    <table class="list" style="max-width:480px">
      <tr><th class="num">Quote price (USD / <?= View::e($__unit) ?>)</th><th class="num">Your lowest (USD / <?= View::e($__unit) ?>)</th></tr>
      <tr><td class="num"><?= $__usd($pricingStaff['build']['staff_quote']) ?></td><td class="num"><?= $__usd($pricingStaff['build']['staff_floor']) ?></td></tr>
    </table>
    <p class="muted small">Quote at the first price; you may agree any price down to the second. Below it, the order line needs the MD's approval.</p>
  <?php endif; ?>
</div>
<?php elseif ($canMarketPrices): ?>
<div class="section">
  <h2>Market prices</h2>
  <p><a class="btn-sm" href="/products/<?= (int) $product['id'] ?>/market-prices">Supplier and market prices</a></p>
</div>
<?php endif; ?>
