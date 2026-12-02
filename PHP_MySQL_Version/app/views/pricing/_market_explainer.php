<?php
/**
 * Owner decision D-441 (2 Dec 2026, mockup B11): the pop-up "How price % and margin % work together" — the 4 rules, a
 * worked example and a live calculator (nothing is saved). Opened by any button with data-open-dialog="market-explainer".
 * Optional $explainer = ['cost' => .., 'margin' => .., 'reserve' => .., 'buffer' => ..] (a product's own numbers).
 * Node twin: views/pricing/_market_explainer.njk.
 */
$__e = ($explainer ?? null) ?: ['cost' => 40.00, 'margin' => 15, 'reserve' => 15, 'buffer' => 3];
?>
<dialog id="market-explainer" class="dialog-wide" data-market-explainer>
  <form method="dialog"><button class="btn-sm" style="float:right" aria-label="Close">✕</button></form>
  <h2>How price % and margin % work together</h2>
  <div class="field-grid">
    <div>
      <h3>The 4 rules</h3>
      <ol>
        <li><b>Price %</b> moves the Standard price for that market: Value −10% = the Standard quote and lowest × 0.90.</li>
        <li><b>Margin %</b> sets that market's <b>minimum price</b> = cost ÷ (1 − margin). Nobody goes below it, not even the MD.</li>
        <li>The price used is the <b>higher</b> of the two: the moved price, or the market's minimum.</li>
        <li>If the minimum holds the price up, the price % cannot work. To really sell lower, lower <b>that market's margin</b> — never below the lowest margin allowed.</li>
      </ol>
      <h3>Worked example — Value market, cost USD 40.00</h3>
      <table class="list">
        <tr><th></th><th class="num">Value margin 15% (as Standard)</th><th class="num">Value margin 8%</th></tr>
        <tr><td>Standard quote · lowest</td><td class="num">49.56 · 48.12</td><td class="num">49.56 · 48.12</td></tr>
        <tr><td>Moved by −10%</td><td class="num">44.61 · 43.31</td><td class="num">44.61 · 43.31</td></tr>
        <tr><td>Value minimum = cost ÷ (1 − margin)</td><td class="num">47.06</td><td class="num">43.48</td></tr>
        <tr><td><b>Price used</b> (the higher)</td><td class="num"><b>47.06 · 47.06</b><br><small class="muted">held — only about −5% in practice</small></td><td class="num"><b>44.61 · 43.48</b><br><small class="muted">the −10% works</small></td></tr>
        <tr><td>Our margin at the quote</td><td class="num">15.0%</td><td class="num">10.3%</td></tr>
      </table>
    </div>
    <div data-market-calculator>
      <h3>Try it <small class="muted">(nothing is saved)</small></h3>
      <div class="field-grid">
        <label>Cost (USD)<input type="number" step="0.01" min="0.01" value="<?= htmlspecialchars((string) $__e['cost']) ?>" data-calc="cost" placeholder="e.g. 40.00"></label>
        <label>Standard margin %<input type="number" step="0.01" min="0" max="99" value="<?= htmlspecialchars((string) $__e['margin']) ?>" data-calc="sm" placeholder="e.g. 15"></label>
        <label>Team incentive reserve (% of profit)<input type="number" step="0.01" min="0" max="100" value="<?= htmlspecialchars((string) $__e['reserve']) ?>" data-calc="ir" placeholder="e.g. 15"></label>
        <label>Buffer %<input type="number" step="0.01" min="0" max="50" value="<?= htmlspecialchars((string) $__e['buffer']) ?>" data-calc="bf" placeholder="e.g. 3"></label>
        <label>Market price %<input type="number" step="0.01" min="-50" max="50" value="-10" data-calc="mp" placeholder="e.g. -10"></label>
        <label>Market margin %<input type="number" step="0.01" min="0" max="99" value="8" data-calc="mm" placeholder="e.g. 8"></label>
      </div>
      <table class="list" data-calc-out></table>
      <p class="help-line" data-calc-note></p>
    </div>
  </div>
</dialog>
<script>
(function () {
  var d = document.getElementById('market-explainer');
  if (!d) return;
  document.querySelectorAll('[data-open-dialog="market-explainer"]').forEach(function (b) { b.addEventListener('click', function () { d.showModal ? d.showModal() : d.setAttribute('open', ''); }); });
  var low = <?= json_encode(\App\Services\DestinationMarkets::lowestMargin()) ?>;
  function v(k) { return parseFloat(d.querySelector('[data-calc="' + k + '"]').value); }
  function r2(x) { return (Math.round(x * 100) / 100).toFixed(2); }
  function calc() {
    var cost = v('cost'), sm = v('sm'), ir = v('ir'), bf = v('bf'), mp = v('mp'), mm = v('mm');
    var min = cost / (1 - sm / 100), floor = min + (min - cost) * ir / 100, quote = floor * (1 + bf / 100);
    var mq = quote * (1 + mp / 100), ml = floor * (1 + mp / 100), mmin = cost / (1 - mm / 100);
    var uq = Math.max(mq, mmin), ul = Math.max(ml, mmin);
    var rows = [['1. Standard minimum = cost ÷ (1 − ' + sm + '%)', r2(min)], ['2. + team incentive reserve → Standard lowest', r2(floor)],
      ['3. + ' + bf + '% buffer → Standard quote', r2(quote)], ['4. Moved by ' + mp + '% → quote · lowest', r2(mq) + ' · ' + r2(ml)],
      ['5. Market minimum = cost ÷ (1 − ' + mm + '%)', r2(mmin)], ['<b>6. Price used: quote · lowest</b>', '<b>' + r2(uq) + ' · ' + r2(ul) + '</b>'],
      ['7. Our margin at that quote', r2((uq - cost) / uq * 100) + '%']];
    d.querySelector('[data-calc-out]').innerHTML = rows.map(function (r) { return '<tr><td>' + r[0] + '</td><td class="num">' + r[1] + '</td></tr>'; }).join('');
    d.querySelector('[data-calc-note]').textContent = (mq < mmin ? 'The market minimum holds the quote up: lower this market\'s margin to go lower. ' : 'The price % works fully. ')
      + (mm < low ? 'A market margin below ' + low + '% (the lowest margin allowed) cannot be saved.' : '');
  }
  d.querySelectorAll('[data-calc]').forEach(function (i) { i.addEventListener('input', calc); });
  calc();
})();
</script>
