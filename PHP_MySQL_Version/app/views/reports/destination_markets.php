<?php
/**
 * Owner decision D-441 (mockup B10): Reports › Prices by destination market. In: $from, $to, $markets, $associates.
 * Node twin: views/reports/destination_markets.njk.
 */
use App\Services\DestinationMarkets;
?>
<div class="card page-wide" data-report-destination-markets>
  <h1>Reports › Prices by destination market</h1>
  <form method="get" action="/reports/destination-markets" class="filter-row">
    <label>From<input type="date" name="from" value="<?= htmlspecialchars($from) ?>"></label>
    <label>To<input type="date" name="to" value="<?= htmlspecialchars($to) ?>"></label>
    <button type="submit" class="btn-sm">Show</button>
  </form>
  <div class="table-scroll"><table class="list">
    <tr><th>Market</th><th class="num">%</th><th class="num">Quotes</th><th class="num">Won</th><th class="num">Lost</th><th class="num">Win rate</th><th class="num">Lines at the minimum</th><th class="num">Switched to this market at approval</th><th class="num">Destination changed</th></tr>
    <?php foreach ($markets as $m): ?>
      <tr><td><?= htmlspecialchars($m['name']) ?></td><td class="num"><?= htmlspecialchars(DestinationMarkets::pctLabel($m['pct'])) ?></td><td class="num"><?= (int) $m['quotes'] ?></td><td class="num"><?= (int) $m['won'] ?></td><td class="num"><?= (int) $m['lost'] ?></td>
        <td class="num"><?= $m['win_rate'] !== null ? (int) $m['win_rate'] . '%' : '—' ?></td><td class="num"><?= (int) $m['at_minimum'] ?></td><td class="num"><?= (int) $m['switched'] ?></td><td class="num"><?= (int) $m['destination_changed'] ?></td></tr>
    <?php endforeach; ?>
  </table></div>
  <p class="help-line">Orders created in the period, by the market of their country of destination. Won = a Proforma Invoice issued; win rate = won ÷ (won + lost). Many lines at the minimum in a market = its % (or margin) is too low for our costs; a low win rate = it may be too high. Review monthly; full reset every July (D-441).</p>
  <h2>Gulf and Value orders by associate</h2>
  <?php if ($associates === []): ?><p class="muted">No associate orders in the period.</p><?php else: ?>
  <div class="table-scroll"><table class="list">
    <tr><th>Associate</th><th class="num">Orders</th><th class="num">Gulf</th><th class="num">Value</th><th class="num">Share Gulf + Value</th><th class="num">Destination changed after the quote</th></tr>
    <?php foreach ($associates as $a): ?>
      <tr><td><?= htmlspecialchars($a['name']) ?></td><td class="num"><?= (int) $a['orders'] ?></td><td class="num"><?= (int) $a['gulf'] ?></td><td class="num"><?= (int) $a['value'] ?></td><td class="num"><?= (int) $a['share'] ?>%</td><td class="num"><?= (int) $a['destination_changed'] ?></td></tr>
    <?php endforeach; ?>
  </table></div>
  <p class="help-line">A high Gulf / Value share, or destinations changed after the quote, is a reason to look at the shipping documents.</p>
  <?php endif; ?>
</div>
