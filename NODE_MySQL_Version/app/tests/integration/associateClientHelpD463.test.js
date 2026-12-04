'use strict';

/**
 * Owner decision D-463 (4 Dec 2026): an associate is never stuck watching his client in a list — he sees what is happening
 * and can resend the confirmation e-mail, correct the buyer's e-mail, send a new link and ask NexaCrest.
 * PHP twin: AssociateClientHelpD463Test.php.
 */
const crypto = require('crypto');
const db = require('../../src/config/db');
const associateRepository = require('../../src/repositories/associateRepository');
const associateInvitationRepository = require('../../src/repositories/associateInvitationRepository');
const associateCodeService = require('../../src/services/associateCodeService');
const associateIntakeService = require('../../src/services/associateIntakeService');
const help = require('../../src/services/associateClientHelp');

describe('D-463 the associate acts on a stuck client', () => {
  afterAll(async () => {
    await db.pool.end();
  });

  async function associate() {
    const id = await associateRepository.create({ name: `D463 Help ${crypto.randomBytes(3).toString('hex')}`, based_in: 'abroad', currency_code: 'USD',
      email: `d463h-${crypto.randomBytes(4).toString('hex')}@assoc.test`, status: 'active' }, null);
    await associateCodeService.issue(id, `H${crypto.randomBytes(3).toString('hex').toUpperCase()}`);
    return associateRepository.find(id);
  }

  async function request(a, company) {
    const sid = (await db.execute(`INSERT INTO client_intake_submissions (company_legal_name, billing_address, contact_person, email, country_of_destination, status, submitted_at)
      VALUES (:c, '1 Harbour Road', 'Purchase Head', :e, 'Netherlands', 'pending', NOW())`, { c: company, e: `buyer@${crypto.randomBytes(4).toString('hex')}.example` })).insertId;
    await associateIntakeService.attach(sid, a, null, company, 'Netherlands', 'buyer@old.example', true, null, String(a.personal_code));
    const s = await associateIntakeService.submission(sid);
    return [await associateInvitationRepository.find(Number(s.associate_invitation_id)), s];
  }

  test('he sees what is happening and can resend the confirmation', async () => {
    const a = await associate();
    const [inv, s] = await request(a, `Help Buyer BV ${crypto.randomBytes(2).toString('hex')}`);
    const st = await help.state(inv);
    expect(st.label).toBe('Request received — NexaCrest is preparing the quotation');
    expect(st.actions).toEqual(['resend', 'email', 'ask']);
    let [ok, msg] = await help.resendConfirmation(a, inv.id);
    expect(ok).toBe(false);
    expect(msg).toContain('less than 10 minutes ago');
    await db.execute('UPDATE client_intake_submissions SET confirm_sent_at = DATE_SUB(NOW(), INTERVAL 11 MINUTE) WHERE id = :id', { id: s.id });
    [ok, msg] = await help.resendConfirmation(a, inv.id);
    expect(ok).toBe(true);
    expect(Number((await associateIntakeService.submission(Number(s.id))).confirm_sent_count)).toBe(2);
    expect((await help.resendConfirmation(await associate(), inv.id))[0]).toBe(false); // another associate cannot act on it
    await db.execute('UPDATE client_intake_submissions SET email_verified_at = NOW() WHERE id = :id', { id: s.id });
    expect((await help.state(inv)).actions).toEqual(['ask']);
  });

  test('he corrects the buyer e-mail and staff then check the buyer', async () => {
    const a = await associate();
    const [inv, s] = await request(a, `Mail Buyer BV ${crypto.randomBytes(2).toString('hex')}`);
    expect((await help.correctBuyerEmail(a, inv.id, 'not-an-email'))[0]).toBe(false);
    expect((await help.correctBuyerEmail(a, inv.id, 'Purchase@Right-Buyer.example'))[0]).toBe(true);
    const row = await associateIntakeService.submission(Number(s.id));
    expect([row.email, Number(row.email_changed_by_associate)]).toEqual(['purchase@right-buyer.example', 1]);
    expect(associateIntakeService.needsStaffCheck(row)).toBe(true);
    expect((await associateIntakeService.reviewInfo(row)).flags).toContain("The associate changed the buyer's e-mail — confirm the buyer yourself before accepting.");
    const audit = await db.queryOne("SELECT new_value FROM audit_log WHERE action_type = 'ASSOCIATE_CHANGED_BUYER_EMAIL' AND entity_id = :id", { id: s.id });
    expect(audit.new_value).toBe('purchase@right-buyer.example');
  });

  test('he asks NexaCrest and gets a new link for an expired one', async () => {
    const a = await associate();
    const [inv] = await request(a, `Ask Buyer BV ${crypto.randomBytes(2).toString('hex')}`);
    expect((await help.ask(a, inv.id, 'nonsense', ''))[0]).toBe(false);
    for (let n = 1; n <= 3; n += 1) expect((await help.ask(a, inv.id, 'remind', 'The buyer is waiting for the price'))[0]).toBe(true);
    expect((await help.ask(a, inv.id, 'help', ''))[1]).toContain('already asked about this client 3 times today');
    const m = await db.queryOne('SELECT body FROM associate_messages WHERE associate_id = :a ORDER BY id DESC LIMIT 1', { a: a.id });
    expect(m.body).toContain('Please remind — no reply yet. The buyer is waiting for the price');

    const link = await associateInvitationRepository.createLink(Number(a.id), 'Expired Buyer GmbH', 'Germany');
    expect((await help.newLink(a, link.id))[0]).toBe(false); // a usable link needs no new one
    await db.execute("UPDATE associate_invitations SET status = 'expired', expires_at = DATE_SUB(NOW(), INTERVAL 1 DAY) WHERE id = :id", { id: link.id });
    expect((await help.state(await associateInvitationRepository.find(Number(link.id)))).label).toBe('Link expired — not used');
    const [ok, , url] = await help.newLink(a, link.id);
    expect(ok).toBe(true);
    expect(url).toContain('/invite/');
    expect((await associateInvitationRepository.forAssociate(Number(a.id)))[0].company_name).toBe('Expired Buyer GmbH');
  });
});
