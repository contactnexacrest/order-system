<?php
use App\Helpers\Csrf;
use App\Services\EmailPolicy;
use App\Services\StaffRouting;
/** D-280 / D-281: Admin › E-mail settings. Expects $matrix, $testingMode, $owners, $staff. */
?>
<div class="card" data-testid="email-settings">
  <h1>E-mail settings</h1>
  <p class="muted small">Each e-mail the app sends, and to whom.
    <span class="badge badge-must">MUST</span> = always sent, cannot be switched off (log-in, account access and confirming new bank details).
    <span class="badge badge-should">SHOULD</span> = on when installed.
    <span class="badge badge-optional">OPTIONAL</span> = off when installed.
    Every change needs a reason and is in the Audit Log. Each staff member can still turn off their own non-MUST e-mails under My Account.</p>

  <form method="post" action="/admin/email-settings">
    <?= Csrf::field() ?>
    <div class="alert alert-warning email-testing-mode">
      <label class="checkbox-label"><input type="checkbox" name="testing_mode" value="1" <?= $testingMode ? 'checked' : '' ?> data-testid="email-testing-mode">
        <b>Testing mode — hold all e-mails to buyers and suppliers</b></label>
      <p class="small" style="margin:4px 0 0">When ON, e-mails to buyers and suppliers are not sent (the screen says so and shows the link to copy). Staff and associate e-mails, and every MUST e-mail, still go out.</p>
    </div>

    <?php
    // Settings redesign (s6, 5 Dec 2026): one tab per section; still ONE form with one reason, so the
    // switches in the closed tabs are posted with the rest, exactly as before.
    $__tabs = ['A' => ['email-login', 'Log-in &amp; access'], 'B' => ['email-orders', 'Orders &amp; documents'], 'C' => ['email-associates', 'Associates'], 'D' => ['email-staff', 'Staff'], 'E' => ['email-alerts', 'Alerts &amp; targets']];
    ?>
    <div data-page-tabs>
      <div class="tabs-nav" role="tablist">
        <?php $__first = true; foreach ($__tabs as [$__id, $__name]): ?>
          <button type="button" class="tab-btn" data-tab-target="<?= $__id ?>" aria-selected="<?= $__first ? 'true' : 'false' ?>"><?= $__name ?></button>
        <?php $__first = false; endforeach; ?>
      </div>

    <?php foreach (EmailPolicy::GROUPS as $group => $groupTitle): ?>
      <div class="tab-panel" id="<?= $__tabs[$group][0] ?>" data-page-tab-panel>
      <h2><?= htmlspecialchars($group . '. ' . $groupTitle) ?></h2>
      <div class="table-scroll">
      <table class="list email-settings-table">
        <tr><th>E-mail</th><th>Tier</th><?php foreach (EmailPolicy::AUDIENCES as $aud => $audLabel): ?><th class="text-center"><?= htmlspecialchars($audLabel) ?></th><?php endforeach; ?></tr>
        <?php foreach (EmailPolicy::KINDS as $kind => $def): if ($def['group'] !== $group) { continue; } ?>
          <?php $tiers = array_unique(array_values($def['audiences'])); $tierLabel = in_array('must', $tiers, true) ? 'must' : (in_array('should', $tiers, true) ? 'should' : 'optional'); ?>
          <tr data-email-kind="<?= htmlspecialchars($kind) ?>">
            <td><?= htmlspecialchars($def['label']) ?><?php if (!empty($def['access_critical'])): ?> <span class="muted small">(access-critical)</span><?php endif; ?></td>
            <td><span class="badge badge-<?= $tierLabel ?>"><?= strtoupper($tierLabel) ?></span></td>
            <?php foreach (EmailPolicy::AUDIENCES as $aud => $audLabel): $cell = $matrix[$kind][$aud] ?? null; ?>
              <td class="text-center">
                <?php if ($cell === null): ?><span class="muted">—</span>
                <?php elseif ($cell['tier'] === 'must'): ?><span class="badge badge-must" title="Always sent">&#128274; ON</span>
                <?php else: ?>
                  <label class="checkbox-label" style="justify-content:center"><input type="checkbox" name="on[<?= htmlspecialchars($kind . '|' . $aud) ?>]" value="1" <?= $cell['on'] ? 'checked' : '' ?> aria-label="<?= htmlspecialchars($def['label'] . ' — ' . $audLabel) ?>">
                    <?php if ($cell['tier'] === 'optional'): ?><span class="muted small">optional</span><?php endif; ?></label>
                <?php endif; ?>
              </td>
            <?php endforeach; ?>
          </tr>
        <?php endforeach; ?>
      </table>
      </div>
      <?php if ($group === 'B'): ?>
        <p class="muted small">Associate column for documents = a copy of the buyer's document e-mail to the introducing associate (only when their access level shows order documents).</p>
      <?php elseif ($group === 'D'): ?>
        <p class="muted small">Staff e-mails about an order go only to the people of the relevant department on that order (its department owner and the department's assignees). With nobody from that department on the order, the department's manager is e-mailed with an "assign someone" note; with no manager, the Managing Director. The Managing Director, Executive Director and Order Coordinator see routine events in the app only.</p>
      <?php endif; ?>
      </div>
    <?php endforeach; ?>

    <div class="tab-panel" id="email-alerts" data-page-tab-panel>
    <h2>E. Company compliance alerts — who is told</h2>
    <p class="muted small">Company-level alerts (not about one order) go by e-mail to the responsible person and the backup (for leave). Not set: the department's manager, then the Managing Director. Everyone who saw these alerts before still sees them in the app.</p>
    <div class="table-scroll">
    <table class="list">
      <tr><th>Alert</th><th>Responsible person</th><th>Backup person</th></tr>
      <?php foreach (StaffRouting::COMPANY_ITEMS as $item => [$itemLabel, $dept]): $o = $owners[$item]; ?>
        <tr>
          <td><?= htmlspecialchars($itemLabel) ?></td>
          <?php foreach (['responsible' => 'responsible_user_id', 'backup' => 'backup_user_id'] as $field => $col): ?>
            <td><select name="owners[<?= htmlspecialchars($item) ?>][<?= $field ?>]" aria-label="<?= htmlspecialchars($itemLabel . ' — ' . $field) ?>">
              <option value="">Not set (department manager, then MD)</option>
              <?php foreach ($staff as $u): ?><option value="<?= (int) $u['id'] ?>" <?= (int) $u['id'] === (int) ($o[$col] ?? 0) ? 'selected' : '' ?>><?= htmlspecialchars((string) $u['name']) ?></option><?php endforeach; ?>
            </select></td>
          <?php endforeach; ?>
        </tr>
      <?php endforeach; ?>
    </table>
    </div>

    <h3>Sales target alerts — who is told</h3>
    <div class="table-scroll">
    <table class="list">
      <tr><th>Alert</th><th>Goes to</th></tr>
      <?php // Owner decision D-378: the sales target alerts — tick who is told (nobody ticked: the MD). Chips show who is ticked; "Change" opens the full list for that one alert. ?>
      <?php foreach (\App\Services\SalesTargetService::ALERTS as $__kind => [, $__label]): $__ticked = $targetAlerts[$__kind] ?? []; ?>
        <tr id="target-alert-<?= htmlspecialchars($__kind) ?>">
          <td><?= htmlspecialchars($__label) ?></td>
          <td>
            <div class="target-alert-chips" data-testid="target-alert-chips-<?= htmlspecialchars($__kind) ?>">
              <?php $__shown = 0; foreach ($staff as $u): if (!in_array((int) $u['id'], $__ticked, true)) { continue; } $__shown++; ?>
                <span class="chip chip-info"><?= htmlspecialchars((string) $u['name']) ?></span>
              <?php endforeach; ?>
              <?php if ($__shown === 0): ?><span class="chip chip-grey">Nobody ticked — the Managing Director</span><?php endif; ?>
            </div>
            <details class="target-alert-change" style="margin-top:6px">
              <summary class="btn-sm btn-secondary">Change</summary>
              <div style="margin-top:6px">
                <?php foreach ($staff as $u): ?>
                  <label style="display:inline-block;margin-right:12px"><input type="checkbox" name="target_alerts[<?= htmlspecialchars($__kind) ?>][]" value="<?= (int) $u['id'] ?>"<?= in_array((int) $u['id'], $__ticked, true) ? ' checked' : '' ?>> <?= htmlspecialchars((string) $u['name']) ?></label>
                <?php endforeach; ?>
              </div>
            </details>
          </td>
        </tr>
      <?php endforeach; ?>
    </table>
    </div>
    <input type="hidden" name="target_alerts_present" value="1">
    <p class="muted small">Sales target alerts: not changed here, the defaults are the MD and the ED (the company is behind; a target is due for review) and the MD and the Sales/Export Manager (a confirmed order has no salesperson). Nobody ticked: the MD.</p>
    </div>
    </div>

    <label>Reason for this change *<input type="text" name="reason" required minlength="10" maxlength="500" placeholder="e.g. Testing finished — buyer e-mails on again"></label>
    <button type="submit" data-testid="email-settings-save">Save</button>
  </form>
</div>
