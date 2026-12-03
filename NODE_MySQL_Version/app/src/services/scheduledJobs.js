'use strict';

/**
 * Owner request 2 Dec 2026 ("Scheduled jobs check — yes"): one list of the jobs the server must run, and a record of
 * each run (table job_runs), so Settings › Scheduled jobs, the morning e-mail and the Setup checklist show a job that was
 * never added, has stopped, or failed. Every job's run() goes through track(key, fn). Port of PHP App\Services\ScheduledJobs
 * (same list, same states, same texts).
 */
const db = require('../config/db');
const env = require('../config/env');

/** key => [label, PHP script, Node job, when (IST), late after (hours), deployment-guide cron row]. Add a new job HERE. */
const JOBS = {
  dispatch_deferred_emails: ['E-mails waiting to be sent', 'dispatch_deferred_emails.php', 'dispatchDeferredEmails.js', 'every hour (Node: every 10 minutes)', 3, 1],
  auto_confirm_oc_acknowledgments: ['Order Confirmation auto-confirm', 'auto_confirm_oc_acknowledgments.php', 'autoConfirmOcAcknowledgments.js', '09:00 daily (Node: every 15 minutes)', 26, 2],
  zoho_sync: ['Zoho Books sync', 'zoho_sync.php', 'zohoSync.js', '23:00 daily (Node: every hour)', 26, 3],
  check_alerts: ['Alerts (licences, agreements, TDS, disputes)', 'check_alerts.php', 'checkAlerts.js', '06:00 daily', 26, 4],
  fetch_fx_rate: ['Exchange rate for prices (D-301)', 'fetch_fx_rate.php', 'fetchFxRate.js', '07:05 daily', 26, 5],
  daily_digest: ['Morning e-mail and associate reminders / payouts', 'daily_digest.php', 'dailyDigest.js', '08:15 daily', 26, 6],
  document_copy_cleanup: ['Document copies clean-up', 'document_copy_cleanup.php', 'documentCopyCleanup.js', '02:15 daily', 26, 7],
  prospect_expiry: ['Quick-quote prospects (D-394)', 'prospect_expiry.php', 'prospectExpiry.js', '06:40 daily', 26, 11],
  associate_top_rate: ['Associate top rate, new clients and agreement renewals (D-442, D-454)', 'associate_top_rate.php', 'associateTopRate.js', '06:50 daily', 26, 12],
};
const STUCK_HOURS = 2;
let nowOverride = null;
function setNow(ms) { nowOverride = ms; }

async function start(key) {
  try {
    await db.execute(`INSERT INTO job_runs (job, last_started_at, last_result) VALUES (:j, NOW(), 'running')
      ON DUPLICATE KEY UPDATE last_started_at = NOW(), last_result = 'running'`, { j: key });
  } catch (e) { /* the table may not exist yet (before migration 2026-12-02h): the job still runs */ }
}

async function finish(key, ok, message) {
  try {
    await db.execute(`INSERT INTO job_runs (job, last_started_at, last_finished_at, last_result, last_message, last_ok_at)
      VALUES (:j, NOW(), NOW(), :r, :m, ${ok ? 'NOW()' : 'NULL'})
      ON DUPLICATE KEY UPDATE last_finished_at = NOW(), last_result = VALUES(last_result), last_message = VALUES(last_message)${ok ? ', last_ok_at = NOW()' : ''}`,
    { j: key, r: ok ? 'ok' : 'failed', m: [...String(message ?? '')].slice(0, 500).join('') });
  } catch (e) { /* see start() */ }
}

/** A short line for the record: the job's own text, or its counts. */
function describe(result) {
  if (result === undefined || result === null) return 'Finished.';
  if (typeof result === 'string') return result;
  if (typeof result === 'object' && typeof result.message === 'string') return result.message;
  try { return JSON.stringify(result).slice(0, 300); } catch (e) { return 'Finished.'; }
}

/**
 * Runs a job and records it: OK with its result, or FAILED with the error (which is thrown on, as before). A job whose
 * result says { status: 'failed' } (the exchange rate) is recorded as failed too.
 */
async function track(key, fn, text = null) {
  await start(key);
  try {
    const result = await fn();
    let line;
    try { line = text ? text(result) : describe(result); } catch (e) { line = describe(result); }
    await finish(key, !(result && typeof result === 'object' && result.status === 'failed'), line);
    return result;
  } catch (e) {
    await finish(key, false, (e && e.message) || String(e));
    throw e;
  }
}

const ago = (seconds) => {
  const h = Math.floor(Math.max(0, seconds) / 3600);
  if (h < 1) return `${Math.floor(Math.max(0, seconds) / 60)} minutes ago`;
  return h < 48 ? `${h} hours ago` : `${Math.floor(h / 24)} days ago`;
};
const toTime = (v) => (v ? new Date(v).getTime() : 0);

/** One row per expected job: state ok | late | failed | never | running, with a plain message. */
async function status() {
  let rows = {};
  try {
    for (const r of await db.query('SELECT * FROM job_runs')) rows[String(r.job)] = r;
  } catch (e) { rows = null; }
  const now = nowOverride ?? Date.now();
  return Object.entries(JOBS).map(([key, [label, php, node, when, lateHours, row]]) => {
    const r = rows ? rows[key] : null;
    const item = { key, label, php, node, when, guide_row: row, state: 'never',
      message: `Never run — add it in cPanel › Cron Jobs (deployment guide, section 10, row ${row}).`,
      last_ok_at: r ? r.last_ok_at : null, last_finished_at: r ? r.last_finished_at : null };
    if (rows === null) {
      item.message = 'Run migration 2026-12-02h first — the app cannot record job runs yet.';
    } else if (r) {
      const started = toTime(r.last_started_at);
      const okAt = toTime(r.last_ok_at);
      if (r.last_result === 'running' && started > 0 && now - started > STUCK_HOURS * 3600000) {
        item.state = 'failed';
        item.message = `Started ${ago((now - started) / 1000)} and never finished — check its log.`;
      } else if (r.last_result === 'running') {
        item.state = 'running';
        item.message = `Running now (started ${ago((now - started) / 1000)}).`;
      } else if (r.last_result === 'failed') {
        item.state = 'failed';
        item.message = `Last run FAILED: ${r.last_message ?? ''}`;
      } else if (okAt === 0 || now - okAt > lateHours * 3600000) {
        item.state = 'late';
        item.message = `Last good run ${okAt === 0 ? 'unknown' : ago((now - okAt) / 1000)} — it should run ${when}. Check the cron line.`;
      } else {
        item.state = 'ok';
        item.message = String(r.last_message ?? '');
      }
    }
    return item;
  });
}

/** Warnings for the morning e-mail and the Setup checklist ("never run" only on a production server). */
async function problems() {
  const production = String(env.get('APP_ENV', 'production')).toLowerCase() === 'production';
  return (await status())
    .filter((s) => s.state === 'late' || s.state === 'failed' || (s.state === 'never' && production))
    .map((s) => `${s.label}: ${s.message}`);
}

module.exports = { JOBS, STUCK_HOURS, setNow, start, finish, track, status, problems, ago, describe };
