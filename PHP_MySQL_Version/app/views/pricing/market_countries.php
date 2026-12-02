<?php
/**
 * Owner decision D-441: Pricing › Destination markets › Countries. In: $rows, $markets, $q, $market, $changed, $canManage.
 * Node twin: views/pricing/market_countries.njk.
 */
use App\Helpers\Csrf;
$__wb = ['high' => 'High income', 'upper_middle' => 'Upper-middle income', 'lower_middle' => 'Lower-middle income', 'low' => 'Low income'];
?>
<div class="card page-wide" data-market-countries>
  <p><a href="/pricing/markets" data-focus-link>&larr; Destination markets</a></p>
  <h1>Pricing › Destination markets › Countries</h1>
  <p class="muted">Every country is in one market. The starting list follows the World Bank income list (FY2027, July 2026) with the Gulf list and a short list of named exceptions (D-441). A change needs a reason and is kept in the Audit Log.</p>
  <form method="get" action="/pricing/markets/countries" class="filter-row">
    <input type="search" name="q" value="<?= htmlspecialchars($q) ?>" placeholder="Search a country, e.g. Germany" aria-label="Search a country">
    <select name="market" aria-label="Market"><option value="">All markets</option><?php foreach ($markets as $code => $m): ?><option value="<?= htmlspecialchars($code) ?>"<?= $market === $code ? ' selected' : '' ?>><?= htmlspecialchars((string) $m['name']) ?></option><?php endforeach; ?></select>
    <label class="checkbox-label"><input type="checkbox" name="changed" value="1"<?= $changed ? ' checked' : '' ?>> Only moved from the start</label>
    <button type="submit" class="btn-sm">Show</button>
  </form>
  <div class="table-scroll"><table class="list">
    <tr><th>Country</th><th>World Bank group (FY2027)</th><th>Market</th><th>Why</th><?php if ($canManage): ?><th>Change</th><?php endif; ?></tr>
    <?php foreach ($rows as $r): ?>
      <tr data-country="<?= htmlspecialchars((string) $r['country']) ?>">
        <td><?= htmlspecialchars((string) $r['country']) ?></td>
        <td><?= htmlspecialchars($__wb[$r['wb_group'] ?? ''] ?? 'none') ?></td>
        <td><b><?= htmlspecialchars((string) ($markets[$r['market']]['name'] ?? $r['market'])) ?></b><?= $r['market'] !== $r['start_market'] ? ' <small class="muted">(was ' . htmlspecialchars((string) ($markets[$r['start_market']]['name'] ?? $r['start_market'])) . ')</small>' : '' ?><?= (int) ($r['secure_terms'] ?? 0) === 1 ? '<br><small data-secure-terms>Value only on an LC or balance before shipment (D-443)</small>' : '' ?></td>
        <td class="small"><?= htmlspecialchars((string) $r['reason']) ?></td>
        <?php if ($canManage): ?>
          <td><form method="post" action="/pricing/markets/countries" class="inline-form">
            <?= Csrf::field() ?><input type="hidden" name="country" value="<?= htmlspecialchars((string) $r['country']) ?>">
            <select name="market" aria-label="New market for <?= htmlspecialchars((string) $r['country']) ?>"><?php foreach ($markets as $code => $m): ?><option value="<?= htmlspecialchars($code) ?>"<?= $r['market'] === $code ? ' selected' : '' ?>><?= htmlspecialchars((string) $m['name']) ?></option><?php endforeach; ?></select>
            <input type="text" name="reason" required minlength="10" maxlength="255" placeholder="Reason, e.g. buys premium marble for projects" aria-label="Reason for moving <?= htmlspecialchars((string) $r['country']) ?>">
            <input type="hidden" name="secure_terms_shown" value="1"><label class="checkbox-label small"><input type="checkbox" name="secure_terms" value="1"<?= (int) ($r['secure_terms'] ?? 0) === 1 ? ' checked' : '' ?>> Value only on secure terms</label>
            <button type="submit" class="btn-sm">Save</button></form></td>
        <?php endif; ?>
      </tr>
    <?php endforeach; ?>
  </table></div>
  <p class="small muted"><?= count($rows) ?> countries shown. A country not in the list (or none chosen) is priced as Standard.</p>
</div>
