<?php use App\Helpers\Csrf;
/* App redesign (owner "approve all", 5 Dec 2026, mockup a11): one table, a rule per row and a role per column, instead of a
   grid of every role under each rule. Same form and field names (<rule key>[] = role ids). Decision numbers in the
   rule wording are not shown. */
$__plain = static fn (string $label): string => trim((string) preg_replace('/\s*\(D-\d+\)/', '', $label)); ?>
<div class="card page-wide">
  <h1>Self-approval rules</h1>
  <p class="muted">Tick the roles that may approve their <b>own</b> work, rule by rule.</p>
  <p class="muted small related-pages">Related pages: <a href="/admin/permissions">Roles and permissions &rarr;</a> · <a href="/admin/departments">Departments &rarr;</a></p>
  <details class="small how-it-works" style="margin-bottom:10px">
    <summary>How it works</summary>
    <ul class="muted small">
      <li>Normally a second person approves what someone else created. A ticked role may also approve its own work for that rule.</li>
      <li>A person qualifies when any of their roles is ticked: their main role, the department they are logged in as, or a department membership.</li>
      <li>Leave a rule with no role ticked so that nobody approves their own work for it.</li>
      <li>Every self-approval is written to the Audit Log. Only Super Admins can change this page; every change is logged.</li>
    </ul>
  </details>
  <form method="post" action="/admin/self-approval">
    <?= Csrf::field() ?>
    <div class="table-scroll">
    <table class="list self-approval-matrix" id="self-approval-matrix">
      <tr><th>Rule</th><?php foreach ($roles as $r): ?><th class="small"><?= htmlspecialchars((string) $r['name']) ?></th><?php endforeach; ?></tr>
      <?php foreach ($rules as $key => $label): $__n = count($current[$key]); ?>
      <tr id="rule-<?= htmlspecialchars($key) ?>">
        <td style="min-width:260px"><?= htmlspecialchars($__plain((string) $label)) ?><span class="cell-sub" data-ticked-count><?= $__n === 0 ? 'Nobody self-approves' : $__n . ($__n === 1 ? ' role ticked' : ' roles ticked') ?></span></td>
        <?php foreach ($roles as $r): ?>
          <td style="text-align:center"><input type="checkbox" name="<?= htmlspecialchars($key) ?>[]" value="<?= (int) $r['id'] ?>"<?= in_array((int) $r['id'], $current[$key], true) ? ' checked' : '' ?> aria-label="<?= htmlspecialchars((string) $r['name']) ?> — <?= htmlspecialchars($__plain((string) $label)) ?>"></td>
        <?php endforeach; ?>
      </tr>
      <?php endforeach; ?>
    </table>
    </div>
    <div class="btn-row"><button type="submit">Save rules</button></div>
  </form>
</div>
