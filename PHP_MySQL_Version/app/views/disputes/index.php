<div class="card page-wide">
  <div class="page-header-row">
    <div>
      <h1>Disputes</h1>
      <p class="muted" style="margin:0;">Disputes on all orders · <?= count($disputes) ?> shown. A dispute is raised from its order's Disputes page.</p>
    </div>
    <?php if (!empty($kanbanUser)): ?><div class="btn-row" style="margin-top:0;"><a class="btn-sm btn-secondary" href="/disputes">Switch to board view</a></div><?php endif; ?>
  </div>

  <?php $listOfBoard = !empty($kanbanUser); include __DIR__ . '/_filters.php'; ?>

  <?php if (empty($disputes)): ?>
    <p class="muted empty-line">No disputes here. A dispute logged from an order's Disputes page appears in this list.</p>
  <?php else: ?>
  <div class="card-grid">
    <?php foreach ($disputes as $d): $kanbanCard = false; include __DIR__ . '/_card.php'; endforeach; ?>
  </div>
  <?php endif; ?>
</div>
