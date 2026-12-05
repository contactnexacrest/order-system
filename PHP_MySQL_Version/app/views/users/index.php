<?php use App\Helpers\Csrf;
/* App redesign (owner "approve all", 5 Dec 2026, mockup a11): link tabs with counts, one Find box, "+ Add user" opens the
   create form at the top (#create-user, also the menu's "+ Add user"), Edit + Deactivate side by side, the rest under "More". */
$__tabs = ['active' => 'Active', 'inactive' => 'Inactive', 'archived' => 'Archived']; ?>
<div class="card page-wide">
  <div class="page-header-row">
    <h1 style="margin:0">Users</h1>
    <a class="btn-sm" href="#create-user" data-open-create-user>+ Add user</a>
  </div>
  <p class="muted">Staff logins: add one, edit it, deactivate it or give it a new password.</p>
  <p class="muted small related-pages">Related pages: <a href="/admin/permissions">Roles and permissions &rarr;</a> · <a href="/admin/departments">Departments &rarr;</a></p>
  <details class="small how-it-works" style="margin-bottom:10px">
    <summary>How it works</summary>
    <ul class="muted small">
      <li>When you add a user or force a new password, a temporary password is shown once, on this page. Hand it to the person directly — it is never e-mailed. They must set their own password at the first login.</li>
      <li>Every login also needs the 6-digit code e-mailed to the person.</li>
      <li><strong>Deactivate</strong> stops the login; <strong>Reactivate</strong> lets them log in again. <strong>Archive</strong> (under More) moves a person out of the Active and Inactive lists. Only an archived person with no orders, documents or history can be deleted.</li>
      <li>A <span class="badge badge-protected">Protected</span> founder login cannot be changed by anyone else. They recover their own login with "Forgot password" on the login screen.</li>
    </ul>
  </details>

  <details class="collapsible-section" id="create-user"><?php // D-320: Users & roles › + Add user (/users#create-user opens this fold) ?>
    <summary>+ Add user</summary>
    <form method="post" action="/users/create">
      <?= Csrf::field() ?>
      <div class="kv-grid">
        <label>Name * <input type="text" name="name" placeholder="e.g., Export Executive" required></label>
        <label>Email * <input type="email" name="email" placeholder="e.g., name@example.com" required></label>
        <label>Phone <input type="text" name="phone" placeholder="e.g., +91-0000000000"></label>
        <label>Role
          <select name="role_id">
            <option value="">— none —</option>
            <?php foreach ($roles as $r): ?>
              <option value="<?= (int) $r['id'] ?>"><?= htmlspecialchars($r['name']) ?></option>
            <?php endforeach; ?>
          </select>
        </label>
      </div>
      <?php // D-259: the team incentive switch, on by default; only the MD changes it. ?>
      <?php if (!empty($incentiveCanEdit)): ?><input type="hidden" name="incentive_eligible_present" value="1"><?php endif; ?>
      <label><input type="checkbox" name="incentive_eligible" value="1" checked<?= !empty($incentiveCanEdit) ? '' : ' disabled' ?>> Eligible for team incentive <small class="muted">(on by default; off keeps their share with the company<?= !empty($incentiveCanEdit) ? '' : ' — only the MD can change this' ?>)</small></label>
      <div class="btn-row"><button type="submit" class="btn-sm">Create user</button></div>
    </form>
  </details>

  <nav class="tabs-nav" aria-label="Users by status" data-users-tabs>
    <?php foreach ($__tabs as $__key => $__label): ?>
      <a class="tab-btn" href="/users?status=<?= $__key ?>" aria-selected="<?= $currentStatus === $__key ? 'true' : 'false' ?>"<?= $currentStatus === $__key ? ' aria-current="page"' : '' ?>><?= $__label ?> <span class="portal-count"><?= (int) $statusCounts[$__key] ?></span></a>
    <?php endforeach; ?>
  </nav>
  <div class="filter-row" style="display:flex;gap:8px;flex-wrap:wrap;align-items:center;margin-bottom:8px">
    <input type="search" data-table-filter="#users-list" placeholder="Find a user — e.g. name or e-mail" aria-label="Find a user" autocomplete="off" style="max-width:320px">
  </div>
  <div class="table-scroll">
  <table class="list" id="users-list">
    <tr><th>Name</th><th>Role</th><th>Status</th><th>Last login</th><th>Actions</th></tr>
    <?php foreach ($users as $u): ?>
    <tr>
      <td><?= htmlspecialchars($u['name']) ?><span class="cell-sub"><?= htmlspecialchars($u['email']) ?></span></td>
      <td><?= htmlspecialchars($u['role_name'] ?? '—') ?></td>
      <td>
        <?php if ((int) $u['is_archived'] === 1): ?>
          <span class="badge badge-muted">Archived</span><span class="cell-sub">Since <?= htmlspecialchars(\App\Helpers\Dates::short((string) $u['archived_at'])) ?></span>
        <?php elseif ($u['is_active']): ?>
          <span class="badge badge-success">Active</span>
        <?php else: ?>
          <span class="badge badge-muted">Deactivated</span>
        <?php endif; ?>
        <?php if ($u['force_password_change']): ?><span class="cell-sub">Must change password</span><?php endif; ?>
        <?php if ($u['locked_until']): ?><span class="cell-sub">Locked until <?= htmlspecialchars(\App\Helpers\AuditWords::when((string) $u['locked_until'])) ?></span><?php endif; ?>
      </td>
      <td><?= $u['last_login_at'] ? htmlspecialchars(\App\Helpers\AuditWords::when((string) $u['last_login_at'])) : '<span class="muted">Never</span>' ?></td>
      <td>
        <?php if ((int) $u['is_protected_account'] === 1): ?>
          <span class="badge badge-protected" title="Protected founder login — nobody else can edit, deactivate, archive, delete or reset its password. They recover their own login with &quot;Forgot password&quot; on the login screen." data-protected-user>Protected</span>
        <?php elseif ((int) $u['is_archived'] === 1): ?>
          <div class="action-buttons">
          <form method="post" action="/users/<?= (int) $u['id'] ?>/unarchive" style="display:inline" onsubmit="return confirm('Unarchive <?= htmlspecialchars(addslashes($u['name'])) ?>? They will still need to be separately reactivated to log in again.');">
            <?= Csrf::field() ?>
            <button type="submit" class="btn-sm btn-secondary">Unarchive</button>
          </form>
          <form method="post" action="/users/<?= (int) $u['id'] ?>/delete" style="display:inline" onsubmit="return confirm('Permanently delete <?= htmlspecialchars(addslashes($u['name'])) ?>? This cannot be undone, and only succeeds if they have no order/document/audit history on file.');">
            <?= Csrf::field() ?>
            <button type="submit" class="btn-sm btn-danger-outline">Delete</button>
          </form>
          </div>
        <?php else: ?>
          <div class="action-buttons">
          <a href="/users/<?= (int) $u['id'] ?>/edit" class="btn-sm btn-secondary">Edit</a>
          <form method="post" action="/users/<?= (int) $u['id'] ?>/toggle-active" style="display:inline" onsubmit="return confirm('<?= $u['is_active'] ? 'Deactivate' : 'Reactivate' ?> <?= htmlspecialchars(addslashes($u['name'])) ?>?');">
            <?= Csrf::field() ?>
            <button type="submit" class="btn-sm <?= $u['is_active'] ? 'btn-danger-outline' : '' ?>"><?= $u['is_active'] ? 'Deactivate' : 'Reactivate' ?></button>
          </form>
          <details class="row-more" style="display:inline-block;vertical-align:top">
            <summary class="small">More &#9662;</summary>
            <form method="post" action="/users/<?= (int) $u['id'] ?>/archive" style="display:block;margin:6px 0" onsubmit="return confirm('Archive <?= htmlspecialchars(addslashes($u['name'])) ?>? They will no longer be able to log in, and will move out of the Active/Inactive lists into Archived.');">
              <?= Csrf::field() ?>
              <button type="submit" class="btn-sm btn-secondary">Archive</button>
            </form>
            <form method="post" action="/users/<?= (int) $u['id'] ?>/force-reset-password" style="display:block;min-width:240px" onsubmit="return confirmForceReset(this, '<?= htmlspecialchars(addslashes($u['name'])) ?>');">
              <?= Csrf::field() ?>
              <label class="small">Force a password reset — reason *
                <textarea class="reset-reason" name="reason" rows="2" placeholder="e.g. Forgot the password and has no e-mail access today" required aria-label="Reason for this reset"></textarea>
              </label>
              <button type="submit" class="btn-sm btn-danger-outline">Force reset</button>
            </form>
          </details>
          </div>
        <?php endif; ?>
      </td>
    </tr>
    <?php endforeach; ?>
    <?php if (empty($users)): ?><tr><td colspan="5" class="muted">Nobody here yet. People appear here as you add, deactivate or archive users.</td></tr><?php endif; ?>
  </table>
  </div>
</div>
<script>
function confirmForceReset(form, name) {
  var reasonEl = form.querySelector('.reset-reason');
  if (!reasonEl || reasonEl.value.trim() === '') {
    alert('A reason is required before resetting.');
    return false;
  }
  return confirm('Force-reset the password for ' + name + '? A new one-time temporary password will be generated and shown once. This is logged.');
}
</script>
