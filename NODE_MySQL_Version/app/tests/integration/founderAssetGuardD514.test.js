'use strict';

// D-514 (owner 6 Dec 2026, "approve and build it") and D-516 (same day): a
// protected founder's (MD / ED) signature and designation seal can be changed
// only by a founder — the MD or the ED, for either founder; the company seal and the fallback signature only by a founder.
// PHP twin: tests/Integration/FounderAssetGuardD514Test.php.

const request = require('supertest');
const app = require('../../src/server');
const db = require('../../src/config/db');
const userRepository = require('../../src/repositories/userRepository');
const guard = require('../../src/services/founderAssetGuard');
const { TEST_ADMIN_EMAIL, TEST_ADMIN_PASSWORD } = require('../support/globalSetup');

async function founders() {
  const rows = await db.query(
    "SELECT u.id FROM users u JOIN roles r ON r.id = u.role_id WHERE u.is_protected_account = 1 ORDER BY r.name = 'Managing Director' DESC, u.id"
  );
  expect(rows.length).toBeGreaterThanOrEqual(2);
  return [rows[0].id, rows[1].id];
}

async function activeAssetCount(userId) {
  const r = await db.queryOne('SELECT COUNT(*) AS n FROM user_signature_assets WHERE user_id = :u AND is_active = 1', { u: userId });
  return Number(r.n);
}

describe('D-514 founder-only signatures and seals', () => {
  let agent;
  let csrf;
  beforeAll(async () => {
    agent = request.agent(app);
    csrf = (await agent.get('/login')).text.match(/name="_csrf"\s+value="([^"]+)"/)[1];
    expect((await agent.post('/login').type('form').send({ _csrf: csrf, email: TEST_ADMIN_EMAIL, password: TEST_ADMIN_PASSWORD })).status).toBe(302);
    csrf = (await agent.get('/signatories')).text.match(/name="_csrf"\s+value="([^"]+)"/)[1];
  });

  test('the rule itself', async () => {
    const [md, ed] = await founders();
    const mdUser = await userRepository.findById(md);
    const edUser = await userRepository.findById(ed);
    const admin = { id: 999999, is_protected_account: 0 };
    const other = await db.queryOne('SELECT id FROM users WHERE is_protected_account = 0 LIMIT 1');

    expect(await guard.canChangeUserImages(mdUser, md)).toBe(true);
    expect(await guard.canChangeUserImages(edUser, md)).toBe(true); // D-516
    expect(await guard.canChangeUserImages(mdUser, ed)).toBe(true); // D-516
    expect(await guard.canChangeUserImages(admin, md)).toBe(false);
    expect(await guard.canChangeUserImages(admin, other.id)).toBe(true);
    for (const type of ['seal', 'signature']) {
      expect(guard.canChangeCompanyAsset(mdUser, type)).toBe(true);
      expect(guard.canChangeCompanyAsset(edUser, type)).toBe(true);
      expect(guard.canChangeCompanyAsset(admin, type)).toBe(false);
    }
    for (const type of ['logo', 'watermark']) expect(guard.canChangeCompanyAsset(admin, type)).toBe(true);
  });

  test('Admin is refused on the MD\'s images and the company seal / fallback signature', async () => {
    const [md] = await founders();
    const before = await activeAssetCount(md);
    await agent.post(`/signatories/users/${md}/upload`).type('form').send({ _csrf: csrf, asset_kind: 'signature', label: 'Test' });
    expect((await agent.get('/signatories')).text).toContain(guard.OWN_ONLY_MESSAGE);
    const a = await db.queryOne('SELECT id FROM user_signature_assets WHERE user_id = :u AND is_active = 1 LIMIT 1', { u: md });
    if (a) {
      await agent.post(`/signatories/user-assets/${a.id}/deactivate`).type('form').send({ _csrf: csrf });
      expect((await agent.get('/signatories')).text).toContain(guard.OWN_ONLY_MESSAGE);
    }
    expect(await activeAssetCount(md)).toBe(before);
    for (const type of ['seal', 'signature']) {
      await agent.post('/company-assets/replace').type('form').send({ _csrf: csrf, asset_type: type, name: 'Test' });
      expect((await agent.get('/company-assets')).text).toContain(guard.COMPANY_MESSAGE);
    }
  });

  test('screens hide what Admin cannot do', async () => {
    expect((await agent.get('/signatories')).text).toContain('Protected founder account — only the Managing Director or the Executive Director can change its signature or seal.');
    const assets = (await agent.get('/company-assets')).text;
    expect(assets.split('data-founder-locked').length - 1).toBe(2);
    expect(assets).toContain('used only when no signatory is set at all, and on documents made before signatories existed');
  });
});
