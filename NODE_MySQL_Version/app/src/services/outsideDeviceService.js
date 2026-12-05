'use strict';

const crypto = require('crypto');
const db = require('../config/db');
const env = require('../config/env');
const companySettingsRepository = require('../repositories/companySettingsRepository');
const { formatForDb, parseDbDateTime } = require('../helpers/dbDateTime');

// Port of App\Services\OutsideDeviceService — owner decision D-463 (4 Dec 2026): a buyer or an associate enters the
// e-mailed login code once on a device; the device is then remembered for login_remember_device_outside_days (default
// 90, 0 = always ask). Staff keep login_remember_browser_days (D-369). Cookie "selector.validator.signature", HttpOnly,
// SameSite=Lax, Secure except in local dev; the server keeps a fingerprint of the password hash — a password change
// forgets every remembered device.
// D-507 (owner 5 Dec 2026: "approve"): each person has his own cookie ("nexacrest_device_<party>_<id>"), so a browser
// remembers every buyer / associate who entered his code on it (up to MAX_PEOPLE; the one used longest ago makes room).
// The older shared cookie ("nexacrest_device_<party>") is still read, so passes issued before D-507 keep working.

const PARTIES = ['client', 'associate'];
const MAX_DAYS = 180;
const MAX_PEOPLE = 10; // D-507: at most this many people of one kind remembered on one browser

async function days() {
  const raw = await companySettingsRepository.get('login_remember_device_outside_days');
  const d = parseInt(raw ?? '90', 10);
  return Math.max(0, Math.min(MAX_DAYS, Number.isNaN(d) ? 90 : d));
}

/** D-507: with an id, that person's own cookie; without, the shared cookie used before D-507 (still read). */
const cookieName = (party, partyId = null) => `nexacrest_device_${party}${partyId !== null && partyId !== undefined ? `_${partyId}` : ''}`;
const sha256 = (s) => crypto.createHash('sha256').update(String(s)).digest('hex');
const sign = (payload) => crypto.createHmac('sha256', `outside-device|${env.get('APP_ENCRYPTION_KEY', '') || ''}`).update(payload).digest('hex');

function allCookies(req) {
  const out = {};
  const header = (req && req.headers && req.headers.cookie) || '';
  for (const part of header.split(';')) {
    const i = part.indexOf('=');
    if (i > 0) out[part.slice(0, i).trim()] = decodeURIComponent(part.slice(i + 1).trim());
  }
  return out;
}

/** D-507: the per-person cookies of this kind on this browser: { party id: value }. */
function personCookies(req, party) {
  const out = {};
  const re = new RegExp(`^nexacrest_device_${party}_(\\d+)$`);
  for (const [name, value] of Object.entries(allCookies(req))) {
    const m = name.match(re);
    if (m) out[Number(m[1])] = value;
  }
  return out;
}

function clearCookie(res, name) {
  if (res && typeof res.clearCookie === 'function') res.clearCookie(name, { path: '/', secure: !env.isLocal(), httpOnly: true, sameSite: 'lax' });
}

/** D-507: makes room for one more person — drops the pass used longest ago (an unknown one first). */
async function makeRoom(res, party, partyId) {
  const others = personCookies(res && res.req, party);
  delete others[Number(partyId)];
  while (Object.keys(others).length >= MAX_PEOPLE) {
    let oldest = null;
    let oldestAt = Infinity;
    for (const [id, value] of Object.entries(others)) {
      const row = await db.queryOne('SELECT COALESCE(last_used_at, created_at) AS at FROM outside_remembered_devices WHERE selector = :s AND party = :p LIMIT 1',
        { s: String(value).split('.')[0], p: party });
      const at = row && row.at ? parseDbDateTime(row.at).getTime() : 0;
      if (at < oldestAt) { oldest = id; oldestAt = at; }
    }
    clearCookie(res, cookieName(party, Number(oldest)));
    delete others[oldest];
  }
}

/** D-471 / D-507: forget this person on this browser (his own cookie, and the shared one). */
function forgetHere(res, party, partyId) {
  clearCookie(res, cookieName(party, Number(partyId)));
  clearCookie(res, cookieName(party));
}

function safeEqual(a, b) {
  const x = Buffer.from(String(a));
  const y = Buffer.from(String(b));
  return x.length === y.length && crypto.timingSafeEqual(x, y);
}

/** Remembers this device for the buyer / associate; returns the cookie value ('' when the setting is 0). */
async function remember(res, party, partyId, passwordHash) {
  const n = await days();
  if (n <= 0 || !PARTIES.includes(party)) return '';
  const selector = crypto.randomBytes(12).toString('hex');
  const validator = crypto.randomBytes(32).toString('hex');
  const expires = new Date(Date.now() + n * 86400000);
  await db.execute(`INSERT INTO outside_remembered_devices (party, party_id, selector, validator_hash, password_fp, expires_at)
    VALUES (:p, :i, :s, :h, :f, :e)`, { p: party, i: Number(partyId), s: selector, h: sha256(validator), f: sha256(passwordHash || ''), e: formatForDb(expires) });
  const value = `${selector}.${validator}.${sign(`${party}|${selector}.${validator}`)}`;
  await makeRoom(res, party, partyId);
  if (res && typeof res.cookie === 'function') {
    res.cookie(cookieName(party, Number(partyId)), value, { expires, path: '/', secure: !env.isLocal(), httpOnly: true, sameSite: 'lax' });
  }
  return value;
}

/** True when this device carries a valid, unexpired remembered sign-in for this buyer / associate and his current password. */
async function isRemembered(req, party, partyId, passwordHash, cookie = null) {
  if ((await days()) <= 0 || !PARTIES.includes(party)) return false;
  if (cookie === null) {
    // D-507: his own cookie first, then the shared one issued before D-507.
    const jar = allCookies(req);
    for (const name of [cookieName(party, Number(partyId)), cookieName(party)]) {
      if (jar[name] && (await isRemembered(req, party, partyId, passwordHash, jar[name]))) return true;
    }
    return false;
  }
  const parts = String(cookie).split('.');
  if (parts.length !== 3 || !safeEqual(sign(`${party}|${parts[0]}.${parts[1]}`), parts[2])) return false;
  const row = await db.queryOne('SELECT * FROM outside_remembered_devices WHERE selector = :s AND party = :p LIMIT 1', { s: parts[0], p: party });
  if (!row || Number(row.party_id) !== Number(partyId) || parseDbDateTime(row.expires_at).getTime() < Date.now()
    || !safeEqual(row.password_fp, sha256(passwordHash || '')) || !safeEqual(row.validator_hash, sha256(parts[1]))) return false;
  await db.execute('UPDATE outside_remembered_devices SET last_used_at = NOW() WHERE id = :id', { id: row.id });
  return true;
}

/** "New login to your NexaCrest account" — sent when a device is remembered for the first time. */
async function newDeviceNotice(party, email, who) {
  const body = `Hello ${who},\n\nYour NexaCrest account was just signed in to from a new device or browser. It will be remembered for ${await days()} days, so you will not need a code there.\n\nIf this was not you, change your password now — that also forgets every remembered device.\n\nNexaCrest International`;
  try {
    await require('./emailService').sendPlainText(email, 'New login to your NexaCrest account', body, { isSecurityEmail: true, kind: 'login_code', audience: party === 'client' ? 'buyer' : 'associate' });
  } catch (e) {
    // a notice only — the login itself already succeeded
  }
}

module.exports = { PARTIES, MAX_DAYS, MAX_PEOPLE, days, cookieName, remember, isRemembered, forgetHere, newDeviceNotice };
