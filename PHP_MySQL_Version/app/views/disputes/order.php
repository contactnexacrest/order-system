<?php
use App\Helpers\Csrf;
use App\Helpers\Dates;
use App\Helpers\AuditWords;
// App audit 5 Dec 2026: each dispute is a card (not a navy pill summary); dates "04 Dec 2026"; sentence case;
// the update / attach forms open from a button inside the card.
$__disputeBadge = static fn (string $st): string => match ($st) { 'Resolved' => 'badge-success', 'Escalated' => 'badge-danger', default => 'badge-warning' };
?>
<div class="card page-wide">
  <p class="muted small"><a href="/orders/<?= (int) $order['id'] ?>">&larr; Back to order <?= htmlspecialchars($order['order_reference']) ?></a></p>
  <h1>Disputes — <?= htmlspecialchars($order['order_reference']) ?></h1>
  <p class="muted"><?= htmlspecialchars($order['company_legal_name']) ?></p>

  <?php if ($canManage): ?>
  <div class="section">
    <h2>Raise a dispute</h2>
    <form method="post" action="/orders/<?= (int) $order['id'] ?>/disputes">
      <?= Csrf::field() ?>
      <div class="field-grid">
        <label>Notice date *
          <input type="date" name="notice_date" value="<?= date('Y-m-d') ?>" max="<?= date('Y-m-d') ?>" required>
        </label>
        <label>From
          <input type="text" name="from_party" placeholder="e.g. Buyer, via email" maxlength="150">
        </label>
        <label class="full">Description *
          <textarea name="description" required rows="3" placeholder="Describe the dispute, including any correspondence reference" style="width:100%"></textarea>
        </label>
        <label>Assign to
          <select name="assigned_to">
            <option value="">Unassigned</option>
            <?php foreach ($users as $u): ?>
              <option value="<?= (int) $u['id'] ?>"><?= htmlspecialchars($u['name']) ?></option>
            <?php endforeach; ?>
          </select>
        </label>
      </div>
      <button type="submit" class="btn-sm">Log dispute</button>
    </form>
  </div>
  <?php endif; ?>

  <div class="section">
    <h2>Dispute log</h2>
    <?php foreach ($disputes as $d): ?>
      <div class="card-nested dispute-entry" data-dispute-entry id="dispute-<?= (int) $d['id'] ?>">
        <div class="entity-card-header">
          <strong>Notice <?= htmlspecialchars(Dates::short((string) $d['notice_date'])) ?></strong>
          <span class="badge <?= $__disputeBadge((string) $d['status']) ?>" data-dispute-status><?= htmlspecialchars($d['status']) ?></span>
        </div>
        <p><?= nl2br(htmlspecialchars($d['description'])) ?></p>
        <div class="kv-grid">
          <div><span class="k">From</span><span class="v"><?= htmlspecialchars($d['from_party'] ?? '—') ?></span></div>
          <div><span class="k">Response due</span><span class="v"><?= !empty($d['response_due_date']) ? htmlspecialchars(Dates::short((string) $d['response_due_date'])) : '—' ?></span></div>
          <div><span class="k">Resolved</span><span class="v"><?= !empty($d['resolved_at']) ? htmlspecialchars(AuditWords::when((string) $d['resolved_at'])) : '—' ?></span></div>
        </div>
        <?php if ($d['resolution_notes']): ?><p><strong>Resolution:</strong> <?= nl2br(htmlspecialchars($d['resolution_notes'])) ?></p><?php endif; ?>

        <?php if ($canManage): ?>
        <details class="open-form" data-dispute-manage>
          <summary>Update status or attach a document</summary>
        <form method="post" action="/disputes/<?= (int) $d['id'] ?>/status" style="margin-top:.6rem;">
          <?= Csrf::field() ?>
          <div class="field-grid">
            <label>Status
              <select name="status">
                <?php foreach ($statusOptions as $opt): ?>
                  <option value="<?= htmlspecialchars($opt['option_value']) ?>" <?= $opt['option_value'] === $d['status'] ? 'selected' : '' ?>><?= htmlspecialchars($opt['option_value']) ?></option>
                <?php endforeach; ?>
              </select>
            </label>
            <label class="full">Resolution notes
              <input type="text" name="resolution_notes" placeholder="e.g., Resolved after reissuing corrected invoice" style="width:100%">
            </label>
          </div>
          <button type="submit" class="btn-sm">Update</button>
        </form>

        <form method="post" action="/disputes/<?= (int) $d['id'] ?>/documents" enctype="multipart/form-data" style="margin-top:.6rem;">
          <?= Csrf::field() ?>
          <div class="field-grid">
            <label>Document
              <input type="file" name="document" required>
            </label>
            <label>Received from
              <input type="text" name="received_from" placeholder="Received from (optional)">
            </label>
          </div>
          <button type="submit" class="btn-sm btn-secondary">Attach document</button>
        </form>
        </details>
        <?php endif; ?>

        <div class="section-nested" style="margin-top:0.75rem">
          <h3>Replies</h3>
          <?php foreach (($replies[(int) $d['id']] ?? []) as $r): ?>
            <div class="reply-item" style="border-top:1px solid var(--line, #EFE6D2);padding:0.5rem 0">
              <p class="muted small"><?= htmlspecialchars($r['author_name']) ?> — <?= htmlspecialchars(AuditWords::when((string) $r['created_at'])) ?></p>
              <p><?= nl2br(htmlspecialchars($r['body'])) ?></p>
            </div>
          <?php endforeach; ?>
          <?php if (empty($replies[(int) $d['id']] ?? [])): ?>
            <p class="muted small">No replies yet.</p>
          <?php endif; ?>

          <?php if ($canRespond): ?>
          <form method="post" action="/disputes/<?= (int) $d['id'] ?>/replies">
            <?= Csrf::field() ?>
            <label>Reply<textarea name="body" required rows="2" placeholder="Type your reply…" style="width:100%"></textarea></label>
            <button type="submit" class="btn-sm">Post reply</button>
          </form>
          <?php endif; ?>
        </div>
      </div>
    <?php endforeach; ?>
    <?php if (empty($disputes)): ?>
      <p class="muted empty-line">No disputes on this order. A dispute the client raises in the portal, or one you log above, appears here.</p>
    <?php endif; ?>
  </div>
</div>
