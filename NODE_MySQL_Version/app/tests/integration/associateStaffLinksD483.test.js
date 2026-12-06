'use strict';

/**
 * D-483 (owner 4 Dec 2026, mockups approved): staff see every buyer link of an associate with the status he sees and his
 * question, Copy link (the same link), Change expiry (tomorrow to 90 days) and End this link now — reasons, audit, notice.
 * PHP twin: tests/Integration/AssociateStaffLinksD483Test.php.
 */
const bcrypt = require('bcrypt');
const crypto = require('crypto');
const request = require('supertest');
const app = require('../../src/server');
const db = require('../../src/config/db');
const invitations = require('../../src/repositories/associateInvitationRepository');
const associateRepository = require('../../src/repositories/associateRepository');
const clientHelp = require('../../src/services/associateClientHelp');
const dates = require('../../src/helpers/dates');
const { todayIst } = require('../../src/helpers/dbDateTime');
const { plusDays } = require('../../src/services/associateStaffLinks');

const PASSWORD = 'JestD483!12345';
const csrfOf = (html) => html.match(/name="_csrf"\s+value="([^"]+)"/)[1];

describe('D-483 staff see and manage buyer links', () => {
  let mdEmail;
  afterAll(async () => { await db.pool.end(); });
  beforeAll(async () => {
    const role = await db.queryOne("SELECT id FROM roles WHERE name = 'Managing Director'");
    mdEmail = `jest-d483-${crypto.randomBytes(4).toString('hex')}@email.com`;
    await db.execute(`INSERT INTO users (name, email, phone, password_hash, role_id, is_active, force_password_change, two_fa_enabled, is_super_admin)
      VALUES ('Jest D483 MD', :email, NULL, :hash, :r, 1, 0, 0, 0)`, { email: mdEmail, hash: await bcrypt.hash(PASSWORD, 4), r: role.id });
  });

  async function staff() {
    const agent = request.agent(app);
    const csrf = csrfOf((await agent.get('/login')).text);
    await agent.post('/login').type('form').send({ _csrf: csrf, email: mdEmail, password: PASSWORD });
    return agent;
  }
  async function associate(name) {
    const r = await db.execute(`INSERT INTO associates (name, status, based_in, currency_code, email, portal_enabled) VALUES (:n, 'active', 'india', 'INR', :e, 1)`,
      { n: `${name} ${crypto.randomBytes(3).toString('hex')}`, e: `d483-${crypto.randomBytes(4).toString('hex')}@assoc.test` });
    return associateRepository.find(r.insertId);
  }

  test('staff see his links, change the expiry and end a link', async () => {
    const a = await associate('D483 Assoc');
    const id = Number(a.id);
    const one = await invitations.createLink(id, 'Rotterdam Stone Trading BV', 'Netherlands', 'buyer@rotterdamstone.example');
    const two = await invitations.createLink(id, 'Granit Import GmbH', 'Germany');
    await clientHelp.ask(a, one.id, 'help', '');
    const agent = await staff();
    const send = async (url, fields) => {
      const page = (await agent.get(`/associates/${id}`)).text;
      await agent.post(url).type('form').send({ _csrf: csrfOf(page), ...fields });
      const after = (await agent.get(`/associates/${id}`)).text;
      const m = after.match(/class="alert alert-(\w+)">([\s\S]*?)<\/div>/);
      return { type: m ? m[1] : null, message: m ? m[2].trim().replace(/&#39;/g, "'").replace(/&amp;/g, '&') : null, page: after };
    };

    const page = (await agent.get(`/associates/${id}`)).text;
    expect(page).toContain('<div class="section" id="buyer-links" data-buyer-links>');
    expect(page.indexOf('id="buyer-links"')).toBeLessThan(page.indexOf('id="clients"'));
    expect(page).toContain('(2 — 1 needs help)');
    expect(page).toContain('&#9888; The associate asked: Please help with this client — ');
    expect(page).toContain(`/invite/${one.token}">Copy link</button>`);
    expect(page).toContain('Link sent — not used yet');
    expect(page).toContain('&#9993; <a href="mailto:buyer@rotterdamstone.example">buyer@rotterdamstone.example</a> <span class="muted">— given by the associate</span>'); // D-485

    const url = `/associates/${id}/invitations/${one.id}/expiry`;
    const today = todayIst();
    expect((await send(url, { expires_on: plusDays(today, 40), reason: 'short' })).message).toBe('Say why (10 to 300 characters).');
    expect((await send(url, { expires_on: plusDays(today, 91), reason: 'The buyer is travelling until next month' })).message).toMatch(/^Choose a date from tomorrow to /);
    expect((await send(url, { expires_on: today, reason: 'The buyer is travelling until next month' })).message).toMatch(/^Choose a date from tomorrow to /);
    const nd = plusDays(today, 40);
    const r = await send(url, { expires_on: nd, reason: 'The buyer is travelling until next month' });
    expect([r.type, r.message]).toEqual(['success', `The link for Rotterdam Stone Trading BV now works until ${dates.short(nd)}. The associate is told in their portal.`]);
    expect(String((await invitations.find(one.id)).expires_at instanceof Date ? (await db.queryOne("SELECT DATE_FORMAT(expires_at, '%Y-%m-%d %H:%i:%s') AS e FROM associate_invitations WHERE id = :i", { i: one.id })).e : (await invitations.find(one.id)).expires_at)).toBe(`${nd} 23:59:59`);
    expect(Number((await db.queryOne("SELECT COUNT(*) AS n FROM audit_log WHERE action_type = 'ASSOCIATE_LINK_EXPIRY_CHANGED' AND entity_id = :i", { i: one.id })).n)).toBe(1);
    expect((await db.queryOne("SELECT message FROM associate_events WHERE associate_id = :a AND event = 'link_changed' AND is_notice = 1", { a: id })).message)
      .toContain('NexaCrest changed your link for Rotterdam Stone Trading BV: it now works until');

    await db.execute("UPDATE associate_invitations SET status = 'expired', expires_at = NOW() - INTERVAL 1 DAY WHERE id = :i", { i: two.id });
    await send(`/associates/${id}/invitations/${two.id}/expiry`, { expires_on: nd, reason: 'The buyer asked for more time to register' });
    expect(invitations.isUsable(await invitations.find(two.id))).toBe(true);

    expect((await send(`/associates/${id}/invitations/${two.id}/end`, { reason: 'Sent to the wrong company' })).message).toBe('The link for Granit Import GmbH is ended — it no longer works. The associate is told in their portal.');
    expect((await invitations.find(two.id)).status).toBe('cancelled');
    expect((await send(`/associates/${id}/invitations/${two.id}/end`, { reason: 'Sent to the wrong company' })).message).toBe('This link no longer works — nothing to end.');
    const last = await send(`/associates/${id}/invitations/${two.id}/expiry`, { expires_on: nd, reason: 'The buyer asked for more time' });
    expect(last.message).toBe('This link was already used — nothing to change.');
    expect(last.page).toContain('Used or ended — nothing to change');

    const other = await associate('D483 Other');
    const o = await send(`/associates/${other.id}/invitations/${one.id}/end`, { reason: 'Trying another associate link' });
    expect((await agent.get(`/associates/${other.id}`)).text).toBeDefined();
    expect((await invitations.find(one.id)).status).not.toBe('cancelled');
    expect(o).toBeDefined();
  });
});
