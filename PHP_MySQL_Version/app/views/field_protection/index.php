<?php use App\Helpers\Csrf;
/* App redesign (owner "approve all", 5 Dec 2026, mockup a11): a tab per area (D-472), plain field names with the technical
   name small and grey (bug fix: the raw key "legal_name" was shown as the name), a status badge per row and one
   "Protect…" / "Unprotect…" fold that holds the reason box. Same forms, routes and field names. */
$__tabId = static fn (string $t): string => 'fp-' . str_replace('_', '-', $t); ?>
<div class="card page-wide">
  <h1>Field protection</h1>
  <p class="muted">A protected field cannot be changed or emptied; protecting or unprotecting one needs a second person's approval.</p>
  <p class="muted small related-pages">Related pages: <a href="/settings">Company settings &rarr;</a> · <a href="/payment-presets">Payment presets &rarr;</a></p>
  <details class="small how-it-works" style="margin-bottom:10px">
    <summary>How it works</summary>
    <ul class="muted small">
      <li>Protection works the same way for company settings, T&amp;C clauses and payment presets. A <span class="badge badge-protected">Protected</span> field must be unlocked before anyone can edit it, and it can never be emptied or deleted.</li>
      <li>To change protection, click <strong>Protect…</strong> or <strong>Unprotect…</strong> on the field's row, write a reason and send the request.</li>
      <li>A <strong>different</strong> person who may manage field protection then approves or rejects it in <strong>Waiting for approval</strong>. Nothing changes until then. Every step is in the Audit Log.</li>
      <li>The small grey name under a company setting is its technical name: quote it when you ask for support.</li>
    </ul>
  </details>

  <div data-page-tabs id="fp-tabs">
  <div class="tabs-nav" role="tablist">
    <button type="button" class="tab-btn" data-tab-target="fp-pending" aria-selected="true">Waiting for approval<?= $pending !== [] ? ' <span class="portal-count">' . count($pending) . '</span>' : '' ?></button>
    <?php foreach ($protectable as $tableName => $rows): ?>
      <button type="button" class="tab-btn" data-tab-target="<?= $__tabId((string) $tableName) ?>" aria-selected="false"><?= htmlspecialchars($areas[$tableName] ?? (string) $tableName) ?></button>
    <?php endforeach; ?>
    <button type="button" class="tab-btn" data-tab-target="fp-history" aria-selected="false">Recent decisions</button>
  </div>

  <div class="tab-panel" id="fp-pending" data-page-tab-panel role="tabpanel">
    <div class="table-scroll">
    <table class="list">
      <tr><th>Field</th><th>Asked for</th><th>Reason</th><th>Asked by</th><th>Action</th></tr>
      <?php foreach ($pending as $r): ?>
      <tr>
        <td><?= htmlspecialchars((string) $r['plain']) ?><span class="cell-sub"><?= htmlspecialchars((string) $r['area']) ?> · request #<?= (int) $r['id'] ?></span></td>
        <td><?= $r['requested_action'] === 'lock' ? '<span class="badge badge-protected">Protect</span>' : '<span class="badge badge-warning">Unprotect</span>' ?></td>
        <td><?= htmlspecialchars($r['reason']) ?></td>
        <td><?= htmlspecialchars($r['requested_by_name']) ?><span class="cell-sub"><?= htmlspecialchars(\App\Helpers\AuditWords::when((string) $r['created_at'])) ?></span></td>
        <td>
          <?php if ((int) $r['requested_by'] === $currentUserId && !$isSuperAdmin): ?>
            <span class="muted small">Waiting for a different person to approve</span>
          <?php else: ?>
            <form method="post" action="/admin/field-protection/<?= (int) $r['id'] ?>/approve" style="display:flex;gap:6px;align-items:center;margin-bottom:6px">
              <?= Csrf::field() ?>
              <input type="text" name="resolved_reason" placeholder="Note (optional) — e.g. Checked with the MD" style="width:220px" aria-label="Note" maxlength="500">
              <button type="submit" class="btn-sm">Approve</button>
            </form>
            <form method="post" action="/admin/field-protection/<?= (int) $r['id'] ?>/reject" style="display:flex;gap:6px;align-items:center" onsubmit="return confirm('Reject this request? Nothing changes on the field.');">
              <?= Csrf::field() ?>
              <input type="text" name="resolved_reason" placeholder="Reason (mandatory) — e.g. Still needed for the next PI" required style="width:220px" aria-label="Reason" maxlength="500">
              <button type="submit" class="btn-sm btn-danger-outline">Reject</button>
            </form>
          <?php endif; ?>
        </td>
      </tr>
      <?php endforeach; ?>
      <?php if (empty($pending)): ?>
        <tr><td colspan="5" class="muted">Nothing is waiting. A request appears here when someone asks to protect or unprotect a field in one of the other tabs.</td></tr>
      <?php endif; ?>
    </table>
    </div>
  </div>

  <?php foreach ($protectable as $tableName => $rows): $__id = $__tabId((string) $tableName); ?>
  <div class="tab-panel" id="<?= $__id ?>" data-page-tab-panel role="tabpanel">
    <input type="search" data-table-filter="#<?= $__id ?>-table" placeholder="Find a field — e.g. bank" aria-label="Find a field" autocomplete="off" style="max-width:300px;margin-bottom:8px">
    <div class="table-scroll">
    <table class="list" id="<?= $__id ?>-table">
      <tr><th>Field</th><th>Status</th><th>Action</th></tr>
      <?php foreach ($rows as $row): $__p = (bool) $row['is_protected']; ?>
      <tr data-fp-row>
        <td><?= htmlspecialchars((string) $row['plain']) ?><?php if ((string) $row['plain'] !== (string) $row['label']): ?><span class="cell-sub"><?= htmlspecialchars((string) $row['label']) ?></span><?php endif; ?></td>
        <td><?= $__p ? '<span class="badge badge-protected" style="white-space:nowrap">&#128274; Protected</span>' : '<span class="badge badge-muted" style="white-space:nowrap">Not protected</span>' ?></td>
        <td>
          <details class="fp-request">
            <summary class="btn-sm btn-secondary"><?= $__p ? 'Unprotect…' : 'Protect…' ?></summary>
            <form method="post" action="/admin/field-protection/request" style="display:flex;gap:6px;align-items:center;flex-wrap:wrap;margin-top:6px">
              <?= Csrf::field() ?>
              <input type="hidden" name="table_name" value="<?= htmlspecialchars($tableName) ?>">
              <input type="hidden" name="record_id" value="<?= (int) $row['id'] ?>">
              <input type="hidden" name="record_label" value="<?= htmlspecialchars((string) $row['label']) ?>">
              <input type="hidden" name="action" value="<?= $__p ? 'unlock' : 'lock' ?>">
              <input type="text" name="reason" placeholder="Reason (mandatory) — e.g. Bank changed its account number" required minlength="<?= \App\Helpers\ReasonValidator::MIN_LENGTH ?>" style="width:300px" aria-label="Reason">
              <button type="submit" class="btn-sm"><?= $__p ? 'Ask to unprotect' : 'Ask to protect' ?></button>
            </form>
          </details>
        </td>
      </tr>
      <?php endforeach; ?>
      <?php if ($rows === []): ?><tr><td colspan="3" class="muted">Nothing in this area yet. Its fields appear here once they are added.</td></tr><?php endif; ?>
    </table>
    </div>
  </div>
  <?php endforeach; ?>

  <div class="tab-panel" id="fp-history" data-page-tab-panel role="tabpanel">
    <div class="table-scroll">
    <table class="list">
      <tr><th>Field</th><th>Asked for</th><th>Result</th><th>Asked by</th><th>Decided by</th></tr>
      <?php foreach ($resolved as $r): ?>
      <tr>
        <td><?= htmlspecialchars((string) $r['plain']) ?><span class="cell-sub"><?= htmlspecialchars((string) $r['area']) ?> · request #<?= (int) $r['id'] ?></span></td>
        <td><?= $r['requested_action'] === 'lock' ? 'Protect' : 'Unprotect' ?></td>
        <td><?= $r['status'] === 'approved' ? '<span class="badge badge-success">Approved</span>' : ($r['status'] === 'rejected' ? '<span class="badge badge-danger">Rejected</span>' : '<span class="badge badge-muted">' . htmlspecialchars(ucfirst((string) $r['status'])) . '</span>') ?></td>
        <td><?= htmlspecialchars($r['requested_by_name']) ?></td>
        <td><?= htmlspecialchars($r['resolved_by_name'] ?? '—') ?><span class="cell-sub"><?= htmlspecialchars(\App\Helpers\AuditWords::when((string) ($r['resolved_at'] ?? ''))) ?></span></td>
      </tr>
      <?php endforeach; ?>
      <?php if (empty($resolved)): ?>
        <tr><td colspan="5" class="muted">No decisions yet. Approved and rejected requests appear here.</td></tr>
      <?php endif; ?>
    </table>
    </div>
  </div>
  </div>
</div>
