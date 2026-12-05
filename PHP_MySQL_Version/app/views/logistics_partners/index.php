<?php use App\Helpers\Csrf; ?>
<?php /* App redesign (owner "approve all", 5 Dec 2026, mockup a07): one-line intro + How it works; All / Active /
         Inactive link tabs; one Find row; 6 columns (contacts and GSTIN as grey sub-lines in the name cell) so Status
         and Actions stay on screen at 1366 px. Node twin: index.njk. */
$__qs = static fn (string $v): string => '/logistics-partners' . (($__q = http_build_query(array_filter(['service_type' => $filterServiceType, 'show' => $v !== 'all' ? $v : ''], static fn ($x) => $x !== ''))) !== '' ? '?' . $__q : ''); ?>
<div class="card page-wide">
  <h1>Logistics partners — CHA &amp; transportation</h1>
  <p class="muted">The Customs House Agent and transport contacts staff use when placing or coordinating shipments.</p>
  <details class="how-it-works">
    <summary>How it works</summary>
    <ul class="muted small">
      <li>The same company sometimes provides both services — a partner is tagged CHA, Transportation, or both rather than entered twice.</li>
      <li>A deactivated partner stays on record but is no longer offered; delete removes it from the directory for good.</li>
    </ul>
  </details>

  <div class="section">
    <nav class="tabs-nav" aria-label="Show partners">
      <?php foreach (['all' => 'All', 'active' => 'Active', 'inactive' => 'Inactive'] as $__k => $__l): ?>
        <a href="<?= htmlspecialchars($__qs($__k)) ?>" class="tab-btn" aria-selected="<?= $show === $__k ? 'true' : 'false' ?>"<?= $show === $__k ? ' aria-current="page"' : '' ?>><?= $__l ?> <span class="nav-badge"><?= (int) ($tabCounts[$__k] ?? 0) ?></span></a>
      <?php endforeach; ?>
    </nav>
    <form method="get" action="/logistics-partners" class="list-filters" style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;margin-bottom:8px;">
      <input type="search" data-table-filter="#logistics-partners-table" placeholder="Find a partner — e.g. Mumbai" aria-label="Find a partner" style="width:auto;min-width:220px;">
      <select name="service_type" onchange="this.form.submit()" aria-label="Service" style="width:auto;">
        <option value="">All services</option>
        <?php foreach ($serviceTypes as $key => $label): ?>
          <option value="<?= htmlspecialchars($key) ?>" <?= $filterServiceType === $key ? 'selected' : '' ?>><?= htmlspecialchars($label) ?></option>
        <?php endforeach; ?>
      </select>
      <?php if ($show !== 'all'): ?><input type="hidden" name="show" value="<?= htmlspecialchars($show) ?>"><?php endif; ?>
      <?php if ($filterServiceType !== '' || $show !== 'all'): ?><a href="/logistics-partners" class="btn-sm btn-secondary">Clear</a><?php endif; ?>
      <a href="/logistics-partners/create" class="btn-sm" style="margin-left:auto;">+ Add partner</a>
    </form>

    <div class="table-scroll">
    <table class="list" id="logistics-partners-table">
      <tr><th>Partner</th><th>Service</th><th>Location</th><th>Bank</th><th>Status</th><th>Actions</th></tr>
      <?php if (empty($partners)): ?>
      <tr><td colspan="6" class="muted"><?= ($filterServiceType !== '' || $show !== 'all') ? 'No logistics partners match this filter.' : 'No logistics partners yet — add the first one with "+ Add partner".' ?></td></tr>
      <?php endif; ?>
      <?php foreach ($partners as $p):
        $__contact = array_values(array_filter([(string) ($p['email'] ?? ''), (string) ($p['phone'] ?? ''), !empty($p['whatsapp_number']) ? 'WhatsApp ' . $p['whatsapp_number'] : ''], static fn ($x) => $x !== ''));
        $__person = array_values(array_filter([(string) ($p['contact_person_name'] ?? ''), (string) ($p['contact_person_phone'] ?? '')], static fn ($x) => $x !== '')); ?>
      <tr>
        <td><strong><?= htmlspecialchars($p['partner_name']) ?></strong>
          <?php if ($__contact !== []): ?><span class="cell-sub"><?= htmlspecialchars(implode(' · ', $__contact)) ?></span><?php endif; ?>
          <?php if ($__person !== []): ?><span class="cell-sub">Contact: <?= htmlspecialchars(implode(' · ', $__person)) ?></span><?php endif; ?>
          <?php if (!empty($p['gstin'])): ?><span class="cell-sub">GSTIN <?= htmlspecialchars($p['gstin']) ?></span><?php endif; ?></td>
        <td><?= htmlspecialchars($serviceTypes[$p['service_type']] ?? $p['service_type']) ?></td>
        <td><?= htmlspecialchars(trim(($p['city'] ?? '') . (!empty($p['city']) && !empty($p['state']) ? ', ' : '') . ($p['state'] ?? ''))) ?: '—' ?></td>
        <td><?php if (empty($p['bank_account_number'])): ?><span class="muted">—</span><?php elseif (!empty($p['bank_verified_at'])): ?><span class="badge good">&#10003; Verified</span><?php else: ?><span class="badge warn">&#9888; Not verified</span><?php endif; ?></td>
        <td><span class="badge <?= $p['is_active'] ? 'badge-active' : 'badge-inactive' ?>"><?= $p['is_active'] ? 'Active' : 'Inactive' ?></span></td>
        <td><div class="row-actions">
          <a href="/logistics-partners/<?= (int) $p['id'] ?>/edit" class="btn-sm btn-secondary">Edit</a>
          <form method="post" action="/logistics-partners/<?= (int) $p['id'] ?>/toggle" style="display:inline" onsubmit="return confirm('<?= $p['is_active'] ? 'Deactivate' : 'Reactivate' ?> <?= htmlspecialchars(addslashes($p['partner_name'])) ?>?');">
            <?= Csrf::field() ?>
            <button type="submit" class="btn-sm <?= $p['is_active'] ? 'btn-danger-outline' : 'btn-secondary' ?>"><?= $p['is_active'] ? 'Deactivate' : 'Reactivate' ?></button>
          </form>
          <form method="post" action="/logistics-partners/<?= (int) $p['id'] ?>/delete" style="display:inline" onsubmit="return confirm('Permanently delete <?= htmlspecialchars(addslashes($p['partner_name'])) ?> from the directory? This cannot be undone.');">
            <?= Csrf::field() ?>
            <button type="submit" class="btn-sm btn-danger-outline">Delete</button>
          </form>
        </div></td>
      </tr>
      <?php endforeach; ?>
    </table>
    </div>
  </div>
</div>
