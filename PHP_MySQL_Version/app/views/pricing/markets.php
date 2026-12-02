<?php
/**
 * Owner decision D-441 (27 Nov / 2 Dec 2026): Pricing › Destination markets. In: $markets, $counts, $standardMargin,
 * $lowestMargin, $quoteChoice, $canManage. Node twin: views/pricing/markets.njk.
 */
use App\Helpers\Csrf;
use App\Services\DestinationMarkets;
$__n = static fn ($v): string => rtrim(rtrim(number_format((float) $v, 2, '.', ''), '0'), '.');
$__dis = $canManage ? '' : ' disabled';
?>
<div class="card page-wide" data-destination-markets>
  <h1>Pricing › Destination markets</h1>
  <p class="muted">MD / ED only. One % and one margin per market, worked from the Standard price set on each product. A price never goes below that market's minimum price (cost ÷ (1 − its margin)). The country of destination decides the market; a category or a product may set its own % and margin.
    <button type="button" class="btn-sm" data-open-dialog="market-explainer">How price % and margin % work together</button></p>
  <form method="post" action="/pricing/markets">
    <?= Csrf::field() ?>
    <table class="list" data-markets-table>
      <tr><th>Market</th><th>Price %</th><th>Margin %</th><th>Countries</th></tr>
      <?php foreach ($markets as $code => $m): ?>
        <tr data-market="<?= htmlspecialchars($code) ?>">
          <td><b><?= htmlspecialchars((string) $m['name']) ?></b><?= $code === DestinationMarkets::STANDARD ? ' <small class="muted">(the price you set)</small>' : '' ?></td>
          <?php if ($code === DestinationMarkets::STANDARD): ?>
            <td><b>0 %</b> <small class="muted">(fixed)</small></td>
            <td><b><?= $__n($standardMargin) ?> %</b> <small class="muted">(Global pricing settings)</small></td>
          <?php else: ?>
            <td><input type="number" name="price_pct[<?= htmlspecialchars($code) ?>]" required min="-50" max="50" step="0.01" value="<?= $__n($m['price_pct']) ?>" placeholder="e.g. <?= (int) $m['sort_order'] > 0 ? '10' : '-5' ?>" aria-label="<?= htmlspecialchars((string) $m['name']) ?> price %"<?= $__dis ?>> %</td>
            <td><input type="number" name="margin_pct[<?= htmlspecialchars($code) ?>]" min="0" max="99.99" step="0.01" value="<?= $m['margin_pct'] !== null ? $__n($m['margin_pct']) : '' ?>" placeholder="empty = <?= $__n($standardMargin) ?>" aria-label="<?= htmlspecialchars((string) $m['name']) ?> margin %"<?= $__dis ?>> %</td>
          <?php endif; ?>
          <td><a href="/pricing/markets/countries?market=<?= htmlspecialchars($code) ?>"><?= (int) ($counts[$code] ?? 0) ?> countries</a></td>
        </tr>
      <?php endforeach; ?>
    </table>
    <p class="help-line">Positive above Standard, negative below; a review moves a market by at most 5 points at a time. Margin empty = the Standard margin. A lower margin is what lets a Gulf or Value price really be lower: otherwise the price stops at the Standard minimum.</p>
    <div class="field-grid">
      <label>Lowest margin allowed for any market (%) *<input type="number" name="market_lowest_margin_pct" required min="0" max="99" step="0.01" value="<?= $__n($lowestMargin) ?>" placeholder="e.g. 5"<?= $__dis ?>><span class="help-line">No market margin — company, category or product — can be saved below this, so no price ever means a loss.</span></label>
      <label class="checkbox-label"><input type="checkbox" name="market_quote_choice" value="1"<?= $quoteChoice ? ' checked' : '' ?><?= $__dis ?>> Offer a market choice on quotations
        <span class="help-line">Off (default): quotations use the Standard price only, no drop-down. On: each product line shows a "Market" drop-down, filled from the country of destination.</span></label>
    </div>
    <?php if ($canManage): ?>
      <label>Reason for the change * <small class="muted">(kept in the Audit Log)</small><input type="text" name="reason" required minlength="10" maxlength="300" placeholder="e.g. July review: won / lost report shows Gulf quotes too high"></label>
      <button type="submit">Save</button>
    <?php else: ?><p class="muted small">Only the MD ("Manage pricing") changes these.</p><?php endif; ?>
  </form>

  <div class="card" data-why-these>
    <h2>Why these %</h2>
    <p>Set from the research report <b>Market price bands by country of destination</b> (27 Nov 2026), adopted by the owner as decision <b>D-441</b>:</p>
    <ul>
      <li>Indian export prices for the same kind of product: premium markets pay about <b>15–20% above</b> the average, price-sensitive markets about <b>20–25% below</b>.</li>
      <li>The bands start at about half of that (+10 / 0 / −5 / −10), because the product price already covers colour, grade and thickness.</li>
      <li>Gulf countries are rich, but Indian and Chinese stone sells there cheaply, so the Gulf sits below Standard.</li>
    </ul>
    <p><a href="/pricing/markets/research">Open the research report</a> · <a href="/audit-log?action_type=DESTINATION_MARKETS_CHANGED">History of changes</a></p>
    <p class="small muted">Review: monthly (Reports › Prices by destination market); a full reset every July with the new World Bank list; at once after a duty, tariff, currency or credit shock.</p>
  </div>
</div>
<?php require __DIR__ . '/_market_explainer.php'; ?>
