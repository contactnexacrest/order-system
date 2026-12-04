<?php use App\Helpers\Dates; use App\Services\ClientPortalView; ?>
<?php
// D-471 (owner 4 Dec 2026, mockup buyer-1 approved): one "Waiting for you" list across all orders,
// "Latest from us", and the orders as tabs (Active / Shipped / … / All) with product, what waits and the progress track.
$__groupDescriptions = [
    'Active'    => 'We are working on these orders now.',
    'Shipped'   => 'Shipped and finished.',
    'Disputed'  => 'Being reviewed by our team.',
    'Did not go ahead' => 'These orders did not go ahead.',
    'Cancelled' => 'Called off.',
];
$__slug = static fn (string $l): string => 'orders-' . strtolower((string) preg_replace('/[^a-z]+/i', '-', $l));
?>
<div class="page-wide">
  <div class="portal-hello">
    <div><h1>Welcome, <?= htmlspecialchars((string) $client['company_legal_name']) ?></h1>
      <div class="portal-help"><?= $historyHidden ? 'Here are your current orders with NexaCrest.' : 'Here are all your orders with NexaCrest.' ?><?php if (!empty($company['email'])): ?> Questions? Write to <a href="mailto:<?= htmlspecialchars((string) $company['email']) ?>"><?= htmlspecialchars((string) $company['email']) ?></a><?= !empty($company['phone']) ? ' · ' . htmlspecialchars((string) $company['phone']) : '' ?>, or send a message on the order.<?php endif; ?></div></div>
  </div>

  <?php if ($orderCount > 0): ?>
  <div class="portal-grid2">
    <div class="portal-box" data-buyer-todo>
      <h2>Waiting for you<?= $todo !== [] ? ' <span class="portal-count">' . count($todo) . '</span>' : '' ?></h2>
      <ul class="todo-list">
        <?php foreach ($todo as $__n => $__t): ?>
          <li><span class="n"><?= $__n + 1 ?></span><span class="t"><b><?= htmlspecialchars($__t['title']) ?> — <?= htmlspecialchars($__t['order_reference']) ?></b><span><?= htmlspecialchars($__t['detail']) ?></span></span><a class="btn btn-sm" href="/client/orders/<?= (int) $__t['order_id'] ?>#<?= htmlspecialchars($__t['tab']) ?>"><?= htmlspecialchars($__t['button']) ?></a></li>
        <?php endforeach; ?>
        <?php if ($todo === []): ?><li><span class="t"><span>Nothing to do right now.</span></span></li><?php endif; ?>
      </ul>
      <p class="portal-help">Only things you need to do. When you have done them, they move off this list.</p>
    </div>
    <div class="portal-box" data-buyer-latest>
      <h2>Latest from us</h2>
      <table class="list portal-stack">
        <?php foreach ($latest as $__l): ?><tr><td class="nowrap portal-help"><?= htmlspecialchars(Dates::short(substr($__l['when'], 0, 10))) ?></td><td><?= htmlspecialchars($__l['text']) ?> <a href="<?= htmlspecialchars($__l['url']) ?>"><?= htmlspecialchars($__l['link']) ?></a></td></tr><?php endforeach; ?>
        <?php if ($latest === []): ?><tr><td class="muted">Nothing yet. New documents and our messages appear here.</td></tr><?php endif; ?>
      </table>
    </div>
  </div>
  <?php endif; ?>

  <?php if (empty($orderGroups)): ?>
    <div class="portal-box"><p class="muted">No orders yet.</p></div>
  <?php else: ?>
  <div class="portal-tabs" data-page-tabs>
    <div class="tabs-nav" role="tablist">
      <?php foreach ($orderGroups as $__i => $group): ?>
        <button type="button" class="tab-btn" data-tab-target="<?= $__slug($group['label']) ?>" aria-selected="<?= $__i === 0 ? 'true' : 'false' ?>"><?= htmlspecialchars($group['label']) ?> (<?= count($group['orders']) ?>)</button>
      <?php endforeach; ?>
      <?php if (count($orderGroups) > 1): ?><button type="button" class="tab-btn" data-tab-target="orders-all" aria-selected="false">All (<?= (int) $orderCount ?>)</button><?php endif; ?>
    </div>
    <div class="portal-tabs-body">
    <?php $__all = []; foreach ($orderGroups as $group) { foreach ($group['orders'] as $o) { $__all[] = $o; } } ?>
    <?php foreach (array_merge($orderGroups, count($orderGroups) > 1 ? [['label' => 'All', 'orders' => $__all]] : []) as $group): ?>
    <div class="tab-panel" id="<?= $__slug($group['label']) ?>" data-page-tab-panel>
      <?php if (isset($__groupDescriptions[$group['label']])): ?><p class="portal-help"><?= htmlspecialchars($__groupDescriptions[$group['label']]) ?></p><?php endif; ?>
      <?php foreach ($group['orders'] as $o): $__track = ClientPortalView::track($o); $__chip = ClientPortalView::waitingChip($o['waiting'] ?? []); ?>
      <div class="buyer-order">
        <div><b><a href="/client/orders/<?= (int) $o['id'] ?>"><?= htmlspecialchars($o['order_reference'] ?? ('#' . $o['id'])) ?></a></b>
          <div class="portal-help" style="margin:0">Ordered <?= htmlspecialchars(Dates::short(substr((string) $o['created_at'], 0, 10))) ?><?= ($o['product_line'] ?? '') !== '' ? ' · ' . htmlspecialchars($o['product_line']) : '' ?></div></div>
        <div><?php if ($__chip !== ''): ?><span class="chip chip-wait"><?= htmlspecialchars($__chip) ?></span><?php elseif ($__track === []): ?><span class="chip chip-grey"><?= htmlspecialchars($o['buyer_stage'] ?? '') ?></span><?php endif; ?></div>
        <div><?php if ($__track !== []): ?><div class="buyer-track" aria-label="Where it is now: <?= htmlspecialchars($o['buyer_stage'] ?? '') ?>"><?php foreach (ClientPortalView::STEPS as $__k => $__s): ?><div class="<?= $__track[$__k] ?>"><?= htmlspecialchars($__s) ?></div><?php endforeach; ?></div><?php endif; ?></div>
        <a class="btn btn-sm" href="/client/orders/<?= (int) $o['id'] ?>">Open</a>
      </div>
      <?php endforeach; ?>
    </div>
    <?php endforeach; ?>
    <p class="portal-help">The bar shows where each order is: Quotation → Order confirmed → In production → Shipping → Shipped.</p>
    </div>
  </div>
  <?php endif; ?>
</div>
