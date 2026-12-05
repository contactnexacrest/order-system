<?php
use App\Helpers\AuditWords;
/** App audit 5 Dec 2026: the resolved quotation requests (Resolved tab / board columns' twin) — plain status words, dates "04 Dec 2026, 22:12". Expects $resolved, $resolvedAll. */
?>
    <?php if (empty($resolved)): ?>
      <p class="muted empty-line">No resolved requests yet. A request you accept or reject moves here.</p>
    <?php else: ?>
    <div class="table-scroll">
    <table class="list">
      <tr><th>Company</th><th>Status</th><th>Resolved by</th><th>When</th><th>Result</th></tr>
      <?php foreach ($resolved as $s): ?>
      <tr>
        <td><?= htmlspecialchars($s['company_legal_name']) ?></td>
        <td><?php if ($s['status'] === 'converted'): ?><span class="badge badge-success">Accepted</span><?php elseif ($s['status'] === 'rejected'): ?><span class="badge badge-danger">Rejected</span><?php else: ?><span class="badge badge-muted"><?= htmlspecialchars(ucfirst(str_replace('_', ' ', (string) $s['status']))) ?></span><?php endif; ?></td>
        <td><?= htmlspecialchars($s['reviewed_by_name'] ?? '—') ?></td>
        <td class="nowrap"><?= htmlspecialchars(AuditWords::when((string) $s['reviewed_at'])) ?></td>
        <td>
          <?php if ($s['status'] === 'converted' && $s['client_unique_number']): ?>
            <a href="/clients/<?= (int) $s['converted_client_id'] ?>"><?= htmlspecialchars($s['client_unique_number']) ?></a>
          <?php elseif ($s['status'] === 'rejected'): ?>
            <?= htmlspecialchars($s['rejection_reason'] ?? '') ?>
          <?php endif; ?>
        </td>
      </tr>
      <?php endforeach; ?>
    </table>
    </div>
    <?php endif; ?>
    <?php if (empty($resolvedAll)): ?><p class="small"><a href="/client-intake?resolved=all<?= !empty($listView) ? '&amp;view=list' : '' ?>#resolved">Show all resolved requests &rsaquo;</a></p><?php endif; ?>
