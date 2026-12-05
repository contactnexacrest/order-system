<?php use App\Helpers\Csrf; ?>
<div class="card page-wide">
  <h1>Compliance Task Types</h1>
  <p class="muted">The checklist of compliance/pre-closure tasks (ECGC Cover, Pre-Shipment Inspection, etc.) that appears on every order's own page. Add, rename, or deactivate task names here — deactivating removes a task from every order's checklist going forward without touching any status already recorded against it. The checklist itself is worked on each order's own page by whoever has the "Compliance checklist" permission — not on this screen.</p>

  <div class="section">
    <div class="list-add"><a href="/compliance-task-types/create" class="btn">+ Add task type</a></div>

    <table class="list">
      <tr><th>Task Name</th><th>When</th><th>Status</th><th>Actions</th></tr>
      <?php if (empty($taskTypes)): ?>
      <tr><td colspan="4" class="muted">No compliance task types yet — add the first one above.</td></tr>
      <?php endif; ?>
      <?php foreach ($taskTypes as $t): ?>
      <tr>
        <td><?= htmlspecialchars($t['name']) ?></td>
        <td><?= htmlspecialchars(\App\Repositories\ComplianceTaskTypeRepository::PHASES[$t['phase'] ?? 'shipment'] ?? $t['phase']) ?></td>
        <td><span class="badge <?= $t['is_active'] ? 'badge-active' : 'badge-inactive' ?>"><?= $t['is_active'] ? 'Active' : 'Inactive' ?></span></td>
        <td><div class="row-actions">
          <a href="/compliance-task-types/<?= (int) $t['id'] ?>/edit" class="btn-sm btn-secondary">Edit</a>
          <form method="post" action="/compliance-task-types/<?= (int) $t['id'] ?>/toggle" style="display:inline" data-confirm="<?= htmlspecialchars(($t['is_active'] ? 'Deactivate' : 'Reactivate') . ' "' . $t['name'] . '"?', ENT_QUOTES) ?>">
            <?= Csrf::field() ?>
            <button type="submit" class="btn-sm <?= $t['is_active'] ? 'btn-danger-outline' : 'btn-secondary' ?>"><?= $t['is_active'] ? 'Deactivate' : 'Reactivate' ?></button>
          </form>
          <form method="post" action="/compliance-task-types/<?= (int) $t['id'] ?>/delete" style="display:inline" data-confirm="<?= htmlspecialchars('Permanently delete "' . $t['name'] . '"? This only works if no order has ever recorded a status against it — otherwise deactivate it instead.', ENT_QUOTES) ?>">
            <?= Csrf::field() ?>
            <button type="submit" class="btn-sm btn-danger-outline">Delete</button>
          </form>
        </div></td>
      </tr>
      <?php endforeach; ?>
    </table>
  </div>
</div>
