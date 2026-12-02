'use strict';

/**
 * Owner request 2 Dec 2026: the Scheduled jobs check. Port of PHP tests/Integration/ScheduledJobsCheckTest.php.
 */
const fs = require('fs');
const path = require('path');
const db = require('../../src/config/db');
const sj = require('../../src/services/scheduledJobs');

const ROOT = path.resolve(__dirname, '..', '..', '..', '..');
const fmt = (ms) => { const d = new Date(ms); const p = (n) => String(n).padStart(2, '0'); return `${d.getFullYear()}-${p(d.getMonth() + 1)}-${p(d.getDate())} ${p(d.getHours())}:${p(d.getMinutes())}:${p(d.getSeconds())}`; };

describe('Scheduled jobs check', () => {
  let savedEnv;
  beforeEach(() => { savedEnv = process.env.APP_ENV; });
  afterEach(async () => {
    await db.execute('DELETE FROM job_runs');
    sj.setNow(null);
    if (savedEnv === undefined) delete process.env.APP_ENV; else process.env.APP_ENV = savedEnv;
  });
  afterAll(async () => { await db.pool.end(); });

  it('states from the recorded runs', async () => {
    await db.execute('DELETE FROM job_runs');
    const now = Date.now();
    sj.setNow(now);
    const at = (h) => fmt(now - h * 3600000);
    const ins = (j, s, f, r, m, ok) => db.execute('INSERT INTO job_runs (job, last_started_at, last_finished_at, last_result, last_message, last_ok_at) VALUES (:j, :s, :f, :r, :m, :ok)', { j, s, f, r, m, ok });
    await ins('fetch_fx_rate', at(2), at(2), 'ok', 'Rate 84.10 kept.', at(2));
    await ins('check_alerts', at(30), at(30), 'ok', 'done', at(30));
    await ins('daily_digest', at(1), at(1), 'failed', 'SMTP refused', at(30));
    await ins('zoho_sync', at(3), null, 'running', null, null);
    await ins('prospect_expiry', fmt(now - 600000), null, 'running', null, at(20));
    const s = Object.fromEntries((await sj.status()).map((x) => [x.key, x]));
    expect([s.fetch_fx_rate.state, s.check_alerts.state, s.daily_digest.state, s.zoho_sync.state, s.prospect_expiry.state, s.associate_top_rate.state])
      .toEqual(['ok', 'late', 'failed', 'failed', 'running', 'never']);
    expect(s.daily_digest.message).toBe('Last run FAILED: SMTP refused');
    expect(s.zoho_sync.message).toContain('never finished');
    expect(s.associate_top_rate.message).toBe('Never run — add it in cPanel › Cron Jobs (deployment guide, section 10, row 12).');
  });

  it('never run warns only on a production server', async () => {
    await db.execute('DELETE FROM job_runs');
    process.env.APP_ENV = 'local';
    expect(await sj.problems()).toEqual([]);
    process.env.APP_ENV = 'production';
    expect(await sj.problems()).toHaveLength(Object.keys(sj.JOBS).length);
  });

  it('a run is recorded, with the line the job prints', async () => {
    await db.execute('DELETE FROM job_runs');
    await sj.track('associate_top_rate', async () => 3, (n) => `Associate top rate: ${n} notice(s) sent.`);
    const r = await db.queryOne("SELECT * FROM job_runs WHERE job = 'associate_top_rate'");
    expect([r.last_result, r.last_message]).toEqual(['ok', 'Associate top rate: 3 notice(s) sent.']);
    await expect(sj.track('fetch_fx_rate', async () => { throw new Error('no network'); })).rejects.toThrow('no network');
    expect((await db.queryOne("SELECT last_result, last_message FROM job_runs WHERE job = 'fetch_fx_rate'"))).toEqual({ last_result: 'failed', last_message: 'no network' });
  });

  it('one list everywhere', () => {
    const sql = fs.readFileSync(path.join(ROOT, 'docs/checks/check_cron_jobs.sql'), 'utf8');
    const guide = fs.readFileSync(path.join(ROOT, 'docs/guides/DEPLOYMENT_GUIDE_BLUEHOST.md'), 'utf8');
    const php = fs.readFileSync(path.join(ROOT, 'PHP_MySQL_Version/app/src/Services/ScheduledJobs.php'), 'utf8');
    for (const [key, [label, phpFile, nodeJob, when, late, row]] of Object.entries(sj.JOBS)) {
      expect(sql).toContain(`'${key}'`);
      expect(guide).toContain(`app/cron/${phpFile}`);
      expect(fs.readFileSync(path.join(ROOT, 'NODE_MySQL_Version/app/src/jobs', nodeJob), 'utf8')).toContain(`track('${key}'`);
      expect(fs.readFileSync(path.join(ROOT, 'PHP_MySQL_Version/app/cron', phpFile), 'utf8')).toContain(`ScheduledJobs::track('${key}')`);
      expect(php).toContain(`'${key}' => ['${label}', '${phpFile}', '${nodeJob}', '${when}', ${late}, ${row}]`);
    }
  });
});
