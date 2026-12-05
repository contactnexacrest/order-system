<?php
use App\Helpers\AuditWords;

// D-466 (owner 4 Dec 2026): one search box, a person picker by name, 25 per page with "Page X of Y", entries in plain words.
$__q = static fn (array $extra): string => http_build_query(array_filter(array_merge($filters, $extra), static fn ($v): bool => $v !== null && $v !== ''));
$__more = ($filters['entity_type'] ?? null) !== null || ($filters['entity_id'] ?? null) !== null;
?>
<div class="card page-wide">
  <h1>Audit log</h1>
  <p class="muted">A permanent record of every action — nobody, not even Admin, can change or delete an entry.</p>

  <form method="get" action="/audit-log" data-audit-filters>
    <div class="filter-row" style="display:flex;flex-wrap:wrap;gap:.6rem;align-items:flex-end">
      <label style="flex:3 1 15rem">Search<input type="text" style="width:100%" name="q" value="<?= htmlspecialchars((string) ($filters['q'] ?? '')) ?>" maxlength="100" placeholder="e.g. a name, approved, order no."></label>
      <label style="flex:1 1 8rem">Person
        <select name="user_id" style="width:100%">
          <option value="">Everyone</option>
          <?php foreach ($people as $__p): ?>
            <option value="<?= (int) $__p['id'] ?>" <?= (int) ($filters['user_id'] ?? 0) === $__p['id'] ? 'selected' : '' ?>><?= htmlspecialchars($__p['name']) ?></option>
          <?php endforeach; ?>
        </select>
      </label>
      <label style="flex:1 1 8rem">Action
        <select name="action_type" style="width:100%">
          <option value="">All actions</option>
          <?php foreach ($actionTypes as $at): ?>
            <option value="<?= htmlspecialchars($at) ?>" <?= $filters['action_type'] === $at ? 'selected' : '' ?>><?= htmlspecialchars(AuditWords::action($at)) ?></option>
          <?php endforeach; ?>
        </select>
      </label>
      <label style="flex:1 1 8rem">From<input type="date" style="width:100%" name="date_from" value="<?= htmlspecialchars($filters['date_from'] ?? '') ?>"></label>
      <label style="flex:1 1 8rem">To<input type="date" style="width:100%" name="date_to" value="<?= htmlspecialchars($filters['date_to'] ?? '') ?>"></label>
    </div>
    <details<?= $__more ? ' open' : '' ?>><summary>More filters</summary>
      <div class="kv-grid">
        <label>Record type<input type="text" name="entity_type" value="<?= htmlspecialchars($filters['entity_type'] ?? '') ?>" placeholder="e.g. orders, documents, amendments"></label>
        <label>Record number<input type="number" min="1" step="1" name="entity_id" value="<?= htmlspecialchars((string) ($filters['entity_id'] ?? '')) ?>" placeholder="e.g. 1024"></label>
      </div>
    </details>
    <div class="btn-row"><button type="submit" class="btn-sm">Search</button> <a class="btn-sm btn-secondary" href="/audit-log">Clear</a></div>
  </form>

  <p class="muted small" data-audit-count><?= number_format($total) ?> <?= $total === 1 ? 'entry' : 'entries' ?><?= $total > 0 ? ' · page ' . (int) $page . ' of ' . (int) $pages : '' ?></p>
  <div class="table-scroll"><table class="list" data-audit-table>
    <tr><th>When</th><th>Who</th><th>What</th><th>On</th><th>Change</th><th>Reason</th><th>IP</th></tr>
    <?php foreach ($rows as $r): ?>
      <?php $__field = AuditWords::field($r['field_name'] ?? null, $permissionNames ?? []); ?>
      <?php $__old = mb_strimwidth((string) ($r['old_value'] ?? ''), 0, 40, '…'); $__new = mb_strimwidth((string) ($r['new_value'] ?? ''), 0, 40, '…'); ?>
      <tr>
        <td class="nowrap"><?= htmlspecialchars(AuditWords::when((string) $r['created_at'])) ?></td>
        <td><?= htmlspecialchars($r['user_name'] ?? 'System') ?></td>
        <td title="<?= htmlspecialchars((string) $r['action_type']) ?>"><?= htmlspecialchars(AuditWords::action((string) $r['action_type'])) ?><?php if ($__field !== ''): ?><span class="cell-sub" data-audit-field title="<?= htmlspecialchars((string) $r['field_name']) ?>"><?= htmlspecialchars($__field) ?></span><?php endif; ?></td>
        <td><?= htmlspecialchars(AuditWords::on($r['entity_type'] ?? null, $r['entity_id'] ?? null, $entityNames ?? [])) ?></td>
        <td><?php if ($__old !== '' || $__new !== ''): ?><?= $__old !== '' ? '<span class="muted">' . htmlspecialchars($__old) . '</span> &rarr; ' : '' ?><?= htmlspecialchars($__new) ?><?php endif; ?></td>
        <td><?= htmlspecialchars(mb_strimwidth((string) ($r['reason'] ?? ''), 0, 60, '…')) ?></td>
        <td class="small muted"><?= htmlspecialchars($r['ip_address'] ?? '') ?></td>
      </tr>
    <?php endforeach; ?>
    <?php if (empty($rows)): ?>
      <tr><td colspan="7" class="muted">No matching entries. Try fewer words, or clear the filters.</td></tr>
    <?php endif; ?>
  </table></div>

  <?php if ($pages > 1): ?>
  <p class="btn-row" data-audit-pages>
    <?php if ($page > 1): ?><a class="btn-sm btn-secondary" href="?<?= htmlspecialchars($__q(['page' => 1])) ?>">Newest</a> <a class="btn-sm btn-secondary" href="?<?= htmlspecialchars($__q(['page' => $page - 1])) ?>">&larr; Newer</a><?php endif; ?>
    <span>Page <?= (int) $page ?> of <?= (int) $pages ?></span>
    <?php if ($page < $pages): ?><a class="btn-sm btn-secondary" href="?<?= htmlspecialchars($__q(['page' => $page + 1])) ?>">Older &rarr;</a> <a class="btn-sm btn-secondary" href="?<?= htmlspecialchars($__q(['page' => $pages])) ?>">Oldest</a><?php endif; ?>
  </p>
  <?php endif; ?>
</div>
