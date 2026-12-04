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

const PARTIES = ['client', 'associate'];
const MAX_DAYS = 180;

async function days() {
  const raw = await companySettingsRepository.get('login_remember_device_outside_days');
  const d = parseInt(raw ?? '90', 10);
  return Math.max(0, Math.min(MAX_DAYS, Number.isNaN(d) ? 90 : d));
}

const cookieName = (party) => `nexacrest_device_${party}`;
const sha256 = (s) => crypto.createHash('sha256').update(String(s)).digest('hex');
const sign = (payload) => crypto.createHmac('sha256', `outside-device|${env.get('APP_ENCRYPTION_KEY', '') || ''}`).update(payload).digest('hex');

function cookieFrom(req, party) {
  const header = (req && req.headers && req.headers.cookie) || '';
  for (const part of header.split(';')) {
    const i = part.indexOf('=');
    if (i > 0 && part.slice(0, i).trim() === cookieName(party)) return decodeURIComponent(part.slice(i + 1).trim());
  }
  return '';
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
  if (res && typeof res.cookie === 'function') {
    res.cookie(cookieName(party), value, { expires, path: '/', secure: !env.isLocal(), httpOnly: true, sameSite: 'lax' });
  }
  return value;
}

/** True when this device carries a valid, unexpired remembered sign-in for this buyer / associate and his current password. */
async function isRemembered(req, party, partyId, passwordHash, cookie = null) {
  if ((await days()) <= 0 || !PARTIES.includes(party)) return false;
  const parts = String(cookie !== null ? cookie : cookieFrom(req, party)).split('.');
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

module.exports = { PARTIES, MAX_DAYS, days, cookieName, remember, isRemembered, newDeviceNotice };
