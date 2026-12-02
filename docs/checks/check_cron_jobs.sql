-- Read-only check of the scheduled (cron) jobs — the twin of check_all_migrations.sql (owner 2 Dec 2026).
-- Paste into phpMyAdmin › SQL › Go. It changes nothing. One row per job the server must run:
--   OK            — ran on time;
--   LATE          — no good run within its time (check the cron line and its log in <home>/logs/);
--   FAILED        — the last run reported an error (the message says what);
--   NEVER RUN     — the job is not in cPanel › Cron Jobs yet: add it (deployment guide, section 10, the row shown);
--   RUNNING       — running now.
-- The same list is in Settings › Scheduled jobs. A new job is added to this file, to ScheduledJobs::JOBS (both stacks)
-- and to the deployment guide's cron table in the same change. Backups: see Settings › Backups.
SELECT q.job, q.runs_at_ist, q.guide_row,
       CASE
         WHEN r.job IS NULL THEN 'NEVER RUN — add it in cPanel'
         WHEN r.last_result = 'running' AND r.last_started_at < NOW() - INTERVAL 2 HOUR THEN 'FAILED — started, never finished'
         WHEN r.last_result = 'running' THEN 'RUNNING'
         WHEN r.last_result = 'failed' THEN CONCAT('FAILED: ', COALESCE(r.last_message, ''))
         WHEN r.last_ok_at IS NULL OR r.last_ok_at < NOW() - INTERVAL q.late_hours HOUR THEN 'LATE — check the cron line'
         ELSE 'OK'
       END AS status,
       r.last_ok_at AS last_good_run, r.last_message
  FROM (
          SELECT 'dispatch_deferred_emails' AS job, 'every hour' AS runs_at_ist, 1 AS guide_row, 3 AS late_hours
    UNION ALL SELECT 'auto_confirm_oc_acknowledgments', '09:00', 2, 26
    UNION ALL SELECT 'zoho_sync', '23:00', 3, 26
    UNION ALL SELECT 'check_alerts', '06:00', 4, 26
    UNION ALL SELECT 'fetch_fx_rate', '07:05', 5, 26
    UNION ALL SELECT 'daily_digest', '08:15', 6, 26
    UNION ALL SELECT 'document_copy_cleanup', '02:15', 7, 26
    UNION ALL SELECT 'prospect_expiry', '06:40', 11, 26
    UNION ALL SELECT 'associate_top_rate', '06:50', 12, 26
  ) q
  LEFT JOIN job_runs r ON r.job = q.job
 ORDER BY q.guide_row;
