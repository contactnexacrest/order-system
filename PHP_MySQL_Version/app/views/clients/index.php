<?php
use App\Config\Env;
use App\Helpers\Dates;
use App\Helpers\Mask;
use App\Services\AuthService;
use App\Services\PermissionService;
$__u = AuthService::currentUser();
$canViewFullEmail = $__u && PermissionService::can((int) $__u['id'], $__u['role_id'] !== null ? (int) $__u['role_id'] : null, 'view_client_email_full');
// docs/schema.sql Section AY — view_clients admits a read-only visitor to this list; only
// manage_orders may create a client or reach the per-client Edit link.
$canManageOrders = $__u && PermissionService::can((int) $__u['id'], $__u['role_id'] !== null ? (int) $__u['role_id'] : null, 'manage_orders');
$quotationFormLink = rtrim(Env::get('APP_URL', ''), '/') . '/quotation-details';
// App audit 5 Dec 2026 (mockup a04): Find, one table (30 per page), the public quotation form link in a closed fold;
// "+ Add client" is in the section menu bar (no second button here). Owner 5 Dec 2026 ("approve 3"): the tab bar
// All · Clients · Prospects · Deactivated (clients/_list_tabs.php).
$__show = $show ?? 'all';
$__q = (string) ($search ?? '');
$__pageUrl = static fn (int $p): string => '/clients?' . http_build_query(array_filter(['q' => $__q, 'show' => $__show !== 'all' ? $__show : '', 'page' => $p]));
$activeTab = $__show;
?>
<div class="card page-wide">
  <h1>Clients</h1>
  <p class="muted">Every buyer you work with. Each client keeps one Buyer Inquiry Ref for all its orders and documents.</p>

  <?php require __DIR__ . '/_list_tabs.php'; ?>

  <?php if (empty($clients)): ?>
    <p class="muted empty-line"><?= $__q !== '' ? 'No client matches this search — check the spelling or clear the search.' : ($__show === 'prospects' ? 'No prospects. A client added with "Quick quote" appears here until the buyer sends their details.' : ($__show === 'clients' ? 'No confirmed clients yet. A prospect moves here once the buyer has sent their details.' : 'No clients yet. Add one with "+ Add client" in the menu bar, or send a buyer the public quotation form below.')) ?></p>
  <?php else: ?>
  <div class="table-scroll">
  <table class="list" data-clients-table>
    <tr><th>Client</th><th>Country</th><th>Open orders</th><th>Last order</th><th></th></tr>
    <?php foreach ($clients as $c): ?>
    <?php $__isProspect = (int) ($c['is_prospect'] ?? 0) === 1; ?>
    <tr>
      <td>
        <a href="/clients/<?= (int) $c['id'] ?>"><strong><?= htmlspecialchars($c['company_legal_name']) ?></strong></a>
        <?php if ($__isProspect): ?><span class="tag tag-gold" data-testid="prospect-badge">Prospect</span><?php endif; ?>
        <span class="cell-sub"><?= htmlspecialchars($c['client_unique_number']) ?><?= trim((string) ($c['contact_person'] ?? '')) !== '' ? ' · ' . htmlspecialchars((string) $c['contact_person']) : '' ?></span>
        <?php if ($c['email']): ?><span class="cell-sub masked-value"><?= htmlspecialchars($canViewFullEmail ? (string) $c['email'] : Mask::email($c['email'])) ?></span><?php endif; ?>
        <?php if ($__isProspect && !empty($c['prospect_expires_on'])): ?>
          <div class="small prospect-expiry<?= \App\Services\ProspectService::isUrgent($c['prospect_expires_on']) ? ' prospect-expiry-urgent' : '' ?>"><?= htmlspecialchars(\App\Services\ProspectService::clientExpiryLine($c['prospect_expires_on'])) ?></div>
        <?php endif; ?>
      </td>
      <td><?= htmlspecialchars($c['country_of_destination'] ?? 'Not set') ?></td>
      <td><?= (int) ($c['open_order_count'] ?? 0) ?><span class="cell-sub"><?= (int) $c['order_count'] ?> order<?= (int) $c['order_count'] === 1 ? '' : 's' ?> in all</span></td>
      <td class="nowrap"><?= !empty($c['last_order_at']) ? htmlspecialchars(Dates::short((string) $c['last_order_at'])) : '—' ?></td>
      <td class="row-actions nowrap">
        <a class="btn-sm btn-secondary" href="/clients/<?= (int) $c['id'] ?>">Open</a>
        <?php if ($canManageOrders): ?>
          <?php // D-409: quick link to a new order for this client (same link as on the client page). ?>
          <a class="btn-sm btn-secondary" href="/orders/create?client_id=<?= (int) $c['id'] ?>" data-testid="client-card-new-order">+ New order</a>
          <a class="btn-sm btn-secondary" href="/clients/<?= (int) $c['id'] ?>/edit">Edit</a>
        <?php endif; ?>
      </td>
    </tr>
    <?php endforeach; ?>
  </table>
  </div>
  <?php if (($totalPages ?? 1) > 1): $__from = ($page - 1) * $perPage + 1; $__to = min($total, $page * $perPage); ?>
  <div class="btn-row list-pager" style="justify-content:center; margin-top:12px;">
    <?php if ($page > 1): ?><a class="btn-sm btn-secondary" href="<?= htmlspecialchars($__pageUrl($page - 1)) ?>">&lsaquo; Previous</a><?php endif; ?>
    <span class="muted small"><?= $__from ?>&ndash;<?= $__to ?> of <?= (int) $total ?></span>
    <?php if ($page < $totalPages): ?><a class="btn-sm btn-secondary" href="<?= htmlspecialchars($__pageUrl($page + 1)) ?>">Next &rsaquo;</a><?php endif; ?>
  </div>
  <?php endif; ?>
  <?php endif; ?>

  <details class="how-it-works" data-quotation-form-link>
    <summary>Public quotation form link</summary>
    <p class="small">Send this link to a new buyer so they can send their own details — the request lands in Quotation requests.</p>
    <div style="display:flex;gap:6px;align-items:center">
      <input type="text" readonly aria-label="Public quotation form link" value="<?= htmlspecialchars($quotationFormLink) ?>" onclick="this.select()" style="flex:1;font-family:monospace;font-size:12px">
      <button type="button" class="btn-sm" onclick="navigator.clipboard.writeText('<?= htmlspecialchars($quotationFormLink, ENT_QUOTES) ?>'); this.textContent='Copied!'; setTimeout(() => this.textContent='Copy link', 1500);">Copy link</button>
    </div>
  </details>
</div>
