'use strict';

/**
 * Owner decision D-463 (4 Dec 2026): buyers and associates enter the e-mailed login code once on a device; it is then
 * remembered for login_remember_device_outside_days (default 90, 0 = always ask); a password change forgets it.
 * PHP twin: OutsideDeviceD463Test.php.
 */
const crypto = require('crypto');
const request = require('supertest');
const app = require('../../src/server');
const db = require('../../src/config/db');
const passwordHash = require('../../src/helpers/passwordHash');
const companySettingsRepository = require('../../src/repositories/companySettingsRepository');
const associateRepository = require('../../src/repositories/associateRepository');
const outsideDeviceService = require('../../src/services/outsideDeviceService');
const { createTestClient } = require('../support/fixtures');

describe('D-463 remembered device for buyers and associates', () => {
  const PASSWORD = 'Known-Password-123!';
  const csrfOf = (html) => html.match(/name="_csrf"\s+value="([^"]+)"/)[1];
  let before;

  beforeAll(async () => {
    global.__D265_MANUAL_LOGIN_CODE__ = true; // see the raw code step (tests/support/loginCodeAuto.js)
    before = await companySettingsRepository.get('login_remember_device_outside_days');
  });
  afterEach(async () => {
    await companySettingsRepository.set('login_remember_device_outside_days', String(before ?? '90'));
  });
  afterAll(async () => {
    global.__D265_MANUAL_LOGIN_CODE__ = false;
    await db.pool.end();
  });

  test('the setting is seeded at 90', async () => {
    expect(String(before)).toBe('90');
    expect(await outsideDeviceService.days()).toBe(90);
  });

  test('a buyer enters the code once per device; a password change or 0 days asks again', async () => {
    const email = `d463-buyer-${crypto.randomBytes(4).toString('hex')}@nexacrest.test`;
    const clientId = await createTestClient(email);
    await db.execute('INSERT INTO client_logins (client_id, password_hash, force_password_change) VALUES (:c, :h, 0)', { c: clientId, h: await passwordHash.hash(PASSWORD) });
    // A fresh browser each time; `device` is the remembered-device cookie it carries (if any).
    const login = async (device = '') => {
      const agent = request.agent(app);
      const page = await agent.get('/client/login');
      const t = csrfOf(page.text);
      const req = agent.post('/client/login').type('form');
      if (device) req.set('Cookie', `${device}; ${String(page.headers['set-cookie'] || '').split(';')[0]}`);
      return { agent, res: await req.send({ _csrf: t, email, password: PASSWORD }) };
    };
    let { agent, res } = await login();
    expect(res.headers.location).toBe('/client/login/code');
    const codePage = (await agent.get('/client/login/code')).text;
    const code = codePage.match(/code is: <strong>(\d{6})<\/strong>/)[1];
    const codeCsrf = csrfOf(codePage);
    res = await agent.post('/client/login/code').type('form').send({ _csrf: codeCsrf, code });
    expect(res.headers.location).toBe('/client');
    const device = (res.headers['set-cookie'] || []).find((c) => c.startsWith('nexacrest_device_client=')).split(';')[0];

    ({ res } = await login(device));
    expect(res.headers.location).toBe('/client'); // the same device: no code
    const audit = await db.queryOne("SELECT reason FROM audit_log WHERE action_type = 'CLIENT_LOGIN_SUCCESS' AND entity_id = :c ORDER BY id DESC LIMIT 1", { c: clientId });
    expect(audit.reason).toContain('remembered device');
    expect((await login()).res.headers.location).toBe('/client/login/code'); // another device: the code

    await db.execute('UPDATE client_logins SET password_hash = :h WHERE client_id = :c', { h: await passwordHash.hash(PASSWORD), c: clientId });
    expect((await login(device)).res.headers.location).toBe('/client/login/code'); // a password change forgets the device
    await companySettingsRepository.set('login_remember_device_outside_days', '0');
    expect((await login(device)).res.headers.location).toBe('/client/login/code'); // 0 = always ask
  });

  test('isRemembered: another person, a forged cookie and a changed password are refused', async () => {
    const id = await associateRepository.create({ name: `D463 Assoc ${crypto.randomBytes(3).toString('hex')}`, based_in: 'abroad', currency_code: 'USD',
      email: `d463-assoc-${crypto.randomBytes(4).toString('hex')}@assoc.test`, status: 'active', portal_enabled: 1 }, null);
    const value = await outsideDeviceService.remember(null, 'associate', id, 'hash-1');
    expect(await outsideDeviceService.isRemembered(null, 'associate', id, 'hash-1', value)).toBe(true);
    expect(await outsideDeviceService.isRemembered(null, 'associate', id + 1, 'hash-1', value)).toBe(false);
    expect(await outsideDeviceService.isRemembered(null, 'client', id, 'hash-1', value)).toBe(false);
    expect(await outsideDeviceService.isRemembered(null, 'associate', id, 'hash-2', value)).toBe(false);
    expect(await outsideDeviceService.isRemembered(null, 'associate', id, 'hash-1', 'forged.value.signature')).toBe(false);
  });
});
