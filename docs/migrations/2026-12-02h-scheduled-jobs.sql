-- 2026-12-02h — Scheduled jobs check (owner 2 Dec 2026: "Scheduled jobs check — yes").
--  - job_runs: one row per scheduled job — when it last started and finished, OK / failed, its last message, its last
--    good run. Every job writes it itself (ScheduledJobs::track / scheduledJobs.track); Settings › Scheduled jobs, the
--    morning e-mail and the Setup checklist read it.
-- No ALTER, no PREPARE (owner D-371): CREATE TABLE IF NOT EXISTS; a second run changes nothing.
-- Run docs/checks/check_all_migrations.sql first: this file's row says NEEDED until it has run.
-- Then, after the jobs have had a day to run, docs/checks/check_cron_jobs.sql shows every job's last run.
SET NAMES utf8mb4;
CREATE TABLE IF NOT EXISTS job_runs (
  job               VARCHAR(50) NOT NULL PRIMARY KEY,   -- the job's key, e.g. fetch_fx_rate (ScheduledJobs::JOBS)
  last_started_at   DATETIME NULL,
  last_finished_at  DATETIME NULL,
  last_result       VARCHAR(10) NOT NULL DEFAULT 'running', -- running / ok / failed
  last_message      VARCHAR(500) NULL,                  -- the job's last printed line, or the error
  last_ok_at        DATETIME NULL,                      -- the last run that finished OK
  updated_at        TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
