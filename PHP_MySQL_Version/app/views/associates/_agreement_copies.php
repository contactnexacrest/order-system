<?php
/**
 * D-475 (owner 4 Dec 2026, mockup agreement-1 approved): the Agreement box on the staff associate page — the five-step
 * bar, "Waiting for you" when the associate has signed, and every copy in one list (generated, signed by the associate, signed by both) with
 * which one is ACTIVE and whether the associate can see it. The agreement wording does not change. Expects $a, $id, $documents.
 * Node twin: views/associates/_agreement_copies.njk.
 */
use App\Helpers\Csrf;

$__ac = \App\Services\AssociateAgreementCopies::forStaff($a, $documents);
// D-477 / D-517: after "Generate" (always downloads now), the new copy downloads by itself from this list (app.js, data-auto-download).
$__autoDl = isset($_SESSION['agreement_download'][(int) $a['id']]) ? '/associates/' . (int) $a['id'] . '/agreement-documents/' . (int) $_SESSION['agreement_download'][(int) $a['id']] . '/download' : null;
unset($_SESSION['agreement_download'][(int) $a['id']]);
?>
<div class="section" id="agreement-copies" data-agreement-copies>
  <h2>Agreement</h2>
  <div class="agreement-steps"><?php foreach ($__ac['steps'] as $__s): ?><div class="<?= $__s['state'] ?>"><b><?= htmlspecialchars($__s['label']) ?></b><?= htmlspecialchars($__s['detail']) ?></div><?php endforeach; ?></div>
  <?php if ($__ac['waiting']): ?>
  <div class="order-next" data-agreement-waiting>
    <span><b>Waiting for you:</b> the associate uploaded their signed agreement on <?= htmlspecialchars(\App\Helpers\Dates::short(substr((string) ($__ac['upload']['created_at'] ?? ''), 0, 10))) ?>. Check it, sign every page for NexaCrest (and seal it), then upload the copy signed by both. That makes the associate Active.</span>
    <span class="btn-row">
      <a class="btn btn-sm btn-secondary" href="/associates/<?= $id ?>/documents/<?= (int) $__ac['upload']['id'] ?>">Download the associate's signed copy</a>
      <a class="btn btn-sm btn-secondary" href="#documents">Send back to the associate…</a>
    </span>
    <p class="small" data-agreement-buttons-help style="flex-basis:100%;margin:.2rem 0"><b>Send back to the associate</b> — if their signed copy is wrong (a page not signed, date or place missing, unreadable): the associate signs it again. <b>Upload copy signed by both</b> — once it is right: the associate sees it straight away and becomes Active.</p>
    <form method="post" action="/associates/<?= $id ?>/agreement-signed-by-both" enctype="multipart/form-data" class="inline-form" data-agreement-final-form style="flex-basis:100%">
      <?= Csrf::field() ?>
      <label>Copy signed by both (PDF, photo or Word) *<input type="file" name="document" accept=".pdf,.jpg,.jpeg,.png,.doc,.docx" required></label>
      <button type="submit" class="btn-sm">Upload copy signed by both</button>
    </form>
  </div>
  <?php endif; ?>
  <?php if ($__ac['round']): ?><p class="small" data-agreement-round><b>A later agreement is being signed</b> (an Addendum or a renewal). The associate stays Active and keeps their current copy signed by both until both have signed the new one.</p><?php endif; ?>
  <?php if ($__ac['final'] !== null && \App\Controllers\AssociateAdminController::isMdOrEd()): // D-476 ?>
  <details class="open-form" data-agreement-replace><summary>Replace copy signed by both&hellip;</summary>
    <form method="post" action="/associates/<?= $id ?>/agreement-signed-by-both/replace" enctype="multipart/form-data" class="field-grid">
      <?= Csrf::field() ?>
      <label>New copy signed by both (PDF, photo or Word) *<input type="file" name="document" accept=".pdf,.jpg,.jpeg,.png,.doc,.docx" required></label>
      <label>Why it is replaced *<input type="text" name="reason" required minlength="10" maxlength="300" placeholder="e.g. the scan missed page 7"></label>
      <p class="muted small" style="grid-column:1/-1">MD / ED only. The old copy stays in the list as "Replaced", with your reason; the associate sees only the new one and is told.</p>
      <p><button type="submit" class="btn-sm">Replace copy</button></p>
    </form>
  </details>
  <?php endif; ?>
  <h3>All copies <small class="muted">(you see every copy; the associate sees only the one marked "yes")</small></h3>
  <table class="list portal-stack">
    <tr><th>Copy</th><th>No.</th><th>Added</th><th>By</th><th>Status</th><th>Associate sees</th><th></th></tr>
    <?php foreach ($__ac['rows'] as $__r): ?>
    <tr<?= $__r['active'] ? ' class="row-active"' : '' ?>><td><?= htmlspecialchars($__r['copy']) ?></td><td><?= htmlspecialchars($__r['number']) ?></td><td class="nowrap"><?= htmlspecialchars($__r['added']) ?></td><td><?= htmlspecialchars($__r['by']) ?></td>
      <td><?= $__r['active'] ? '<span class="active-tag">ACTIVE</span> ' : '' ?><?= htmlspecialchars($__r['status']) ?></td>
      <td class="<?= str_starts_with($__r['sees'], 'yes') ? '' : 'muted small' ?>"><?= htmlspecialchars($__r['sees']) ?></td>
      <td class="copy-actions"><?php if ($__r['download'] !== null): ?><a href="<?= htmlspecialchars($__r['download']) ?>"<?= $__r['download'] === $__autoDl ? ' data-auto-download' : '' ?>>Download</a><?php endif; ?>
        <?php if ($__r['make_available'] !== null): ?><form method="post" action="<?= htmlspecialchars($__r['make_available']) ?>" class="inline-form" style="display:inline" data-confirm="<?= $__ac['final'] !== null ? 'Start a later agreement with this copy? The associate stays Active and keeps their current copy until both have signed this one. The associate is told by e-mail and a portal notice.' : 'Show this copy to the associate to sign in the portal? The associate is told by e-mail and a portal notice.' ?>"><?= Csrf::field() ?><button type="submit" class="btn-sm">Make available to the associate</button></form><?php endif; ?></td></tr>
    <?php endforeach; ?>
    <?php if ($__ac['rows'] === []): ?><tr><td colspan="7" class="muted">No agreement yet — generate it below.</td></tr><?php endif; ?>
  </table>
  <?php if ($__ac['none_to_send']): ?><p class="review-banner" data-agreement-none-to-send><b>No copy to make available yet.</b> Generate it below — the copy is kept in this list and downloads straight away (the associate does not see it). Check it, then press "Make available to the associate" on it.<?= $__ac['not_kept'] ? ' A copy marked "Downloaded only (no copy kept)" was made before copies were kept and cannot be sent — generate it again.' : '' ?></p><?php endif; ?>
  <p class="muted small">Generate keeps the copy here and downloads it (the associate does not see it). Press "Make available to the associate" on the copy they should sign — only once their KYC is complete. For an Addendum or a renewal later, generate it and make it available the same way: the associate stays Active meanwhile. Nothing is ever deleted.</p>
</div>
