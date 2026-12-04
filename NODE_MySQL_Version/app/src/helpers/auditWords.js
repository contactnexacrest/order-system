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

/** '2026-12-04 10:20:16' → '04 Dec 2026, 10:20'. */
function when(value) {
  const m = String(value || '').match(/^\d{4}-\d{2}-\d{2}(?:[ T](\d{2}:\d{2}))?/);
  if (!m) return value ? String(value) : '';
  return dates.short(value) + (m[1] ? `, ${m[1]}` : '');
}

module.exports = { action, entity, when };
