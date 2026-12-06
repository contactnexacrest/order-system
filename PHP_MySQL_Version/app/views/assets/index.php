<?php
use App\Helpers\Csrf;
use App\Services\AuthService;
use App\Services\PermissionService;
$__u = AuthService::currentUser();
$canDelete = $__u && PermissionService::can((int) $__u['id'], $__u['role_id'] !== null ? (int) $__u['role_id'] : null, 'delete_assets');
$__founder = $__u && (int) ($__u['is_protected_account'] ?? 0) === 1;
?>
<div class="card">
  <h1>Asset Management</h1>
  <p class="muted">The company logo, company seal, fallback signature (the old company-wide signature: used only when no signatory is set at all, and on documents made before signatories existed) and PDF watermark image are shown below. Per-signatory signatures and designation seals are managed from <a href="/signatories">Signatories &amp; Designations</a>. Only the Managing Director or the Executive Director can change the company seal or the fallback signature.</p>

  <div class="asset-grid">
    <?php
    $types = [
      'logo'         => 'Company Logo',
      'signature'    => 'Fallback signature',
      'seal'         => 'Company Seal',
      'watermark'    => 'PDF Watermark',
    ];
    foreach ($types as $type => $label):
      $current = $active[$type][0] ?? null;
      $history = array_filter($assets, fn($a) => $a['asset_type'] === $type && (int) $a['is_active'] === 0);
      $__locked = in_array($type, \App\Services\FounderAssetGuard::FOUNDER_ONLY_TYPES, true) && !$__founder; // D-514
    ?>
      <div class="asset-tile">
        <h3><?= htmlspecialchars($label) ?></h3>
        <?php if ($current): ?>
          <img src="/company-assets/preview?type=<?= urlencode($type) ?>" alt="<?= htmlspecialchars($label) ?>" class="asset-preview">
          <p class="muted small">Current: <?= htmlspecialchars($current['name']) ?> · uploaded <?= htmlspecialchars($current['uploaded_at']) ?></p>
        <?php else: ?>
          <p class="muted small">No asset on file yet.</p>
        <?php endif; ?>
        <?php if ($__locked): ?>
        <p class="muted small" data-founder-locked>Only the Managing Director or the Executive Director can change this.</p>
        <?php else: ?>
        <form method="post" action="/company-assets/replace" enctype="multipart/form-data">
          <?= Csrf::field() ?>
          <input type="hidden" name="asset_type" value="<?= htmlspecialchars($type) ?>">
          <input type="text" name="name" placeholder="<?= htmlspecialchars($label) ?>" aria-label="Name">
          <input type="file" name="file" accept=".png,.jpg,.jpeg,.svg" required aria-label="File">
          <button type="submit">Replace</button>
        </form>
        <?php endif; ?>

        <?php if ($history): ?>
          <details class="asset-history">
            <summary class="muted small">Previous uploads (<?= count($history) ?>)</summary>
            <ul class="asset-history-list">
              <?php foreach ($history as $old): ?>
                <li>
                  <?= htmlspecialchars($old['name']) ?> · <?= htmlspecialchars($old['uploaded_at']) ?>
                  <?php if ($canDelete && !$__locked): ?>
                    <form method="post" action="/company-assets/<?= (int) $old['id'] ?>/delete" style="display:inline" onsubmit="return confirm('Permanently delete this old upload? This cannot be undone.');">
                      <?= Csrf::field() ?>
                      <button type="submit" class="btn-sm btn-danger-outline">Delete</button>
                    </form>
                  <?php endif; ?>
                </li>
              <?php endforeach; ?>
            </ul>
          </details>
        <?php endif; ?>
      </div>
    <?php endforeach; ?>
  </div>
</div>
