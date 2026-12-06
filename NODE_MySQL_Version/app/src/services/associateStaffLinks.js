'use strict';

/**
 * D-483 (owner 4 Dec 2026: "we must need to see the links he generated ... and if needed we can extend the expiry or
 * expire sooner"; mockups docs/mockups/2026-12-04-d483-staff-buyer-links approved): on the staff associate page, every
 * buyer registration link with the status he sees, his question to NexaCrest, Copy link (the same link), Change expiry
 * (tomorrow to 90 days from today) and End this link now — each with a reason, audited, and a portal notice to him.
 * PHP twin: Services/AssociateStaffLinks.php.
 */
const db = require('../config/db');
const dates = require('../helpers/dates');
const { todayIst } = require('../helpers/dbDateTime');
const invitations = require('../repositories/associateInvitationRepository');
const events = require('../repositories/associateEventRepository');
const audit = require('../repositories/auditLogRepository');
const clientHelp = require('./associateClientHelp');

const MAX_DAYS = 90;

const day = (v) => (v ? String(v instanceof Date ? v.toISOString() : v).slice(0, 10) : '');
const plusDays = (ymd, n) => { const d = new Date(`${ymd}T00:00:00Z`); d.setUTCDate(d.getUTCDate() + n); return d.toISOString().slice(0, 10); };
const len = (s) => [...String(s)].length;

async function latestAsks(associateId) {
  const rows = await db.query(`SELECT l.entity_id, l.new_value, l.created_at FROM audit_log l JOIN associate_invitations i ON i.id = l.entity_id
    WHERE l.action_type = 'ASSOCIATE_ASKED_ABOUT_CLIENT' AND l.entity_type = 'associate_invitations' AND i.associate_id = :a ORDER BY l.id`, { a: Number(associateId) });
  const out = {};
  for (const r of rows) out[Number(r.entity_id)] = `${clientHelp.ASK_REASONS[String(r.new_value)] || 'Asked NexaCrest'} — ${dates.short(day(r.created_at))}`;
  return out;
}

async function rows(a) {
  const appUrl = require('./associateService').appUrl();
  const asked = await latestAsks(a.id);
  const out = [];
  for (const inv of await invitations.forAssociate(Number(a.id))) {
    if (inv.kind !== 'client_link') continue;
    const st = await clientHelp.state(inv);
    const used = !!inv.submission_id || !['created', 'opened', 'expired'].includes(inv.status);
    out.push({
      id: Number(inv.id), created: dates.short(day(inv.created_at)), company: String(inv.company_name), country: String(inv.country || ''), email: String(inv.buyer_email || ''),
      status: String(st.label), detail: st.detail || null,
      expires: inv.expires_at ? dates.short(day(inv.expires_at)) : '—', expires_on: inv.expires_at ? day(inv.expires_at) : '',
      url: `${appUrl.replace(/\/+$/, '')}/invite/${inv.token}`,
      changeable: !used, endable: invitations.isUsable(inv),
      asked: !used || inv.status === 'registered' ? (asked[Number(inv.id)] || null) : null,
    });
  }
  return out;
}

async function find(a, invId) {
  const inv = await invitations.find(Number(invId));
  return inv && Number(inv.associate_id) === Number(a.id) && inv.kind === 'client_link' ? inv : null;
}

const reasonError = (reason) => (len(reason) < 10 || len(reason) > 300 ? 'Say why (10 to 300 characters).' : null);

async function changeExpiry(a, invId, date, reason, userId) {
  const inv = await find(a, invId);
  reason = String(reason || '').trim();
  date = String(date || '').trim();
  if (!inv) return [false, 'Link not found.'];
  if (inv.submission_id || !['created', 'opened', 'expired'].includes(inv.status)) return [false, 'This link was already used — nothing to change.'];
  const today = todayIst();
  const max = plusDays(today, MAX_DAYS);
  if (!/^\d{4}-\d{2}-\d{2}$/.test(date) || Number.isNaN(Date.parse(`${date}T00:00:00Z`)) || date <= today || date > max) {
    return [false, `Choose a date from tomorrow to ${dates.short(max)} (${MAX_DAYS} days from today).`];
  }
  const e = reasonError(reason);
  if (e) return [false, e];
  const old = inv.expires_at ? day(inv.expires_at) : null;
  await invitations.setStatus(Number(inv.id), inv.status === 'expired' ? 'created' : String(inv.status), { expires_at: `${date} 23:59:59` });
  await audit.log(userId, 'ASSOCIATE_LINK_EXPIRY_CHANGED', 'associate_invitations', Number(inv.id), 'expires_at', old, date, reason);
  await events.add(Number(a.id), 'link_changed', `NexaCrest changed your link for ${inv.company_name}: it now works until ${dates.short(date)}. Reason: ${reason}`, null, null, Number(inv.id), userId, true);
  return [true, `The link for ${inv.company_name} now works until ${dates.short(date)}. The associate is told in their portal.`];
}

async function end(a, invId, reason, userId) {
  const inv = await find(a, invId);
  reason = String(reason || '').trim();
  if (!inv) return [false, 'Link not found.'];
  if (!invitations.isUsable(inv)) return [false, 'This link no longer works — nothing to end.'];
  const e = reasonError(reason);
  if (e) return [false, e];
  await invitations.setStatus(Number(inv.id), 'cancelled');
  await audit.log(userId, 'ASSOCIATE_LINK_ENDED', 'associate_invitations', Number(inv.id), 'status', String(inv.status), 'cancelled', reason);
  await events.add(Number(a.id), 'link_cancelled', `NexaCrest ended your link for ${inv.company_name} — it no longer works. Reason: ${reason} If the buyer still needs a link, create a new one.`, null, null, Number(inv.id), userId, true);
  return [true, `The link for ${inv.company_name} is ended — it no longer works. The associate is told in their portal.`];
}

module.exports = { MAX_DAYS, rows, changeExpiry, end, plusDays };
