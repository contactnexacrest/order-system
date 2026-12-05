<?php
use App\Helpers\Csrf;
/**
 * App audit 5 Dec 2026 (mockup a03): the decision on one waiting quotation request — shared by the list
 * (index.php) and the board (index_kanban.php), so both offer the same (owner hard rule 2026-11-01).
 * Accept (navy; secondary when the e-mail matches a prospect, D-394), Reject… (red outline, the reason on its own
 * full-width line), Resend link (secondary). Same POST routes and field names as before. Expects $s.
 */
?>
  <div class="intake-decision" data-intake-decision>
    <?php require __DIR__ . '/_prospect_match.php'; // D-394 ?>
    <form method="post" action="/client-intake/<?= (int) $s['id'] ?>/accept" class="reason-form">
      <?= Csrf::field() ?>
      <?php require __DIR__ . '/_staff_check.php'; // D-463 ?>
      <div class="btn-row" style="margin:0;">
        <button type="submit" class="btn-sm<?= !empty($s['prospect_match']) ? ' btn-secondary' : '' ?>"><?= !empty($s['prospect_match']) ? 'Accept as a new client' : 'Accept' ?></button>
      </div>
    </form>
    <form method="post" action="/client-intake/<?= (int) $s['id'] ?>/reject" class="reason-form" style="margin-top:.6rem;" onsubmit="return confirm('Reject this quotation request?');">
      <?= Csrf::field() ?>
      <input type="text" name="reason" class="reason-field" placeholder="Reason for rejecting — e.g. Duplicate of an earlier request" required aria-label="Reason for rejecting">
      <button type="submit" class="btn-sm btn-danger-outline">Reject&hellip;</button>
    </form>
    <form method="post" action="/client-intake/<?= (int) $s['id'] ?>/resend-link" style="margin-top:.6rem;">
      <?= Csrf::field() ?>
      <button type="submit" class="btn-sm btn-secondary" title="Re-send the self-correction link if the client never got it or it has expired">Resend link</button>
    </form>
  </div>
