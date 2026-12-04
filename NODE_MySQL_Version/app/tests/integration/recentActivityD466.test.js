'use strict';

const bcrypt = require('bcrypt');
const crypto = require('crypto');
const request = require('supertest');
const app = require('../../src/server');
const db = require('../../src/config/db');
const auditLogRepository = require('../../src/repositories/auditLogRepository');
const auditWords = require('../../src/helpers/auditWords');
const { activityShown } = require('../../src/controllers/dashboardController');

/**
 * Port of RecentActivityD466Test.php. D-466 (owner 4 Dec 2026): Recent Activity shows only the person's own
 * actions (Admin, MD, ED — the audit-log permission — keep everyone's), 10 at first with "Show more" (+10, up
 * to 100); the Audit Log shows 25 per page with "Page X of Y", one search box (name, action, order reference,
 * client name — never the old / new values) and a person picker by name.
 */
describe('D-466 Recent Activity and Audit Log', () => {
  const PASSWORD = 'JestD466Activity!1';
  const csrfOf = (html) => html.match(/name="_csrf"\s+value="([^"]+)"/)[1];

  afterAll(async () => {
    await db.pool.end();
  });

  async function createUser(roleName, name = 'Jest Test User') {
    const role = await db.queryOne('SELECT id FROM roles WHERE name = :n', { n: roleName });
    const email = `jest-d466-${crypto.randomBytes(4).toString('hex')}@nexacrest.test`;
    const id = (await db.execute(
      `INSERT INTO users (name, email, phone, password_hash, role_id, is_active, force_password_change, two_fa_enabled)
       VALUES (:name, :email, NULL, :hash, :role_id, 1, 0, 0)`,
      { name, email, hash: await bcrypt.hash(PASSWORD, 4), role_id: role.id }
    )).insertId;
    return { id, email };
  }

  async function signIn(user) {
    const agent = request.agent(app);
    const csrf = csrfOf((await agent.get('/login')).text);
    await agent.post('/login').type('form').send({ _csrf: csrf, email: user.email, password: PASSWORD });
    return agent;
  }

  it('shows 10 entries at first, 10 more each time, up to 100', () => {
    expect([undefined, 5, 25, 1000, 'abc'].map(activityShown)).toEqual([10, 10, 30, 100, 10]);
  });

  it('shows only your own actions, 10 at first, then Show more', async () => {
    const tag = crypto.randomBytes(3).toString('hex').toUpperCase();
    const exec = await createUser('Export Executive');
    const other = await createUser('Export Executive');
    const agent = await signIn(exec); // signing in is logged too, so the 12 entries come after it
    for (let i = 1; i <= 12; i += 1) {
      await auditLogRepository.log(exec.id, `T${tag}_MINE_${String(i).padStart(2, '0')}`, 'users', exec.id);
    }
    await auditLogRepository.log(other.id, `T${tag}_SOMEONE_ELSE`, 'users', other.id);

    let html = (await agent.get('/')).text;
    expect(html).toContain('Your own latest actions, newest first.');
    expect(html).not.toContain(auditWords.action(`T${tag}_SOMEONE_ELSE`));
    expect(html).toContain(auditWords.action(`T${tag}_MINE_12`)); // the newest
    expect(html).toContain(auditWords.action(`T${tag}_MINE_03`)); // the 10th newest
    expect(html).not.toContain(auditWords.action(`T${tag}_MINE_02`)); // only 10 at first
    expect(html).toContain('href="/?activity=20#recent-activity" data-activity-more>Show more</a>');

    html = (await agent.get('/?activity=20')).text;
    expect(html).toContain(auditWords.action(`T${tag}_MINE_01`)); // Show more adds 10
    expect(html).not.toContain('data-activity-more'); // nothing more to show

    html = (await (await signIn(await createUser('Admin'))).get('/?activity=100')).text; // 100: other test files may log meanwhile
    expect(html).toContain('The latest actions by everyone, newest first.');
    expect(html).toContain(auditWords.action(`T${tag}_SOMEONE_ELSE`)); // Admin keeps everyone
  });

  it('pages the Audit Log by 25, searches with one box and picks a person by name', async () => {
    const tag = crypto.randomBytes(3).toString('hex').toUpperCase();
    const person = await createUser('Export Executive', `Audit Person ${tag}`);
    for (let i = 1; i <= 30; i += 1) {
      await auditLogRepository.log(person.id, `T${tag}_PAGED`, 'users', person.id, 'note', null, `VALUE${tag}`);
    }
    const agent = await signIn(await createUser('Admin'));
    const page = async (query) => (await agent.get('/audit-log').query(query)).text;
    const count = (html) => html.split(`title="T${tag}_PAGED"`).length - 1;

    let html = await page({ action_type: `T${tag}_PAGED` });
    expect(html).toContain('30 entries · page 1 of 2');
    expect(count(html)).toBe(25); // 25 per page
    expect(html).toContain('Page 1 of 2');
    expect(html).toContain(`<option value="${person.id}" >Audit Person ${tag}</option>`); // person picker by name

    html = await page({ action_type: `T${tag}_PAGED`, page: '2' });
    expect(count(html)).toBe(5);

    // One search box: the person's name, or the action typed as words.
    expect(await page({ q: `Audit Person ${tag}` })).toContain('30 entries');
    expect(await page({ q: `t${tag} paged`.toLowerCase() })).toContain('30 entries');
    // Never the old / new values (D-229: no way to find an amount someone may not see).
    expect(await page({ q: `VALUE${tag}` })).toContain('0 entries');
  });
});
