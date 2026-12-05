<?php
use App\Helpers\Csrf;

/**
 * E-mail approvals (Level 2). App audit 5 Dec 2026 (owner "approve all", mockup a02): two tabs — Waiting for you /
 * Approved, not sent yet; one card per e-mail (document + order, status badge, to / asked by / when); Approve and
 * Send now navy, Reject and Cancel send red outline; reason boxes full width (they were cut off at 160px).
 * Same POST routes and field names. Node twin: email/approvals.njk.
 */
$__waiting = array_values(array_filter($pending, static fn (array $r): bool => $r['status'] === 'pending_approval'));
$__approved = array_values(array_filter($pending, static fn (array $r): bool => $r['status'] === 'approved'));
$__when = static fn ($v): string => \App\Helpers\AuditWords::when((string) $v);
$__card = static function (array $row) use ($canDownload, $__when): string {
    $title = (string) (($row['document_type_name'] ?? '') !== '' ? $row['document_type_name'] : 'E-mail');
    if ((string) ($row['order_reference'] ?? '') !== '') {
        $title .= ' — ' . $row['order_reference'];
    }
    ob_start(); ?>
  <div class="section email-approval-card" style="border:1px solid var(--line);border-radius:12px;padding:12px 16px;margin-bottom:12px;background:#fff" id="email-<?= (int) $row['id'] ?>">
    <div class="email-card-head" style="display:flex;justify-content:space-between;align-items:flex-start;gap:8px;flex-wrap:wrap">
      <h2 style="margin:0"><?= htmlspecialchars($title) ?></h2>
      <?php if ($row['status'] === 'pending_approval'): ?><span class="badge badge-warning">Waiting for you</span><?php else: ?><span class="badge badge-success">Approved, not sent yet</span><?php endif; ?>
    </div>
    <p class="muted small email-card-meta">To <?= htmlspecialchars((string) $row['recipient_email']) ?> · asked by <?= htmlspecialchars((string) ($row['requested_by_name'] ?? '') !== '' ? (string) $row['requested_by_name'] : 'the system') ?> · <?= htmlspecialchars($__when($row['created_at'])) ?> · goes out <?= !empty($row['scheduled_at']) ? 'at ' . htmlspecialchars($__when($row['scheduled_at'])) : 'as soon as it is approved' ?></p>

    <details class="email-preview">
      <summary>Preview e-mail <span class="muted small">(exactly what will be sent)</span></summary>
      <p class="muted small" style="margin:0 0 4px"><strong>Subject:</strong> <?= htmlspecialchars((string) $row['subject']) ?></p>
      <pre class="email-preview-body" style="white-space:pre-wrap;border:1px solid var(--line);border-radius:8px;padding:8px;font-size:12px;background:#fff;"><?= htmlspecialchars((string) $row['body_snapshot']) ?></pre>
      <p class="muted small" style="margin-top:0.5rem">
        <strong>Attachment:</strong>
        <?php if ($row['document_id'] && $canDownload): ?>
          <?= htmlspecialchars($row['document_type_code'] ?? '') ?> <?= htmlspecialchars($row['document_reference'] ?? '') ?>.pdf
          &nbsp;·&nbsp; <a href="/documents/<?= (int) $row['document_id'] ?>/download" target="_blank" rel="noopener">View attachment (opens the exact PDF that will be sent)</a>
        <?php elseif ($row['document_id']): ?>
          <?= htmlspecialchars($row['document_type_code'] ?? '') ?> <?= htmlspecialchars($row['document_reference'] ?? '') ?>.pdf (you don't have permission to open it)
        <?php else: ?>
          none
        <?php endif; ?>
      </p>
    </details>

    <div class="email-actions" style="display:flex;flex-wrap:wrap;gap:8px;align-items:flex-start;margin-top:0.75rem">
      <?php if ($row['status'] === 'pending_approval'): ?>
      <form method="post" action="/email-log/<?= (int) $row['id'] ?>/approve" style="margin:0">
        <?= Csrf::field() ?>
        <button type="submit" class="btn-sm">Approve</button>
      </form>
      <form method="post" action="/email-log/<?= (int) $row['id'] ?>/reject" class="email-reason-form" style="display:flex;gap:8px;flex:1 1 240px;min-width:0;margin:0" onsubmit="return confirm('Reject this send?');">
        <?= Csrf::field() ?>
        <input type="text" name="reason" placeholder="Reason to reject, e.g. wrong attachment (at least 10 characters)" required minlength="10" data-reason-hint="on-error" style="flex:1;min-width:0;width:auto" aria-label="Reason to reject">
        <button type="submit" class="btn-sm btn-danger-outline">Reject</button>
      </form>
      <?php else: ?>
      <form method="post" action="/email-log/<?= (int) $row['id'] ?>/send-now" style="margin:0" onsubmit="return confirm('Send this now instead of waiting for its scheduled time?');">
        <?= Csrf::field() ?>
        <button type="submit" class="btn-sm">Send now</button>
      </form>
      <?php endif; ?>
    </div>
    <form method="post" action="/email-log/<?= (int) $row['id'] ?>/cancel" class="email-reason-form" style="display:flex;gap:8px;margin:8px 0 0" onsubmit="return confirm('Cancel this send? It will never go out.');">
      <?= Csrf::field() ?>
      <input type="text" name="reason" placeholder="Reason to cancel, e.g. buyer asked us to wait (at least 10 characters)" required minlength="10" data-reason-hint="on-error" style="flex:1;min-width:0;width:auto" aria-label="Reason to cancel">
      <button type="submit" class="btn-sm btn-danger-outline">Cancel send</button>
    </form>
  </div>
    <?php return (string) ob_get_clean();
};
?>
<div class="card page-wide">
  <h1>E-mail approvals</h1>
  <p class="muted">E-mails that need a second approval before they go out; each card shows exactly what will be sent.</p>
  <details class="how-it-works">
    <summary>How it works</summary>
    <p><b>Waiting for you:</b> approve the e-mail, or reject it with a reason (at least 10 characters). <b>Approved, not sent yet:</b> it goes out at its scheduled time, or at once with Send now.</p>
    <p>Cancel send stops an e-mail on either tab before it goes out; it will then never be sent. The subject, text and attachment shown are exactly what is sent — nothing is put together again at sending time.</p>
  </details>

  <div data-page-tabs>
    <div class="tabs-nav" role="tablist">
      <button type="button" class="tab-btn" data-tab-target="email-waiting" aria-selected="true">Waiting for you<?= $__waiting !== [] ? ' <span class="nav-badge">' . count($__waiting) . '</span>' : '' ?></button>
      <button type="button" class="tab-btn" data-tab-target="email-approved" aria-selected="false">Approved, not sent yet<?= $__approved !== [] ? ' <span class="nav-badge">' . count($__approved) . '</span>' : '' ?></button>
    </div>
    <div class="tab-panel" id="email-waiting" data-page-tab-panel>
      <?php if ($__waiting === []): ?><p class="muted empty-state">No e-mail is waiting for your approval. When someone sends a buyer e-mail that needs a second approval, it appears here.</p><?php endif; ?>
      <?php foreach ($__waiting as $row): ?><?= $__card($row) ?><?php endforeach; ?>
    </div>
    <div class="tab-panel" id="email-approved" data-page-tab-panel>
      <?php if ($__approved === []): ?><p class="muted empty-state">No approved e-mail is waiting to go out. An approved e-mail stays here until its scheduled time.</p><?php endif; ?>
      <?php foreach ($__approved as $row): ?><?= $__card($row) ?><?php endforeach; ?>
    </div>
  </div>
</div>
