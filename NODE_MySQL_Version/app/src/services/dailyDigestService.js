'use strict';

const db = require('../config/db');
const { todayIst } = require('../helpers/dbDateTime');
const departmentRepository = require('../repositories/departmentRepository');
const departmentTaskRepository = require('../repositories/departmentTaskRepository');
const documentReviewRepository = require('../repositories/documentReviewRepository');
const mailSenderService = require('./mailSenderService');

/**
 * Port of DailyDigestService.php. Owner decision 1 Nov 2026 (C-7b, O-7):
 * one e-mail per person per day listing what waits on them — the
 * department tasks they own or that sit unowned with their department
 * (overdue and escalated first), and the documents waiting for their
 * review. Review requests still arrive at once (C-7c); the digest only
 * repeats them. Nobody with nothing waiting gets an e-mail.
 */
const MONTHS = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
const dayLabel = (ymd) => { const [y, m, d] = String(ymd).slice(0, 10).split('-').map(Number); return `${d} ${MONTHS[m - 1]} ${y}`; };

/**
 * @param {number} userId
 * @param {object[]|null} openTasks departmentTaskRepository.open(), when the caller already has it (run() reads it once
 *   for everybody — 16 Nov 2026: reading it again per person made the job take ~25 ms × every active user)
 */
async function itemsFor(userId, openTasks = null) {
  const departmentIds = (await departmentRepository.activeMembershipsForUser(userId)).map((m) => Number(m.department_id));
  const tasks = (openTasks ?? await departmentTaskRepository.open()).filter((t) => Number(t.owner_id || 0) === Number(userId)
    || ((t.owner_id === null || t.owner_id === undefined) && departmentIds.includes(Number(t.department_id || 0))));
  tasks.sort((a, b) => (Number(b.escalated) - Number(a.escalated)) || (Number(b.overdue) - Number(a.overdue)) || String(a.due_on).localeCompare(String(b.due_on)));
  const items = tasks.map((t) => {
    const state = Number(t.escalated) === 1 ? 'ESCALATED' : (Number(t.overdue) === 1 ? 'OVERDUE' : 'due');
    return { kind: 'task', text: `${t.order_reference} — ${t.title} (${state} ${dayLabel(t.due_on)})${t.owner_id === null || t.owner_id === undefined ? ' — no owner yet' : ''}` };
  });
  for (const r of await documentReviewRepository.pendingForReviewer(userId)) {
    items.push({ kind: 'review', text: `${r.document_reference} (${r.document_type_name}) — waiting for your review` });
  }
  // D-260: a missing, failed or too-old backup goes to whoever manages company settings (MD / Admin).
  // (The person's permissions are only looked up when there is a backup problem to tell.)
  const problems = require('./backupStatusService').problems();
  const jobProblems = await require('./scheduledJobs').problems(); // owner request 2 Dec 2026
  if (problems.length > 0 || jobProblems.length > 0) {
    const u = await db.queryOne('SELECT role_id FROM users WHERE id = :id', { id: userId });
    const perms = await require('./permissionService').load(userId, u && u.role_id !== null ? Number(u.role_id) : null);
    if (perms.manage_company_settings) {
      for (const problem of problems) items.push({ kind: 'backup', text: problem });
      for (const problem of jobProblems) items.push({ kind: 'jobs', text: problem });
    }
  }
  return items;
}

function compose(name, items, date) {
  const tasks = items.filter((i) => i.kind === 'task');
  const reviews = items.filter((i) => i.kind === 'review');
  const count = (n, one) => `${n} ${one}${n === 1 ? '' : 's'}`;
  const backups = items.filter((i) => i.kind === 'backup');
  const subject = `NexaCrest — your day ${dayLabel(date)}: ${count(tasks.length, 'task')}, ${count(reviews.length, 'review')}${backups.length ? ' — BACKUP WARNING' : ''}${items.some((i) => i.kind === 'jobs') ? ' — SCHEDULED JOBS WARNING' : ''}`;
  let body = `Good morning ${name},\n\nThis is what waits on you today.\n`;
  if (tasks.length) body += `\nTasks (My tasks):\n${tasks.map((i) => `- ${i.text}`).join('\n')}\n`;
  if (reviews.length) body += `\nDocuments to review (My Reviews):\n${reviews.map((i) => `- ${i.text}`).join('\n')}\n`;
  if (backups.length) body += `\nBackups need attention (Admin › Backups):\n${backups.map((i) => `- ${i.text}`).join('\n')}\n`;
  const jobs = items.filter((i) => i.kind === 'jobs');
  if (jobs.length) body += `\nScheduled jobs need attention (Settings › Scheduled jobs):\n${jobs.map((i) => `- ${i.text}`).join('\n')}\n`;
  body += '\nOpen the app to act on them. You get this e-mail once a day, only when something waits on you.\n';
  return { subject, body };
}

/**
 * QA Round 8, R8-N02: the line the cron job prints — plain about mail being
 * off, and about digests that could not be sent.
 */
function summary(result) {
  if (result.mailOff) return 'Daily digest: the daily summary e-mail is switched off in Admin › E-mail settings — nothing sent.';
  return `Daily digest: ${result.sent} sent, ${result.skipped} with nothing waiting or already sent`
    + (result.failed > 0 ? `, ${result.failed} not sent (will be retried on the next run)` : '') + '.';
}

// Tests only: replaces the real mail sender (null restores it).
let sender = null;
function setSender(fn) {
  sender = fn;
}

/**
 * Sends today's digest to every active staff member with something waiting,
 * once per day. QA Round 8, R8-N02: only a digest that really left counts as
 * sent and uses up the day — with e-mail sending off nothing is claimed, and
 * a failed send is released so the next run tries again.
 */
async function run(date = null) {
  const day = date || todayIst();
  if (!sender && !(await require('./emailPolicy').allows('staff_daily_summary', 'staff'))) { // D-280: Admin › E-mail settings
    return { sent: 0, skipped: 0, failed: 0, mailOff: true };
  }
  const users = await db.query("SELECT id, name, email FROM users WHERE is_active = 1 AND email IS NOT NULL AND email <> '' ORDER BY id");
  let sent = 0;
  let skipped = 0;
  let failed = 0;
  const openTasks = await departmentTaskRepository.open(); // once for everybody (itemsFor())
  for (const u of users) {
    const items = await itemsFor(Number(u.id), openTasks);
    if (!items.length) { skipped++; continue; }
    // Once a day per person, even if the job runs twice.
    const claim = await db.execute('INSERT IGNORE INTO daily_digest_log (user_id, digest_date, items) VALUES (:u, :d, :n)', { u: u.id, d: day, n: items.length });
    if (claim.affectedRows !== 1) { skipped++; continue; }
    const mail = compose(String(u.name), items, day);
    const ok = sender ? await sender(String(u.email), mail.subject, mail.body) : await mailSenderService.send(String(u.email), mail.subject, mail.body, [], { kind: 'staff_daily_summary', audience: 'staff' });
    if (ok) {
      sent++;
    } else {
      await db.execute('DELETE FROM daily_digest_log WHERE user_id = :u AND digest_date = :d', { u: u.id, d: day });
      failed++;
    }
  }
  return { sent, skipped, failed, mailOff: false };
}

module.exports = { itemsFor, compose, run, setSender, summary };
