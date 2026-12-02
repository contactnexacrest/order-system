<?php
/**
 * Owner request 2 Dec 2026: Settings › Scheduled jobs — every job the server must run, its last run and its state.
 * In: $jobs (ScheduledJobs::status()), $problems. Node twin: views/backups/scheduled_jobs.njk.
 */
$h = static fn ($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
$badge = ['ok' => ['badge-success', 'OK'], 'late' => ['badge-danger', 'Late'], 'failed' => ['badge-danger', 'Failed'], 'never' => ['badge-warning', 'Never run'], 'running' => ['badge-info', 'Running']];
?>
<div class="card page-wide" data-scheduled-jobs>
  <h1>Scheduled jobs</h1>
  <p class="muted">The jobs the server runs by itself (cPanel › Cron Jobs, or the Node app's own scheduler). Each job records every run here. "Never run" right after an update means its cron line still has to be added — the deployment guide, section 10, gives the line. The same list as a read-only SQL check: <code>docs/checks/check_cron_jobs.sql</code>. Backups have their own page: <a href="/admin/backups">Backups</a>.</p>

  <?php if ($problems !== []): ?>
    <div class="alert alert-danger" role="alert"><strong>Needs attention</strong>
      <ul><?php foreach ($problems as $p): ?><li><?= $h($p) ?></li><?php endforeach; ?></ul>
    </div>
  <?php else: ?>
    <div class="alert alert-success" role="status">Every scheduled job ran on time.</div>
  <?php endif; ?>

  <div class="table-wrap"><table class="table" id="scheduled-jobs">
    <thead><tr><th>Job</th><th>Runs (India time)</th><th>Status</th><th>Last good run</th><th>Details</th><th>Script</th></tr></thead>
    <tbody>
    <?php foreach ($jobs as $j): [$cls, $txt] = $badge[$j['state']]; ?>
      <tr data-job="<?= $h($j['key']) ?>">
        <td><?= $h($j['label']) ?></td>
        <td><?= $h($j['when']) ?></td>
        <td><span class="badge <?= $cls ?>"><?= $txt ?></span></td>
        <td><?= $j['last_ok_at'] !== null ? $h(date('j M Y, H:i', strtotime((string) $j['last_ok_at']) ?: 0)) : '—' ?></td>
        <td><?= $h($j['message']) ?></td>
        <td class="small"><code>app/cron/<?= $h($j['php']) ?></code><br><span class="muted">guide row <?= (int) $j['guide_row'] ?></span></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
</div>
