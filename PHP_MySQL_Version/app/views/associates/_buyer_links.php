<?php
/**
 * D-483 (owner 4 Dec 2026, mockups docs/mockups/2026-12-04-d483-staff-buyer-links approved): every buyer registration
 * link this associate made — the status he sees, his question to NexaCrest, Copy link (the same link), Change expiry
 * (tomorrow to 90 days from today) and End this link now, each with a reason. Expects $buyerLinks, $id.
 * Node twin: views/associates/_buyer_links.njk.
 */
use App\Helpers\Csrf;

$__help = count(array_filter($buyerLinks, static fn (array $r): bool => $r['asked'] !== null));
$__max = date('Y-m-d', strtotime('+' . \App\Services\AssociateStaffLinks::MAX_DAYS . ' days'));
$__min = date('Y-m-d', strtotime('+1 day'));
?>
<div class="section" id="buyer-links" data-buyer-links>
  <h2>Buyer registration links <small class="muted">(<?= count($buyerLinks) ?><?= $__help > 0 ? ' — ' . $__help . ' need' . ($__help === 1 ? 's' : '') . ' help' : '' ?>)</small></h2>
  <p class="muted small">Every link this associate made, with the same status the associate sees. Copy a link to send it again (it is their link — the buyer becomes their client), change its expiry (up to <?= \App\Services\AssociateStaffLinks::MAX_DAYS ?> days from today) or end it now — each with a reason, in the Audit Log; the associate gets a portal notice.</p>
  <div class="table-scroll"><table class="list">
    <tr><th>Created</th><th>Company</th><th>Status</th><th>Expires</th><th>What you can do</th></tr>
    <?php foreach ($buyerLinks as $__r): ?>
    <tr data-buyer-link="<?= (int) $__r['id'] ?>"><td class="nowrap"><?= htmlspecialchars($__r['created']) ?></td>
      <td><b><?= htmlspecialchars($__r['company']) ?></b><?= $__r['country'] !== '' ? '<br><span class="muted small">' . htmlspecialchars($__r['country']) . '</span>' : '' ?><?= $__r['email'] !== '' ? '<br><span class="small" data-buyer-email>&#9993; <a href="mailto:' . htmlspecialchars($__r['email']) . '">' . htmlspecialchars($__r['email']) . '</a> <span class="muted">— given by the associate</span></span>' : '' ?>
        <?php if ($__r['asked'] !== null): ?><br><a class="ask-chip" href="#messages" data-link-asked>&#9888; The associate asked: <?= htmlspecialchars($__r['asked']) ?></a><?php endif; ?></td>
      <td><b><?= htmlspecialchars($__r['status']) ?></b><?= !empty($__r['detail']) ? '<br><small class="muted">' . htmlspecialchars((string) $__r['detail']) . '</small>' : '' ?></td>
      <td class="nowrap"><?= htmlspecialchars($__r['expires']) ?></td>
      <td class="copy-actions">
        <?php if ($__r['changeable']): ?>
          <button type="button" class="btn-sm btn-secondary" data-copy="<?= htmlspecialchars($__r['url']) ?>">Copy link</button>
          <details class="open-form"><summary>Change expiry&hellip;</summary>
            <form method="post" action="/associates/<?= $id ?>/invitations/<?= (int) $__r['id'] ?>/expiry">
              <?= Csrf::field() ?>
              <label>New expiry date *<input type="date" name="expires_on" required min="<?= $__min ?>" max="<?= $__max ?>" value="<?= htmlspecialchars($__r['expires_on'] > $__min && $__r['expires_on'] <= $__max ? $__r['expires_on'] : $__min) ?>"></label>
              <label>Why *<input type="text" name="reason" required minlength="10" maxlength="300" placeholder="e.g. the buyer is travelling until 10 Jan"></label>
              <button type="submit" class="btn-sm">Change expiry</button>
            </form>
          </details>
          <?php if ($__r['endable']): ?>
          <details class="open-form"><summary>End this link now&hellip;</summary>
            <form method="post" action="/associates/<?= $id ?>/invitations/<?= (int) $__r['id'] ?>/end" data-confirm="End this link now? It stops working at once; the associate is told.">
              <?= Csrf::field() ?>
              <label>Why *<input type="text" name="reason" required minlength="10" maxlength="300" placeholder="e.g. sent to the wrong company"></label>
              <button type="submit" class="btn-sm">End link</button>
            </form>
          </details>
          <?php endif; ?>
        <?php else: ?><span class="muted small">Used or ended — nothing to change</span><?php endif; ?>
      </td></tr>
    <?php endforeach; ?>
    <?php if ($buyerLinks === []): ?><tr><td colspan="5" class="muted">No links yet.</td></tr><?php endif; ?>
  </table></div>
</div>
