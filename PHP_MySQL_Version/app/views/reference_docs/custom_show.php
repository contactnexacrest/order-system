<?php
use App\Services\AuthService;
use App\Services\PermissionService;
$currentUser = AuthService::currentUser();
$canManageSettings = $currentUser && PermissionService::can((int) $currentUser['id'], $currentUser['role_id'] !== null ? (int) $currentUser['role_id'] : null, 'manage_company_settings');
?>
<div class="card page-wide">
  <h1><?= htmlspecialchars($doc['title']) ?></h1>
  <?php if ($canManageSettings || !empty($doc['file_path'])): ?>
    <p class="btn-row">
      <?php if (!empty($doc['file_path'])): ?><a href="/reference-docs/custom/<?= (int) $doc['id'] ?>/download" class="btn-sm">Download <?= htmlspecialchars($doc['file_original_name']) ?></a><?php endif; ?>
      <?php if ($canManageSettings): ?><a href="/reference-docs/custom/<?= (int) $doc['id'] ?>/edit" class="btn-sm btn-secondary">Edit</a><?php endif; ?>
    </p>
  <?php endif; ?>

  <?php if ($contentHtml === null): ?>
    <p class="muted">No typed content on this entry.<?= !empty($doc['file_path']) ? ' See the attached file above.' : '' ?></p>
  <?php else: ?>
    <div class="reference-doc-content"><?= $contentHtml ?></div>
  <?php endif; ?>
  <p class="muted small">Last updated: <?= htmlspecialchars(!empty($doc['updated_at']) ? \App\Helpers\AuditWords::when((string) $doc['updated_at']) : '—') ?></p>
</div>
