<?php $listOfBoard = !empty($kanbanUser); ?>
<div class="card page-wide">
  <div class="page-header-row">
    <div>
      <h1>Associates</h1>
      <p class="muted" style="margin:0">Outside people who introduce clients under a signed agreement. They follow their clients, orders and commission in their own portal.</p>
    </div>
    <div class="btn-row" style="margin-top:0">
      <?php if (!empty($kanbanUser)): ?><a class="btn-sm btn-secondary" href="/associates">Switch to board view</a><?php endif; ?>
      <?php if ($canManage): ?><a class="btn-sm" href="/associates/new">Add an associate</a> <a class="btn-sm btn-secondary" href="/associates/registrations">Registrations<?php $__pendingReg = \App\Repositories\AssociateRegistrationRepository::pendingCount(); if ($__pendingReg > 0): ?> (<?= $__pendingReg ?> waiting)<?php endif; ?></a> <a class="btn-sm btn-secondary" href="/associates/ladder">Commission settings</a> <a class="btn-sm btn-secondary" href="/associates/access-levels">Access levels</a><?php endif; ?><?php /* D-255 */ $__pu = \App\Services\AuthService::currentUser(); $__pr = $__pu !== null && $__pu['role_id'] !== null ? (int) $__pu['role_id'] : null; if ($__pu !== null && (\App\Services\PermissionService::can((int) $__pu['id'], $__pr, 'view_price_buildup') || \App\Services\PermissionService::can((int) $__pu['id'], $__pr, 'manage_pricing'))): ?> <a class="btn-sm btn-secondary" href="/associates/price-requests">Price requests<?php $__pendPr = \App\Services\PriceRequestService::pendingCount(); if ($__pendPr > 0): ?> (<?= $__pendPr ?> to price)<?php endif; ?></a><?php endif; ?><?php if ($canManage): ?> <a class="btn-sm btn-secondary" href="/reports/associates">Report</a><?php endif; ?>
    </div>
  </div>
  <?php require __DIR__ . '/_filters.php'; ?>
  <table class="list">
    <tr><th>Associate</th><?php if (!empty($brands)): // D-431 ?><th>Brand</th><?php endif; ?><th>Status</th><th>Based in</th><th>Personal code</th><th>Clients</th><?php if ($canRules): // D-292 ?><th>Commission rule</th><?php endif; ?><?php if ($canManage || $canBank): ?><th>Bank</th><?php endif; ?><th></th></tr>
    <?php foreach ($rows as $a): ?>
      <tr>
        <td><a href="/associates/<?= (int) $a['id'] ?>"><?= htmlspecialchars((string) $a['name']) ?></a><?php if (!empty($a['email'])): ?><br><small class="muted"><?= htmlspecialchars((string) $a['email']) ?></small><?php endif; ?></td>
        <?php if (!empty($brands)): ?><td data-brand-cell><?= htmlspecialchars(!empty($a['brand_id']) ? ($brandNames[(int) $a['brand_id']] ?? '—') : 'NexaCrest') ?></td><?php endif; ?>
        <td><?php $__st = (string) $a['status']; require __DIR__ . '/_status_badge.php'; ?></td>
        <td><?= $a['based_in'] === 'india' ? 'India' : htmlspecialchars('Abroad' . ($a['country'] ? ' — ' . $a['country'] : '')) ?></td>
        <td><?= htmlspecialchars((string) ($a['personal_code'] ?? '—')) ?></td>
        <td><?= count($a['clients']) ?><?php foreach (array_slice($a['clients'], 0, 3) as $c): ?><br><small><a href="/clients/<?= (int) $c['id'] ?>"><?= htmlspecialchars((string) $c['company_legal_name']) ?></a></small><?php endforeach; ?></td>
        <?php if ($canRules): ?><td><?= (int) $a['no_commission'] === 1 ? 'No commission' : (($a['commission_mode'] ?? 'ladder') === 'fixed' ? 'Fixed %: ' . htmlspecialchars((string) ($a['commission_level_name'] ?? '?')) : (($a['commission_mode'] ?? 'ladder') === 'own_ladder' ? 'Own ladder' : (($a['commission_mode'] ?? 'ladder') === 'rate_card' ? 'Option 2 — per-client rate card' : 'Standard ladder'))) ?></td><?php endif; ?>
        <?php if ($canManage || $canBank): ?><td><?= $a['pending_bank'] > 0 ? '<span class="badge badge-pending">Change to check</span>' : '' ?><?= $a['awaiting_bank'] > 0 ? ' <span class="badge badge-inactive">Waiting for the associate to confirm</span>' : '' ?></td><?php endif; ?>
        <td><a class="btn-sm" href="/associates/<?= (int) $a['id'] ?>">Open</a></td>
      </tr>
    <?php endforeach; ?>
    <?php if ($rows === []): ?><tr><td colspan="<?= !empty($brands) ? 9 : 8 ?>" class="muted">No associates match.</td></tr><?php endif; ?>
  </table>
</div>
