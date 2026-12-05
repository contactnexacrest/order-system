<?php
$listOfBoard = !empty($kanbanUser);
/* Whole-app redesign (owner "approve all", 5 Dec 2026, mockup a05): one navy "+ Add associate" (the other pages are in the
 * Associates menu bar), status link tabs, and fewer columns — brand, personal code, e-mail and the bank check fold into the
 * name cell — so nothing is cut at 1366px. Kanban twin: index_kanban.php (same fields). */
$__rule = static fn (array $a): string => (int) $a['no_commission'] === 1 ? 'No commission' : (($a['commission_mode'] ?? 'ladder') === 'fixed' ? 'Fixed %: ' . htmlspecialchars((string) ($a['commission_level_name'] ?? '?')) : (($a['commission_mode'] ?? 'ladder') === 'own_ladder' ? 'Own ladder' : (($a['commission_mode'] ?? 'ladder') === 'rate_card' ? 'Option 2 — per-client rate card' : 'Standard ladder')));
?>
<div class="card page-wide">
  <div class="page-header-row">
    <div>
      <h1>Associates</h1>
      <p class="muted" style="margin:0">Outside people who introduce clients under a signed agreement. They follow their clients, orders and commission in their own portal.</p>
    </div>
    <div class="btn-row" style="margin-top:0">
      <?php if (!empty($kanbanUser)): ?><a class="btn-sm btn-secondary" href="/associates">Switch to board view</a><?php endif; ?>
      <?php if ($canManage): ?><a class="btn-sm" href="/associates/new">+ Add associate</a><?php endif; ?>
    </div>
  </div>
  <?php require __DIR__ . '/_filters.php'; ?>
  <div class="table-scroll"><table class="list" data-associates-list>
    <tr><th>Associate</th><th>Status</th><th>Based in</th><th>Clients</th><?php if ($canRules): // D-292 ?><th>Commission rule</th><?php endif; ?><th></th></tr>
    <?php foreach ($rows as $a): ?>
      <tr>
        <td><a href="/associates/<?= (int) $a['id'] ?>"><?= htmlspecialchars((string) $a['name']) ?></a>
          <?php if (($canManage || $canBank) && $a['pending_bank'] > 0): ?> <span class="badge badge-pending">Bank change to check</span><?php endif; ?>
          <?php if (($canManage || $canBank) && $a['awaiting_bank'] > 0): ?> <span class="badge badge-inactive">Bank: waiting for the associate to confirm</span><?php endif; ?>
          <span class="cell-sub"><?= !empty($a['email']) ? htmlspecialchars((string) $a['email']) . ' · ' : '' ?>Code <?= htmlspecialchars((string) ($a['personal_code'] ?? '—')) ?></span>
          <?php if (!empty($brands)): // D-431 ?><span class="cell-sub" data-brand-cell>Brand: <?= htmlspecialchars(!empty($a['brand_id']) ? ($brandNames[(int) $a['brand_id']] ?? '—') : 'NexaCrest') ?></span><?php endif; ?></td>
        <td><?php $__st = (string) $a['status']; require __DIR__ . '/_status_badge.php'; ?></td>
        <td><?= $a['based_in'] === 'india' ? 'India' : htmlspecialchars('Abroad' . ($a['country'] ? ' — ' . $a['country'] : '')) ?></td>
        <td><?= count($a['clients']) ?><?php foreach (array_slice($a['clients'], 0, 3) as $c): ?><span class="cell-sub"><a href="/clients/<?= (int) $c['id'] ?>"><?= htmlspecialchars((string) $c['company_legal_name']) ?></a></span><?php endforeach; ?></td>
        <?php if ($canRules): ?><td><?= $__rule($a) ?></td><?php endif; ?>
        <td><a class="btn-sm btn-secondary" href="/associates/<?= (int) $a['id'] ?>">Open</a></td>
      </tr>
    <?php endforeach; ?>
    <?php if ($rows === []): ?><tr><td colspan="6" class="muted">No associates match. Clear the search or add one with "+ Add associate".</td></tr><?php endif; ?>
  </table></div>
</div>
