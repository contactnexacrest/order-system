<?php
use App\Helpers\Csrf;
// App audit 5 Dec 2026 (mockup a04): the Deactivated tab of Clients (its own page, same tab bar — All · Clients ·
// Prospects · Deactivated, owner 5 Dec 2026 "approve 3" — and Find box);
// Reactivate a secondary button, not green.
$activeTab = 'inactive';
$__q = (string) ($search ?? '');
?>
<div class="card page-wide">
  <h1>Clients</h1>
  <p class="muted">Deactivating only hides a client from the Clients list — nothing is deleted and their orders are untouched. Reactivate any time to bring them back.</p>

  <?php require __DIR__ . '/_list_tabs.php'; ?>

  <?php if (empty($clients)): ?>
    <p class="muted empty-line"><?= $__q !== '' ? 'No deactivated client matches this search.' : 'No deactivated clients. A client deactivated from its page (or a quick-quote prospect that expired) appears here.' ?></p>
  <?php else: ?>
  <div class="table-scroll">
  <table class="list">
    <?php // Owner decision D-394 (mockup 8): an expired prospect shows its badge and why it was closed. ?>
    <tr><th>Client</th><th>Country</th><th>Why</th><th></th></tr>
    <?php foreach ($clients as $c): ?>
    <?php $__isProspect = (int) ($c['is_prospect'] ?? 0) === 1; ?>
    <tr>
      <td><a href="/clients/<?= (int) $c['id'] ?>"><strong><?= htmlspecialchars($c['company_legal_name']) ?></strong></a><?php if ($__isProspect): ?> <span class="tag tag-gold" data-testid="prospect-badge">Prospect</span><?php endif; ?>
        <span class="cell-sub"><?= htmlspecialchars($c['client_unique_number']) ?><?= trim((string) ($c['contact_person'] ?? '')) !== '' ? ' · ' . htmlspecialchars((string) $c['contact_person']) : '' ?></span></td>
      <td><?= htmlspecialchars($c['country_of_destination'] ?? '—') ?></td>
      <td><?= htmlspecialchars((string) ($c['prospect_expired_reason'] ?? '') !== '' ? (string) $c['prospect_expired_reason'] : '—') ?></td>
      <td class="row-actions nowrap">
        <a class="btn-sm btn-secondary" href="/clients/<?= (int) $c['id'] ?>">Open</a>
        <form method="post" action="/clients/<?= (int) $c['id'] ?>/toggle-active" style="display:inline" onsubmit="return confirm('Reactivate <?= htmlspecialchars(addslashes($c['company_legal_name'])) ?>?');">
          <?= Csrf::field() ?>
          <button type="submit" class="btn-sm btn-secondary"><?= $__isProspect ? 'Reactivate (fresh ' . \App\Services\ProspectService::expiryDays() . ' days)' : 'Reactivate' ?></button>
        </form>
      </td>
    </tr>
    <?php endforeach; ?>
  </table>
  </div>
  <?php endif; ?>
</div>
