<?php
use App\Helpers\AuditWords;
use App\Helpers\Csrf;
use App\Services\AuthService;
use App\Services\PermissionService;
$currentUser = AuthService::currentUser();
$canManageSettings = $currentUser && PermissionService::can((int) $currentUser['id'], $currentUser['role_id'] !== null ? (int) $currentUser['role_id'] : null, 'manage_company_settings');
?>
<div class="card page-wide">
  <h1>Reference library</h1>
  <p class="muted">Stage Gate conditions, hard-rules quick reference, the cross-verification checklist, and the sales-process SOPs — kept here so any staff member can look them up without asking around.</p>

  <div class="table-scroll"><table class="list">
    <tr><th>Document</th><th>Last updated</th><th></th></tr>
    <?php foreach ($docs as $d): ?>
      <tr>
        <td><?= htmlspecialchars($d['name']) ?></td>
        <td class="nowrap"><?= $d['updated_at'] ? htmlspecialchars(AuditWords::when((string) $d['updated_at'])) : '<span class="muted">not yet entered</span>' ?></td>
        <td><a href="/reference-docs/<?= htmlspecialchars($d['code']) ?>" class="btn-sm">View</a></td>
      </tr>
    <?php endforeach; ?>
  </table></div>

  <div class="section">
    <h2>Other reference documents</h2>
    <p class="muted small">Freely add/edit/delete — for anything that isn't one of the fixed documents above. Each can carry typed content, an uploaded file (PDF/Word/Excel), or both. <?php if ($canManageSettings): ?>A document can also be filed under a <a href="/reference-docs/categories">category</a> that restricts who sees it — uncategorized documents (the default) stay visible to everyone.<?php endif; ?></p>
    <div class="table-scroll"><table class="list">
      <tr><th>Title</th><th>Category</th><th>File</th><th>Last updated</th><th></th></tr>
      <?php foreach ($customDocs as $d): ?>
        <tr>
          <td><?= htmlspecialchars($d['title']) ?></td>
          <td><?= $d['category_name'] ? htmlspecialchars($d['category_name']) : '<span class="muted">—</span>' ?></td>
          <td>
            <?php if (!empty($d['file_path'])): ?>
              <a href="/reference-docs/custom/<?= (int) $d['id'] ?>/download"><?= htmlspecialchars($d['file_original_name']) ?></a>
            <?php else: ?>
              <span class="muted">—</span>
            <?php endif; ?>
          </td>
          <td>
            <span class="nowrap"><?= htmlspecialchars(AuditWords::when((string) $d['updated_at'])) ?></span>
            <?php if (!empty($d['updated_by_name'])): ?><span class="cell-sub">by <?= htmlspecialchars($d['updated_by_name']) ?></span><?php endif; ?>
          </td>
          <td><div class="btn-row" style="flex-wrap:nowrap">
            <a href="/reference-docs/custom/<?= (int) $d['id'] ?>" class="btn-sm">View</a>
            <?php if ($canManageSettings): ?>
            <a href="/reference-docs/custom/<?= (int) $d['id'] ?>/edit" class="btn-sm btn-secondary">Edit</a>
            <form method="post" action="/reference-docs/custom/<?= (int) $d['id'] ?>/delete" style="display:inline" onsubmit="return confirm('Delete &quot;<?= htmlspecialchars(addslashes($d['title'])) ?>&quot; from the Reference Library? Any uploaded file stays on disk, but this entry and its typed content are removed.');">
              <?= Csrf::field() ?>
              <button type="submit" class="btn-sm btn-danger-outline">Delete</button>
            </form>
            <?php endif; ?>
          </div></td>
        </tr>
      <?php endforeach; ?>
      <?php if (empty($customDocs)): ?>
        <tr><td colspan="5" class="muted">No other reference documents yet. Documents added with + Add reference document appear here.</td></tr>
      <?php endif; ?>
    </table></div>
    <?php if ($canManageSettings): ?>
    <p class="btn-row">
      <a href="/reference-docs/custom/create" class="btn-sm">+ Add reference document</a>
      <a href="/reference-docs/categories" class="btn-sm btn-secondary">Manage categories</a>
    </p>
    <?php endif; ?>
  </div>
</div>
