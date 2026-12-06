<?php
/**
 * D-450 / D-454 (owner 3 Dec 2026, mockups 2 and 3): Option 2 on the associate's staff page — his agreements with their
 * rate cards, "+ Next agreement (renewal)", and his clients with the rates each keeps ("Change rates / remove": the MD, the
 * ED and "Manage associate rules", with a reason). Shown with "See associate commission rules" ($rule not null).
 * Expects $a, $id, $canPricing. Node twin: views/associates/_rate_card.njk.
 */
use App\Helpers\Csrf;
use App\Helpers\Dates;
use App\Services\AssociateRateCard;

$__periods = AssociateRateCard::ensurePeriods($a);
$__current = AssociateRateCard::currentPeriod($a);
$__clients = AssociateRateCard::clientsOf($a);
$__count = [];
foreach ($__clients as $__c) {
    $__count[(int) ($__c['period_id'] ?? 0)] = ($__count[(int) ($__c['period_id'] ?? 0)] ?? 0) + 1;
}
$__d = static fn (?string $v): string => $v ? htmlspecialchars(Dates::short(substr($v, 0, 10))) : '—';
$__last = end($__periods);
$__max = AssociateRateCard::maxPct();
?>
<div data-rate-card>
  <h3 id="agreements">Agreements and their rates</h3>
  <div class="table-scroll"><table class="list" data-agreement-periods>
    <tr><th>Agreement</th><th>From – to</th><th class="num">First order</th><th class="num">Repeat orders</th><th class="num">Earns for</th><th class="num">Clients registered</th><th>Set by</th></tr>
    <?php foreach ($__periods as $__p): $__isCur = $__current !== null && (int) $__p['id'] === (int) $__current['id']; ?>
      <tr<?= $__isCur ? ' class="row-current"' : '' ?>>
        <td><?= (int) $__p['period_no'] ?><?= $__isCur ? ' <b>(current)</b>' : '' ?></td>
        <td><?= $__d($__p['starts_on']) ?> – <?= $__d($__p['ends_on']) ?></td>
        <td class="num"><?= htmlspecialchars(AssociateRateCard::pct((float) $__p['first_pct'])) ?></td>
        <td class="num"><?= htmlspecialchars(AssociateRateCard::pct((float) $__p['repeat_pct'])) ?></td>
        <td class="num"><?= (int) $__p['earning_months'] ?> months</td>
        <td class="num"><?= (int) ($__count[(int) $__p['id']] ?? 0) ?></td>
        <td class="muted small"><?= $__p['source'] === 'auto' ? 'Renewed automatically (same rates)' : htmlspecialchars((string) ($__p['reason'] ?? '')) ?></td>
      </tr>
    <?php endforeach; ?>
  </table></div>
  <?php if (count($__count) > 1): ?>
    <p class="note" data-groups>Paid now on <?= count($__count) ?> groups of clients: <?= htmlspecialchars(implode(', ', array_map(static function (array $p) use ($__count): string {
        $n = $__count[(int) $p['id']] ?? 0;
        return $n > 0 ? $n . ' at ' . AssociateRateCard::pct((float) $p['first_pct']) . ' / ' . AssociateRateCard::pct((float) $p['repeat_pct']) : '';
    }, $__periods))) ?>.</p>
  <?php endif; ?>
  <?php if (!empty($canPricing) && $__last): ?>
    <details class="card" data-next-agreement><summary>+ Next agreement (renewal)</summary>
      <form method="post" action="/associates/<?= $id ?>/rate-card/next">
        <?= Csrf::field() ?>
        <div class="field-grid">
          <label>Starts on *<input type="date" name="starts_on" required value="<?= htmlspecialchars(date('Y-m-d', strtotime((string) $__last['ends_on'] . ' +1 day'))) ?>"></label>
          <label>Length of this agreement (months) *<input type="number" name="months" required min="1" max="60" step="1" value="<?= (int) AssociateRateCard::monthsBetween((string) $__last['starts_on'], (string) $__last['ends_on']) ?>" placeholder="e.g. 12"><span class="help-line">e.g. 12 = 1 year (1 to 60 months)</span></label>
          <label>Commission on a new client's first order (%) *<input type="number" name="first_pct" required min="0" max="<?= htmlspecialchars((string) $__max) ?>" step="0.01" value="<?= htmlspecialchars((string) (float) $__last['first_pct']) ?>" placeholder="e.g. 3"><span class="help-line">Last agreement: <?= htmlspecialchars(AssociateRateCard::pct((float) $__last['first_pct'])) ?>. Keeping the same is fine. (0 to <?= htmlspecialchars(AssociateRateCard::pct($__max)) ?>)</span></label>
          <label>Commission on a client's repeat orders (%) *<input type="number" name="repeat_pct" required min="0" max="<?= htmlspecialchars((string) $__max) ?>" step="0.01" value="<?= htmlspecialchars((string) (float) $__last['repeat_pct']) ?>" placeholder="e.g. 2"><span class="help-line">Last agreement: <?= htmlspecialchars(AssociateRateCard::pct((float) $__last['repeat_pct'])) ?>. (0 to <?= htmlspecialchars(AssociateRateCard::pct($__max)) ?>)</span></label>
          <label>How long each new client earns (months) *<input type="number" name="earning_months" required min="1" max="120" step="1" value="<?= (int) $__last['earning_months'] ?>" placeholder="e.g. 36"><span class="help-line">From the client's first order. Last agreement: <?= (int) $__last['earning_months'] ?> months. (1 to 120)</span></label>
          <label class="full">Reason *<input type="text" name="reason" required minlength="10" maxlength="300" placeholder="e.g. Renewal agreed in the yearly review"></label>
        </div>
        <p class="note">Clients registered from the start date get these rates. Clients registered before keep theirs. Starting on <?= $__d((string) $__last['starts_on']) ?> changes the current agreement instead (for clients registered from now on).</p>
        <button type="submit">Save the next agreement</button>
      </form>
    </details>
  <?php endif; ?>

  <h3 id="client-rates">Clients and their rates</h3>
  <div class="table-scroll"><table class="list" data-client-rates>
    <tr><th>Client</th><th>Registered</th><th>Agreement</th><th class="num">First order</th><th class="num">Repeat</th><th>First order on</th><th>Earns until</th><?php if (!empty($canPricing)): ?><th>Change</th><?php endif; ?></tr>
    <?php foreach ($__clients as $__c): $__removed = (string) $__c['status'] === 'removed';
        $__ends = (string) ($__c['earns_until'] ?? '');
        $__soon = $__ends !== '' && $__ends >= date('Y-m-d') && $__ends <= AssociateRateCard::addMonths(date('Y-m-d'), 2); ?>
      <tr data-client-rate="<?= (int) $__c['client_id'] ?>">
        <td><a href="/clients/<?= (int) $__c['client_id'] ?>"><?= htmlspecialchars($__c['client_name']) ?></a></td>
        <td><?= $__d($__c['registered_on']) ?></td>
        <td><?= $__c['agreement_no'] !== null ? (int) $__c['agreement_no'] : '—' ?></td>
        <td class="num"><?= htmlspecialchars(AssociateRateCard::pct((float) $__c['first_pct'])) ?></td>
        <td class="num"><?= htmlspecialchars(AssociateRateCard::pct((float) $__c['repeat_pct'])) ?></td>
        <td><?= $__c['has_first'] ? $__d($__c['first_order_on']) : '<span class="muted">no order yet</span>' ?></td>
        <td><?php if ($__removed): ?><span class="badge badge-lost">Removed</span> <small class="muted"><?= htmlspecialchars((string) $__c['reason']) ?></small>
            <?php elseif (!$__c['has_first']): ?><span class="muted">starts at the first order</span>
            <?php elseif ($__ends !== '' && $__ends < date('Y-m-d')): ?><?= $__d($__ends) ?> <span class="badge badge-inactive">ended</span>
            <?php else: ?><?= $__d($__ends) ?> <span class="badge <?= $__soon ? 'badge-warning' : 'badge-active' ?>"><?= $__soon ? 'ends soon' : 'earning' ?></span><?php endif; ?></td>
        <?php if (!empty($canPricing)): ?><td>
          <?php if (!$__removed): ?>
          <details data-change-client-rates><summary class="btn-sm btn-secondary">Change rates / remove</summary>
            <form method="post" action="/associates/<?= $id ?>/clients/<?= (int) $__c['client_id'] ?>/rates">
              <?= Csrf::field() ?>
              <label class="checkbox-label"><input type="radio" name="action" value="change" checked> Change this client's rates</label>
              <div class="field-grid">
                <label>First order (%)<input type="number" name="first_pct" min="0" max="<?= htmlspecialchars((string) $__max) ?>" step="0.01" value="<?= htmlspecialchars((string) (float) $__c['first_pct']) ?>" placeholder="e.g. 3" data-required-when="action=change"></label>
                <label>Repeat orders (%)<input type="number" name="repeat_pct" min="0" max="<?= htmlspecialchars((string) $__max) ?>" step="0.01" value="<?= htmlspecialchars((string) (float) $__c['repeat_pct']) ?>" placeholder="e.g. 2" data-required-when="action=change"></label>
                <label>Earns until<input type="date" name="earns_until" value="<?= htmlspecialchars($__ends) ?>"></label>
              </div>
              <label class="checkbox-label"><input type="radio" name="action" value="remove"> Remove this client from the associate <small class="muted">— no commission on orders whose PI is issued from today; orders whose PI was already sent keep theirs</small></label>
              <label>Reason (shown to the associate) *<input type="text" name="reason" required minlength="10" maxlength="300" placeholder="e.g. Buyer confirmed the associate was not involved"></label>
              <button type="submit" class="btn-sm">Save</button>
            </form>
          </details>
          <?php endif; ?>
        </td><?php endif; ?>
      </tr>
    <?php endforeach; ?>
    <?php if ($__clients === []): ?><tr><td colspan="8" class="muted">No clients yet.</td></tr><?php endif; ?>
  </table></div>
  <p class="muted small">Each client keeps the rates of the agreement under which they were registered, for the months set from their first order. "Change rates / remove": the MD, the ED and "Manage associate rules" only — a reason is required, the associate is told, the Audit Log keeps old and new.</p>
</div>
