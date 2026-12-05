<?php
use App\Helpers\Csrf;
use App\Helpers\AuditWords;
// App audit 5 Dec 2026: each complaint is a card (not a navy pill summary); dates "04 Dec 2026, 22:12"; sentence case.
$statusLabel = static function (string $status): string {
    return match ($status) {
        'acknowledged' => 'Acknowledged',
        'resolved' => 'Resolved',
        default => 'Open',
    };
};
$statusBadge = static fn (string $status): string => match ($status) { 'resolved' => 'badge-success', 'acknowledged' => 'badge-warning', default => 'badge-danger' };
?>
<div class="card page-wide">
  <p class="muted small"><a href="/orders/<?= (int) $order['id'] ?>">&larr; Back to order <?= htmlspecialchars($order['order_reference']) ?></a></p>
  <h1>Complaints — <?= htmlspecialchars($order['order_reference']) ?></h1>
  <p class="muted"><?= htmlspecialchars($order['company_legal_name']) ?></p>
  <p class="muted small">A process issue the client flagged for us to fix next time — separate from disputes, and open whatever the order's status.</p>

  <?php if ($canManage): ?>
  <div class="section">
    <h2>Log a complaint</h2>
    <p class="muted small">For a complaint the client raised by phone or email instead of through the portal.</p>
    <form method="post" action="/orders/<?= (int) $order['id'] ?>/complaints">
      <?= Csrf::field() ?>
      <label class="full">Description *
        <textarea name="description" required rows="3" placeholder="Describe the issue the client raised" style="width:100%"></textarea>
      </label>
      <button type="submit" class="btn-sm">Log complaint</button>
    </form>
  </div>
  <?php endif; ?>

  <div class="section">
    <h2>Complaint log</h2>
    <?php foreach ($complaints as $c): ?>
      <div class="card-nested complaint-entry" data-complaint-entry id="complaint-<?= (int) $c['id'] ?>">
        <div class="entity-card-header">
          <strong>Raised <?= htmlspecialchars(AuditWords::when((string) $c['created_at'])) ?></strong>
          <span class="badge <?= $statusBadge((string) $c['status']) ?>" data-complaint-status><?= htmlspecialchars($statusLabel($c['status'])) ?></span>
        </div>
        <p><?= nl2br(htmlspecialchars($c['description'])) ?></p>
        <?php if ($c['resolved_at']): ?><p class="muted small">Resolved: <?= htmlspecialchars(AuditWords::when((string) $c['resolved_at'])) ?></p><?php endif; ?>

        <?php if ($canManage): ?>
        <form method="post" action="/complaints/<?= (int) $c['id'] ?>/status" class="inline-row-form">
          <?= Csrf::field() ?>
            <label style="margin:0;">Status
              <select name="status">
                <option value="open" <?= $c['status'] === 'open' ? 'selected' : '' ?>>Open</option>
                <option value="acknowledged" <?= $c['status'] === 'acknowledged' ? 'selected' : '' ?>>Acknowledged</option>
                <option value="resolved" <?= $c['status'] === 'resolved' ? 'selected' : '' ?>>Resolved</option>
              </select>
            </label>
          <button type="submit" class="btn-sm">Update</button>
        </form>
        <?php endif; ?>

        <div class="section-nested" style="margin-top:0.75rem">
          <h3>Conversation</h3>
          <?php foreach (($replies[(int) $c['id']] ?? []) as $r): ?>
            <div class="reply-item" style="border-top:1px solid var(--line, #EFE6D2);padding:0.5rem 0">
              <p class="muted small"><?= $r['author_type'] === 'staff' ? htmlspecialchars($r['staff_author_name'] ?? 'Staff') : 'Client' ?> — <?= htmlspecialchars(AuditWords::when((string) $r['created_at'])) ?></p>
              <p><?= nl2br(htmlspecialchars($r['body'])) ?></p>
            </div>
          <?php endforeach; ?>
          <?php if (empty($replies[(int) $c['id']] ?? [])): ?>
            <p class="muted small">No replies yet.</p>
          <?php endif; ?>

          <?php if ($canRespond): ?>
          <form method="post" action="/complaints/<?= (int) $c['id'] ?>/replies">
            <?= Csrf::field() ?>
            <label>Reply<textarea name="body" required rows="2" placeholder="Type your reply…" style="width:100%"></textarea></label>
            <button type="submit" class="btn-sm">Post reply</button>
          </form>
          <?php endif; ?>
        </div>
      </div>
    <?php endforeach; ?>
    <?php if (empty($complaints)): ?>
      <p class="muted empty-line">No complaints on this order. A complaint the client raises in the portal, or one you log above, appears here.</p>
    <?php endif; ?>
  </div>
</div>
