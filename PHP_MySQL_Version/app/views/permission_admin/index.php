<?php use App\Helpers\Csrf;
/* App redesign (owner "approve all", 5 Dec 2026, mockup a11): one job per tab (D-472) — Roles · Who can do what ·
   Permissions · Extra rights per person. Every POST comes back to its tab (#perm-roles, #perm-definitions, #perm-extras).
   Forms, routes and field names are unchanged. */
$matrixRole = (string) ($matrixRole ?? '');
$__matrixCols = ($matrixRole !== '' && isset($roleMatrix[$matrixRole])) ? [$matrixRole => $roleMatrix[$matrixRole]] : $roleMatrix;
$__canReports = \App\Helpers\PermittedLinks::currentUserHas('manage_report_access'); // D-379
?>
<div class="card page-wide">
  <h1>Roles and permissions</h1>
  <p class="muted">What each role may do, and the extra rights given to one person.</p>
  <p class="muted small related-pages">Related pages: <a href="/users">Users &rarr;</a> · <a href="/admin/departments">Departments &rarr;</a> · <a href="/admin/self-approval">Self-approval rules &rarr;</a></p>
  <details class="small how-it-works" style="margin-bottom:10px">
    <summary>How it works</summary>
    <ul class="muted small">
      <li>A person can do what their role allows, plus the roles of the departments they belong to, plus any extra right given to them here.</li>
      <li>To change what a role may do, click <strong>Permissions</strong> on its row in the Roles tab. <strong>Who can do what</strong> shows every role side by side (read only).</li>
      <li>A role or permission marked System is used by the app itself and cannot be deleted. Others can be deleted only when nobody uses them.</li>
      <li>An extra right for one person needs a reason and can end on a date; it is in the Audit Log.</li>
    </ul>
  </details>

  <div data-page-tabs id="perm-tabs">
  <div class="tabs-nav" role="tablist">
    <button type="button" class="tab-btn" data-tab-target="perm-roles" aria-selected="true">Roles <span class="portal-count"><?= count($roles) ?></span></button>
    <button type="button" class="tab-btn" data-tab-target="perm-matrix" aria-selected="false">Who can do what</button>
    <button type="button" class="tab-btn" data-tab-target="perm-definitions" aria-selected="false">Permissions <span class="portal-count"><?= count($allPermissions) ?></span></button>
    <button type="button" class="tab-btn" data-tab-target="perm-extras" aria-selected="false">Extra rights per person<?= $overrides !== [] ? ' <span class="portal-count">' . count($overrides) . '</span>' : '' ?></button>
  </div>

  <div class="tab-panel" id="perm-roles" data-page-tab-panel role="tabpanel">
    <div class="table-scroll">
    <table class="list">
      <tr><th>Name</th><th>Description</th><th>System</th><th>Action</th></tr>
      <?php foreach ($roles as $r): ?>
      <tr>
        <td><?= htmlspecialchars($r['name']) ?></td>
        <td><?= htmlspecialchars($r['description'] ?? '—') ?></td>
        <td><?= !empty($r['is_system_role']) ? '<span class="badge badge-muted">System</span>' : '—' ?></td>
        <td>
          <div class="action-buttons">
            <a href="/admin/roles/<?= (int) $r['id'] ?>/edit" class="btn-sm btn-secondary">Edit</a>
            <a href="/admin/roles/<?= (int) $r['id'] ?>/permissions" class="btn-sm btn-secondary">Permissions</a>
            <?php if ($__canReports): ?><a href="/admin/roles/<?= (int) $r['id'] ?>/reports" class="btn-sm btn-secondary">Reports</a><?php endif; ?>
            <?php if (empty($r['is_system_role'])): ?>
            <form method="post" action="/admin/roles/<?= (int) $r['id'] ?>/delete" onsubmit="return confirm('Delete role &quot;<?= htmlspecialchars(addslashes($r['name'])) ?>&quot;? This only works if no user currently has this role.');">
              <?= Csrf::field() ?>
              <button type="submit" class="btn-sm btn-danger-outline">Delete</button>
            </form>
            <?php endif; ?>
          </div>
        </td>
      </tr>
      <?php endforeach; ?>
    </table>
    </div>

    <h3 style="margin-top:16px">Add a role</h3>
    <form method="post" action="/admin/roles" style="display:flex;gap:6px;align-items:center;flex-wrap:wrap">
      <?= Csrf::field() ?>
      <input type="text" name="name" placeholder="Role name — e.g. Quality Inspector" required style="width:240px" aria-label="Role name">
      <input type="text" name="description" placeholder="Description (optional) — e.g. Checks goods before dispatch" style="width:340px" aria-label="Description">
      <button type="submit" class="btn-sm">+ Add role</button>
    </form>
  </div>

  <div class="tab-panel" id="perm-matrix" data-page-tab-panel role="tabpanel">
    <p class="muted small">Read only. To change a role, click <strong>Permissions</strong> on its row in the Roles tab.</p>
    <div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center;margin-bottom:8px">
      <input type="search" data-table-filter="#perm-matrix-table" placeholder="Find a permission — e.g. orders" aria-label="Find a permission" autocomplete="off" style="max-width:300px">
      <form method="get" action="/admin/permissions#perm-matrix" style="display:flex;gap:6px;align-items:center" data-matrix-role-form>
        <label class="inline small" style="margin:0">Role
          <select name="matrix_role" aria-label="Show one role">
            <option value="">All roles</option>
            <?php foreach (array_keys($roleMatrix) as $__rn): ?>
              <option value="<?= htmlspecialchars((string) $__rn) ?>"<?= (string) $__rn === $matrixRole ? ' selected' : '' ?>><?= htmlspecialchars((string) $__rn) ?></option>
            <?php endforeach; ?>
          </select>
        </label>
        <button type="submit" class="btn-sm btn-secondary">Show</button>
      </form>
    </div>
    <div class="table-scroll">
    <table class="list" id="perm-matrix-table">
      <tr>
        <th>Permission</th>
        <?php foreach (array_keys($__matrixCols) as $roleName): ?>
          <th><?= htmlspecialchars($roleName) ?></th>
        <?php endforeach; ?>
      </tr>
      <?php foreach ($allPermissions as $p): ?>
      <tr>
        <td><?= htmlspecialchars($p['name']) ?><span class="cell-sub"><?= htmlspecialchars($p['permission_key']) ?></span></td>
        <?php foreach ($__matrixCols as $perms): ?>
          <td><?= !empty($perms[$p['permission_key']]) ? '✓' : '—' ?></td>
        <?php endforeach; ?>
      </tr>
      <?php endforeach; ?>
    </table>
    </div>
  </div>

  <div class="tab-panel" id="perm-definitions" data-page-tab-panel role="tabpanel">
    <input type="search" data-table-filter="#perm-definitions-table" placeholder="Find a permission — e.g. payments" aria-label="Find a permission" autocomplete="off" style="max-width:300px;margin-bottom:8px">
    <div class="table-scroll">
    <table class="list" id="perm-definitions-table">
      <tr><th>Permission</th><th>Category</th><th>System</th><th>Action</th></tr>
      <?php foreach ($allPermissions as $p): ?>
      <tr>
        <td><?= htmlspecialchars($p['name']) ?><span class="cell-sub"><?= htmlspecialchars($p['permission_key']) ?></span></td>
        <td><?= htmlspecialchars($p['category'] ?? '—') ?></td>
        <td><?= !empty($p['is_system_permission']) ? '<span class="badge badge-muted">System</span>' : '—' ?></td>
        <td>
          <div class="action-buttons">
            <a href="/admin/permission-definitions/<?= (int) $p['id'] ?>/edit" class="btn-sm btn-secondary">Edit</a>
            <?php if (empty($p['is_system_permission'])): ?>
            <form method="post" action="/admin/permission-definitions/<?= (int) $p['id'] ?>/delete" onsubmit="return confirm('Delete permission &quot;<?= htmlspecialchars(addslashes($p['name'])) ?>&quot;? This only works if it is not currently granted to any role or user.');">
              <?= Csrf::field() ?>
              <button type="submit" class="btn-sm btn-danger-outline">Delete</button>
            </form>
            <?php endif; ?>
          </div>
        </td>
      </tr>
      <?php endforeach; ?>
    </table>
    </div>

    <h3 style="margin-top:16px">Add a permission</h3>
    <p class="muted small">A new permission only starts to control something once the app is updated to check it.</p>
    <form method="post" action="/admin/permission-definitions" style="display:flex;gap:6px;align-items:center;flex-wrap:wrap">
      <?= Csrf::field() ?>
      <input type="text" name="permission_key" placeholder="Technical name — e.g. manage_widgets" required style="width:240px" aria-label="Permission key">
      <input type="text" name="name" placeholder="Name — e.g. Manage widgets" required style="width:200px" aria-label="Display name">
      <input type="text" name="category" placeholder="Category (optional) — e.g. Orders" style="width:180px" aria-label="Category">
      <input type="text" name="description" placeholder="Description (optional)" style="width:240px" aria-label="Description">
      <button type="submit" class="btn-sm">+ Add permission</button>
    </form>
  </div>

  <div class="tab-panel" id="perm-extras" data-page-tab-panel role="tabpanel">
    <div class="table-scroll">
    <table class="list">
      <tr><th>Person</th><th>Permission</th><th>Reason</th><th>Given by</th><th>Until</th><th>Action</th></tr>
      <?php foreach ($overrides as $o): ?>
      <tr>
        <td><?= htmlspecialchars($o['user_name']) ?></td>
        <td><?= htmlspecialchars($o['permission_name']) ?></td>
        <td><?= htmlspecialchars($o['reason'] ?? '') ?></td>
        <td><?= htmlspecialchars($o['granted_by_name'] ?? '—') ?><span class="cell-sub"><?= htmlspecialchars(\App\Helpers\AuditWords::when((string) $o['granted_at'])) ?></span></td>
        <td><?php if ($o['expires_at'] === null): ?>—<?php else: ?><?= htmlspecialchars(\App\Helpers\Dates::short((string) $o['expires_at'])) ?><?= $o['expires_at'] < date('Y-m-d') ? ' <span class="badge badge-muted">Ended</span>' : '' ?><?php endif; ?></td>
        <td>
          <form method="post" action="/admin/permissions/<?= (int) $o['id'] ?>/remove" style="display:inline" onsubmit="return confirm('Remove this extra permission?');">
            <?= Csrf::field() ?>
            <button type="submit" class="btn-sm btn-danger-outline">Remove</button>
          </form>
        </td>
      </tr>
      <?php endforeach; ?>
      <?php if (empty($overrides)): ?>
        <tr><td colspan="6" class="muted">No extra rights given yet. Give one below when a person needs a right their role does not have.</td></tr>
      <?php endif; ?>
    </table>
    </div>

    <h3 style="margin-top:16px">Give an extra right</h3>
    <form method="post" action="/admin/permissions/grant" style="display:flex;gap:6px;align-items:center;flex-wrap:wrap">
      <?= Csrf::field() ?>
      <select name="user_id" aria-label="User">
        <?php foreach ($allUsers as $u): ?>
          <option value="<?= (int) $u['id'] ?>"><?= htmlspecialchars($u['name']) ?> — <?= htmlspecialchars($u['role_name'] ?? 'No role') ?></option>
        <?php endforeach; ?>
      </select>
      <select name="permission_id" aria-label="Permission">
        <?php foreach ($allPermissions as $p): ?>
          <option value="<?= (int) $p['id'] ?>"><?= htmlspecialchars($p['name']) ?></option>
        <?php endforeach; ?>
      </select>
      <input type="text" name="reason" placeholder="Reason (min <?= $minReasonLength ?> chars) — e.g. Covers payments while on leave" required minlength="<?= $minReasonLength ?>" style="width:320px" aria-label="Reason">
      <label class="inline small">Until <input type="date" name="expires_at" min="<?= date('Y-m-d') ?>" aria-label="Until (optional end date)"></label>
      <button type="submit" class="btn-sm">Grant</button>
    </form>
  </div>
  </div>
</div>
