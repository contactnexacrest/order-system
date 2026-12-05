<?php use App\Helpers\Csrf; ?>
<?php /* App audit 5 Dec 2026 (owner "approve all", mockup a02): plain title, order by its reference, Approve navy / Reject red outline,
   a reason box that shows its whole placeholder. Same POST routes and field names. Node twin: reviews/queue.njk. */ ?>
<div class="card page-wide">
  <h1>Documents waiting for your review</h1>
  <p class="muted">Approve a document, or reject it with a reason so it goes back for rework.</p>
  <div class="table-scroll">
  <table class="list review-queue-table">
    <tr><th>Order</th><th>Document</th><th>Rev.</th><th>Assigned</th><th>Action</th></tr>
    <?php foreach ($pendingReviews as $r): ?>
    <tr id="review-<?= (int) $r['id'] ?>">
      <td class="nowrap"><a href="/orders/<?= (int) $r['order_id'] ?>"><?= htmlspecialchars((string) (($r['order_reference'] ?? '') !== '' ? $r['order_reference'] : 'Order #' . (int) $r['order_id'])) ?></a></td>
      <td><?= htmlspecialchars((string) $r['document_type_name']) ?><span class="cell-sub"><?= htmlspecialchars((string) ($r['document_reference'] ?? '—')) ?></span></td>
      <td><?= (int) $r['revision_number'] ?></td>
      <td class="nowrap"><?= htmlspecialchars(\App\Helpers\AuditWords::when((string) $r['assigned_at'])) ?></td>
      <td>
        <div style="display:flex;flex-wrap:wrap;gap:6px;align-items:center">
        <form method="post" action="/reviews/<?= (int) $r['id'] ?>/approve" style="margin:0">
          <?= Csrf::field() ?>
          <button type="submit" class="btn-sm">Approve</button>
        </form>
        <form method="post" action="/reviews/<?= (int) $r['id'] ?>/reject" style="display:flex;gap:6px;margin:0;flex:1 1 260px" onsubmit="return confirm('Reject this document? It goes back for rework.');">
          <?= Csrf::field() ?>
          <input type="text" name="comments" placeholder="Reason to reject, e.g. wrong port" required style="flex:1;min-width:180px;width:auto" aria-label="Reason to reject">
          <button type="submit" class="btn-sm btn-danger-outline">Reject</button>
        </form>
        </div>
      </td>
    </tr>
    <?php endforeach; ?>
    <?php if (empty($pendingReviews)): ?>
      <tr><td colspan="5" class="muted">No documents are waiting on your review. A document appears here when someone asks you to check it.</td></tr>
    <?php endif; ?>
  </table>
  </div>
</div>
