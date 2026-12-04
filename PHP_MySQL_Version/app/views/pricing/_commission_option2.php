<?php
/**
 * D-494 (owner 4 Dec 2026, mockups 2026-12-04-d494-commission-options-page): the "Option 2 — rate cards" tab — every level
 * of Option 2 in one place (company, brands, associates with their current and next agreement). Read here; changed where
 * each level lives. Internal only (D-452). Expects $rateCards (AssociateRateCard::overview()) and $canManage.
 * Node twin: views/pricing/_commission_option2.njk.
 */
use App\Helpers\View;
use App\Services\AssociateRateCard;

$__o = $rateCards;
$__co = $__o['company'];
$__pc = static fn (float $v): string => AssociateRateCard::pct($v);
$__own = static fn (array $b, string $k, string $txt): string => $b[$k . '_own'] ? '<b>' . View::e($txt) . '</b>' : '<span class="muted">' . View::e($txt) . ' (company)</span>';
?>
<p class="muted">Option 2 (D-450): one % on a client's <b>first order</b>, another on that client's <b>repeat orders</b>, for a number of months from the first order. Never above <b><?= View::e($__pc(AssociateRateCard::maxPct())) ?></b> — the commission already in the client's price, so Option 2 is never paid from our margin.</p>
<div class="option-levels" data-option2-levels><span><b>1 Company</b> default</span>→<span><b>2 Brand</b> own card (empty = company)</span>→<span><b>3 Associate</b> own card (empty = brand)</span>→<span><b>4 Each agreement</b> (renewal) its own rates</span>→<span><b>5 Each client</b> keeps the rates he was registered under</span></div>

<h2>1 · Company default <small class="muted">(<?= $__co['default_mode'] === AssociateRateCard::MODE ? 'new associates get Option 2 by default' : 'new associates get Option 1 by default' ?>)</small></h2>
<table class="list" style="max-width:820px" data-option2-company>
  <tr><th>First order</th><th>Repeat orders</th><th>Client earns for</th><th>Agreement length</th><th>Minimum order</th><th></th></tr>
  <tr><td><b><?= View::e($__pc($__co['first'])) ?></b></td><td><b><?= View::e($__pc($__co['repeat'])) ?></b></td><td><?= (int) $__co['earning'] ?> months</td><td><?= (int) $__co['agreement'] ?> months</td>
    <td><?= $__co['min_order_inr'] > 0 ? '₹' . View::e(\App\Helpers\MoneyFormat::indian($__co['min_order_inr'], 0)) : 'none' ?></td>
    <td><?php if ($canManage): ?><a class="btn-sm" href="/associates/ladder#rate-card">Change</a><?php endif; ?></td></tr>
</table>

<h2>2 · Brands <small class="muted">(empty = the company's)</small></h2>
<?php if ($__o['brands'] === []): ?><p class="muted">No brands yet.</p><?php else: ?>
<table class="list" style="max-width:820px" data-option2-brands>
  <tr><th>Brand</th><th>First order</th><th>Repeat orders</th><th>Client earns for</th><th>Agreement length</th><th></th></tr>
  <?php foreach ($__o['brands'] as $__b): ?>
  <tr><td><?= View::e($__b['name']) ?></td><td><?= $__own($__b, 'first', $__pc($__b['first'])) ?></td><td><?= $__own($__b, 'repeat', $__pc($__b['repeat'])) ?></td>
    <td><?= $__own($__b, 'earning', $__b['earning'] . ' months') ?></td><td><?= $__own($__b, 'agreement', $__b['agreement'] . ' months') ?></td>
    <td><a class="btn-sm btn-secondary" href="/admin/brands/<?= (int) $__b['id'] ?>">Open</a></td></tr>
  <?php endforeach; ?>
</table>
<?php endif; ?>

<h2>3–5 · Associates on Option 2 <small class="muted">(their current and next agreement, and the clients at each rate)</small></h2>
<?php if ($__o['associates'] === []): ?><p class="muted">No associate is on Option 2 yet.</p><?php else: ?>
<table class="list" data-option2-associates>
  <tr><th>Associate</th><th>Current agreement</th><th>Clients earning at</th><th>Next agreement</th><th></th></tr>
  <?php foreach ($__o['associates'] as $__a): $__c = $__a['current']; $__n = $__a['next']; ?>
  <tr data-associate="<?= (int) $__a['id'] ?>">
    <td><?= View::e($__a['name']) ?><?= $__a['brand'] !== '' ? ' <small class="muted">· ' . View::e($__a['brand']) . '</small>' : '' ?></td>
    <td><?php if ($__c !== null): ?><b><?= View::e($__c['rates']) ?></b><br><small class="muted"><?= View::e($__c['period']) ?></small><?php else: ?><span class="muted">no agreement in force</span><?php endif; ?></td>
    <td><?= $__a['clients'] === [] ? '<span class="muted">none yet</span>' : View::e(implode(' · ', array_map(static fn (string $r, int $n): string => $n . ' at ' . $r, array_keys($__a['clients']), array_values($__a['clients'])))) ?></td>
    <td><?php if ($__n !== null): ?><b><?= View::e($__n['rates']) ?></b><br><small class="muted">from <?= View::e(explode(' – ', $__n['period'])[0]) ?></small><?php elseif ($__c !== null): ?><span class="muted">not set — renews at <?= View::e($__c['rates']) ?></span><?php else: ?>—<?php endif; ?></td>
    <td class="row-actions"><?php if ($canManage): ?><a class="btn-sm" href="/associates/<?= (int) $__a['id'] ?>#agreements"><?= $__n !== null ? 'Change next' : '+ Next agreement' ?></a><?php endif; ?><a class="btn-sm btn-secondary" href="/associates/<?= (int) $__a['id'] ?>">Open</a></td>
  </tr>
  <?php endforeach; ?>
</table>
<?php endif; ?>
<p class="help-line">"+ Next agreement" sets the rates for his renewal (e.g. 4% / 3%, later 5% / 4%), with a reason (Audit Log). Clients registered before keep their rates until their earning period ends. Changes: MD, ED and "Manage associate rules". Internal only — an associate sees only his own rates (D-452).</p>
