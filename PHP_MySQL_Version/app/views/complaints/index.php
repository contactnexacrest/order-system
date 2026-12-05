<div class="card page-wide">
  <div class="page-header-row">
    <div>
      <h1>Complaints</h1>
      <p class="muted" style="margin:0;">Process issues clients flagged on any order for us to fix next time (not disputes) · <?= count($complaints) ?> shown.</p>
    </div>
    <?php if (!empty($kanbanUser)): ?><div class="btn-row" style="margin-top:0;"><a class="btn-sm btn-secondary" href="/complaints">Switch to board view</a></div><?php endif; ?>
  </div>

  <?php $listOfBoard = !empty($kanbanUser); include __DIR__ . '/_filters.php'; ?>

  <?php if (empty($complaints)): ?>
    <p class="muted empty-line">No complaints here. A complaint a client raises in the portal, or one you log on an order's Complaints page, appears in this list.</p>
  <?php else: ?>
  <div class="card-grid">
    <?php foreach ($complaints as $c): $kanbanCard = false; include __DIR__ . '/_card.php'; endforeach; ?>
  </div>
  <?php endif; ?>
</div>
