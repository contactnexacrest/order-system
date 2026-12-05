<?php
/**
 * App audit 5 Dec 2026 (mockup a03): "Quotation requests" (the same name as the menu) — tabs Waiting (n) /
 * Resolved (last 20, "Show all"); each waiting request is a card, the details on the left and the decision on the
 * right (stacked on a phone). Same POST routes and field names as before.
 */
$listView = !empty($kanbanUser);
?>
<div class="card page-wide">
  <div class="page-header-row">
    <div>
      <h1>Quotation requests</h1>
      <p class="muted" style="margin:0;">Requests buyers send from the public quotation form. Accepting one creates the client — you then create the order and the Quotation yourself.</p>
    </div>
    <?php if (!empty($kanbanUser)): ?><div class="btn-row" style="margin-top:0;"><a class="btn-sm btn-secondary" href="/client-intake">Switch to board view</a></div><?php endif; ?>
  </div>

  <div data-page-tabs>
    <div class="tabs-nav" role="tablist" aria-label="Quotation requests">
      <button type="button" class="tab-btn" role="tab" data-tab-target="waiting" aria-selected="true">Waiting <span class="nav-badge"><?= count($pending) ?></span></button>
      <button type="button" class="tab-btn" role="tab" data-tab-target="resolved" aria-selected="false"><?= !empty($resolvedAll) ? 'Resolved (all)' : 'Resolved (last 20)' ?></button>
    </div>

    <div id="waiting" data-page-tab-panel>
      <?php if (empty($pending)): ?>
        <p class="muted empty-line">No requests waiting. A request a buyer sends from the public quotation form appears here.</p>
      <?php endif; ?>
      <?php foreach ($pending as $s): ?>
      <div class="edit-price-cols intake-request" data-intake-request style="border:1px solid var(--line);border-radius:12px;padding:.9rem 1rem;margin-bottom:.8rem;background:#fff;">
        <?php require __DIR__ . '/_details.php'; ?>
        <?php require __DIR__ . '/_decision.php'; ?>
      </div>
      <?php endforeach; ?>
    </div>

    <div id="resolved" data-page-tab-panel>
      <?php require __DIR__ . '/_resolved_table.php'; ?>
    </div>
  </div>
</div>
