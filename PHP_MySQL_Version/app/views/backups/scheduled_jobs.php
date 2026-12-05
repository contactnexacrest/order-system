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
  <p class="muted">The jobs the server runs by itself (cPanel › Cron Jobs, or the Node app's own scheduler). Each job records every run here. Backups have their own page: <a href="/admin/backups">Backups</a>. The same list as a read-only SQL check: <code class="muted small">docs/checks/check_cron_jobs.sql</code>.</p>

  <?php if ($problems !== []): ?>
    <div class="alert alert-danger" role="alert"><strong>Needs attention</strong>
      <ul><?php foreach ($problems as $p): ?><li><?= $h($p) ?></li><?php endforeach; ?></ul>
    </div>
  <?php else: ?>
    <div class="alert alert-success" role="status">No job is late or failed.</div>
  <?php endif; ?>

  <?php if (in_array('never', array_column($jobs, 'state'), true)): ?>
    <p class="muted list-note" data-never-run-note>"Never run" means the job's cron line has not been added yet — add it in cPanel › Cron Jobs. The deployment guide, section 10, gives the line; the row number is under each job's script.</p>
  <?php endif; ?>
  <table class="list" id="scheduled-jobs">
    <thead><tr><th>Job</th><th>Runs (India time)</th><th>Status</th><th>Last good run</th><th>Details</th></tr></thead>
    <tbody>
    <?php foreach ($jobs as $j): [$cls, $txt] = $badge[$j['state']]; ?>
      <tr data-job="<?= $h($j['key']) ?>">
        <td><?= $h($j['label']) ?><span class="cell-sub">app/cron/<?= $h($j['php']) ?> · guide row <?= (int) $j['guide_row'] ?></span></td>
        <td><?= $h($j['when']) ?></td>
        <td><span class="badge <?= $cls ?>"><?= $txt ?></span></td>
        <td class="nowrap"><?= $j['last_ok_at'] !== null ? $h(date('j M Y, H:i', strtotime((string) $j['last_ok_at']) ?: 0)) : '—' ?></td>
        <td><?= $j['state'] === 'never' ? '—' : $h($j['message']) ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</div>
