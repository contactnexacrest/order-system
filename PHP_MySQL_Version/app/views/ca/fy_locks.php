<div class="card page-wide">
  <h1>Financial year lock</h1>
  <p class="muted">Lock a financial year once the CA has signed it off, so its numbers cannot be changed afterwards.</p>
  <details class="how-it-works">
    <summary>How it works</summary>
    <ul class="muted small">
      <li>Once a year is locked, nobody can change that year's accounting entries: recording or removing an INR actual, the assumed exchange rate, a FIRC / eBRC reference, an expense's TDS note, and matching or unmatching a bank statement line are all refused.</li>
      <li>Someone with the "Override a financial year lock" permission (or a Super Admin) can still make a single genuine correction; each one is listed under Recent overrides below and in the Audit Log.</li>
    </ul>
  </details>

  <div class="section">
    <h2>Financial years</h2>
    <?php if (empty($years)): ?>
      <p class="muted">No financial year has any CA activity yet.</p>
    <?php else: ?>
      <table class="list">
        <tr><th>Financial Year</th><th>Status</th><th>Close Readiness</th><th>Action</th></tr>
        <?php foreach ($years as $fy): ?>
          <?php $isLocked = in_array($fy, $lockedYears, true); ?>
          <tr>
            <td><?= htmlspecialchars($fy) ?></td>
            <td>
              <?php if ($isLocked): ?>
                <span style="color:var(--danger)">Locked</span>
              <?php else: ?>
                <span style="color:var(--success)">Open</span>
              <?php endif; ?>
            </td>
            <td>
              <?php if ($isLocked): ?>
                <span class="muted">&mdash;</span>
              <?php else: ?>
                <?php $r = $readinessByYear[$fy] ?? null; ?>
                <?php if ($r === null): ?>
                  <span class="muted">&mdash;</span>
                <?php elseif ($r['isReady']): ?>
                  <span style="color:var(--success)">&#10003; Ready to close</span>
                <?php else: ?>
                  <span style="color:var(--warning, #b8860b)" title="Not ready to close">
                    <?php
                      $issues = [];
                      if ($r['revenue']['legsMissingInr'] > 0) $issues[] = $r['revenue']['legsMissingInr'] . ' leg(s) missing INR actual';
                      if ($r['pendingZohoSyncCount'] > 0) $issues[] = $r['pendingZohoSyncCount'] . ' pending Zoho sync';
                      if ($r['unmatchedRevenueLegCount'] > 0) $issues[] = $r['unmatchedRevenueLegCount'] . ' unmatched revenue leg(s)';
                      if ($r['unmatchedExpenseCount'] > 0) $issues[] = $r['unmatchedExpenseCount'] . ' unmatched expense(s)';
                      if ($r['unmatchedBankLineCount'] > 0) $issues[] = $r['unmatchedBankLineCount'] . ' unmatched bank line(s)';
                      echo htmlspecialchars(implode(', ', $issues));
                    ?>
                  </span>
                <?php endif; ?>
              <?php endif; ?>
            </td>
            <td>
              <?php if ($isLocked): ?>
                <form method="post" action="/ca/fy-locks/unlock" style="display:flex; gap:6px; align-items:center; flex-wrap:wrap;">
                  <?= \App\Helpers\Csrf::field() ?>
                  <input type="hidden" name="financial_year" value="<?= htmlspecialchars($fy) ?>">
                  <input type="text" name="unlock_reason" placeholder="Reason for reopening *" required style="min-width:220px;" aria-label="Reason for reopening" maxlength="500">
                  <button type="submit" class="btn-sm btn-secondary" onclick="return confirm('Reopen FY <?= htmlspecialchars($fy) ?> for CA data entry?');">Unlock</button>
                </form>
              <?php else: ?>
                <form method="post" action="/ca/fy-locks/lock" onsubmit="return confirm('Lock FY <?= htmlspecialchars($fy) ?>? No CA data entry against that year will be accepted until it is reopened.');">
                  <?= \App\Helpers\Csrf::field() ?>
                  <input type="hidden" name="financial_year" value="<?= htmlspecialchars($fy) ?>">
                  <button type="submit" class="btn-sm">Lock</button>
                </form>
              <?php endif; ?>
            </td>
          </tr>
        <?php endforeach; ?>
      </table>
    <?php endif; ?>
  </div>

  <div class="section">
    <h2>Lock / unlock history</h2>
    <p class="muted small">Independent of the main system audit log — every lock and unlock, who did it and (for an unlock) why, stays on record even after a year is reopened and re-locked.</p>
    <?php if (empty($history)): ?>
      <p class="muted">No financial year has ever been locked.</p>
    <?php else: ?>
      <table class="list">
        <tr><th>Financial Year</th><th>Locked</th><th>Unlocked</th><th>Unlock Reason</th></tr>
        <?php foreach ($history as $row): ?>
          <?php
            $lockedByName = $row['locked_by'] !== null ? ($usersById[(int) $row['locked_by']] ?? ('User #' . $row['locked_by'])) : null;
            $unlockedByName = $row['unlocked_by'] !== null ? ($usersById[(int) $row['unlocked_by']] ?? ('User #' . $row['unlocked_by'])) : null;
          ?>
          <tr>
            <td><?= htmlspecialchars($row['financial_year']) ?></td>
            <td><?= htmlspecialchars(\App\Helpers\Dates::short((string) $row['locked_at']) . ', ' . substr((string) $row['locked_at'], 11, 5)) ?><?= $lockedByName ? ' by ' . htmlspecialchars($lockedByName) : '' ?></td>
            <td>
              <?php if ($row['unlocked_at'] !== null): ?>
                <?= htmlspecialchars(\App\Helpers\Dates::short((string) $row['unlocked_at']) . ', ' . substr((string) $row['unlocked_at'], 11, 5)) ?><?= $unlockedByName ? ' by ' . htmlspecialchars($unlockedByName) : '' ?>
              <?php else: ?>
                <span class="muted">Still locked</span>
              <?php endif; ?>
            </td>
            <td class="muted small"><?= htmlspecialchars((string) ($row['unlock_reason'] ?? '')) ?></td>
          </tr>
        <?php endforeach; ?>
      </table>
    <?php endif; ?>
  </div>

  <div class="section">
    <h2>Recent overrides</h2>
    <p class="muted small">Every correction made with the override permission to a locked financial year. Each is also in the Audit Log.</p>
    <?php if (empty($recentOverrides)): ?>
      <p class="muted">No financial year lock has ever been overridden.</p>
    <?php else: ?>
      <table class="list">
        <tr><th>When</th><th>By</th><th>Field</th><th>Detail</th></tr>
        <?php foreach ($recentOverrides as $row): ?>
          <?php $byName = $row['user_id'] !== null ? ($usersById[(int) $row['user_id']] ?? ('User #' . $row['user_id'])) : null; ?>
          <tr>
            <td><?= htmlspecialchars(\App\Helpers\Dates::short((string) $row['created_at']) . ', ' . substr((string) $row['created_at'], 11, 5)) ?></td>
            <td><?= htmlspecialchars($byName ?? '—') ?></td>
            <td><?= htmlspecialchars((string) ($row['entity_type'] ?? '')) ?><?= $row['entity_id'] !== null ? ' #' . (int) $row['entity_id'] : '' ?> — <?= htmlspecialchars((string) ($row['field_name'] ?? '')) ?></td>
            <td class="muted small"><?= htmlspecialchars((string) ($row['new_value'] ?? '')) ?></td>
          </tr>
        <?php endforeach; ?>
      </table>
    <?php endif; ?>
  </div>
</div>
