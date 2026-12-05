'use strict';

/**
 * Audit 4 Dec 2026 (owner: the tool must look established): the dashboard's Recent Activity
 * shows plain words instead of raw codes — "Signed in", "Client #1", "04 Dec 2026, 10:20" —
 * not "LOGIN_SUCCESS_2FA", "clients 1", "2026-12-04 10:20:16". The Audit Log keeps the codes.
 * Mirrors PHP App\Helpers\AuditWords.
 */
const dates = require('./dates');

const ACTIONS = {
  LOGIN_SUCCESS: 'Signed in',
  LOGIN_SUCCESS_2FA: 'Signed in',
  LOGIN_FAILED: 'Sign-in failed',
  LOGOUT: 'Signed out',
  DEPARTMENT_SELECTED: 'Chose a department',
  CLIENT_LOGIN_SUCCESS: 'Buyer signed in to the portal',
  ASSOCIATE_LOGIN: 'Associate signed in to the portal',
};

/** Short forms written in capitals ("Amendment MD approved", "PI generated"). */
const ABBREVIATIONS = ['md', 'ed', 'pi', 'qt', 'po', 'kyc', 'lc', 'ci', 'bl', 'cafin', 'gst', 'tds', 'fx', 'ecgc', 'csv', 'pdf', 'docx', 'cha', 'hs', 'ca', 'fy', 'sop', 'otp', 'id', 'fob', 'inr', 'usd', 'utr'];

const ENTITIES = {
  users: 'User',
  user_department_memberships: 'Department membership',
  client_intake_submissions: 'Quotation request',
  incentive_payouts: 'Payout',
  order_products: 'Order line',
};

function ucfirst(s) {
  return s.charAt(0).toUpperCase() + s.slice(1);
}

function action(code) {
  const c = String(code || '').trim();
  if (c === '') return '—';
  if (ACTIONS[c]) return ACTIONS[c];
  const words = c.toLowerCase().replace(/_/g, ' ').replace(/\b2fa\b/, 'with code')
    .replace(new RegExp(`\\b(${ABBREVIATIONS.join('|')})\\b`, 'g'), (m) => m.toUpperCase());
  return ucfirst(words.replace(/zoho/g, 'Zoho'));
}

function entity(table, id) {
  const t = String(table || '').trim();
  if (t === '') return '—';
  const name = ENTITIES[t] || ucfirst(t.replace(/([^s])s$/, '$1').replace(/_/g, ' '));
  return id !== null && id !== undefined && String(id) !== '' ? `${name} #${id}` : name;
}

/**
 * App redesign (owner "approve all", 5 Dec 2026, mockup a09): the Audit Log's "Field" in words. A field may hold
 * several keys joined by "|" (the permissions a refused action needed). Each key: the permission's own name
 * (permissions.name, passed in), else the Settings label, else the key read out ("acting_as" → "Acting as").
 */
function field(key, permissionNames = {}) {
  const k0 = String(key || '').trim();
  if (k0 === '') return '';
  const { LABELS } = require('./settingLabels');
  return k0.split('|').map((part) => {
    const k = part.trim();
    if (Object.prototype.hasOwnProperty.call(permissionNames, k)) return permissionNames[k];
    if (Object.prototype.hasOwnProperty.call(LABELS, k)) return LABELS[k][0];
    const words = k.replace(/_/g, ' ').replace(/:/g, ': ').replace(/\s+/g, ' ').trim().toLowerCase()
      .replace(new RegExp(`\\b(${ABBREVIATIONS.join('|')})\\b`, 'g'), (m) => m.toUpperCase());
    return ucfirst(words);
  }).join(' or ');
}

/** The record an entry is about: its own name when the page looked it up ("Export Executive (user)"), else the record type in words with its number. */
function on(table, id, names = {}) {
  const t = String(table || '').trim();
  const key = `${t}:${id}`;
  if (t !== '' && id !== null && id !== undefined && names[key] && String(names[key]).trim() !== '') {
    return `${names[key]} (${entity(t, null).toLowerCase()})`;
  }
  return entity(t, id);
}

/** '2026-12-04 10:20:16' → '04 Dec 2026, 10:20'. */
function when(value) {
  const m = String(value || '').match(/^\d{4}-\d{2}-\d{2}(?:[ T](\d{2}:\d{2}))?/);
  if (!m) return value ? String(value) : '';
  return dates.short(value) + (m[1] ? `, ${m[1]}` : '');
}

module.exports = { action, entity, when, field, on };
