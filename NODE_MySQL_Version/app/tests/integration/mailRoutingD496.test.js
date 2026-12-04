'use strict';

// Owner decision D-496 (4 Dec 2026): every buyer / supplier e-mail goes FROM its department's mailbox, with Reply-To
// that mailbox and a copy only to it — chosen automatically; never the company copy list. PHP twin: MailRoutingD496Test.php.
const settings = require('../../src/repositories/companySettingsRepository');
const mr = require('../../src/services/mailRouting');

const BOXES = { sales: 'sales@email.com', accounts: 'accounts@email.com', purchase: 'purchase@email.com', logistics: 'logistics@email.com' };

describe('D-496: e-mails by department', () => {
  afterEach(async () => { for (const d of Object.keys(BOXES)) await settings.set(`mailbox_${d}`, ''); });

  test('each e-mail finds its department', () => {
    expect(mr.department('buyer_documents', 'QT')).toBe('sales');
    expect(mr.department('buyer_documents', 'PI')).toBe('sales');
    expect(mr.department('buyer_documents', 'CI')).toBe('accounts');
    expect(mr.department('buyer_documents', 'FDN')).toBe('accounts');
    expect(mr.department('buyer_followups', null, 'payment_followup')).toBe('accounts');
    expect(mr.department('buyer_followups', null, 'bl_copy_sent')).toBe('logistics');
    expect(mr.department('supplier_links')).toBe('purchase');
    expect(mr.department('buyer_links')).toBe('sales');
    expect(mr.department('staff_approvals')).toBeNull();
    expect(mr.department('login_code')).toBeNull();
    expect(mr.department('buyer_documents', 'NEWTYPE')).toBeNull();
  });

  test('From, Reply-To and copy come from the mailbox', async () => {
    expect(await mr.route('buyer_documents', 'CI', null, 'buyer@example.com')).toEqual({ department: 'accounts', from: null, reply_to: null, cc: [] });
    for (const [d, box] of Object.entries(BOXES)) await settings.set(`mailbox_${d}`, box);
    expect(await mr.route('buyer_documents', 'CI', null, 'buyer@example.com')).toEqual({ department: 'accounts', from: 'accounts@email.com', reply_to: 'accounts@email.com', cc: ['accounts@email.com'] });
    expect((await mr.route('buyer_documents', 'OC', null, 'buyer@example.com')).from).toBe('sales@email.com');
    expect((await mr.route('supplier_links', null, null, 'supplier@example.com')).reply_to).toBe('purchase@email.com');
    expect((await mr.route('buyer_followups', null, 'shipment_readiness', 'buyer@example.com')).from).toBe('logistics@email.com');
    expect((await mr.route('buyer_documents', 'QT', null, 'sales@email.com')).cc).toEqual([]);
    expect((await mr.route('staff_approvals', null, null, 'md@email.com')).department).toBeNull();
    await settings.set('mailbox_sales', 'not an e-mail');
    expect((await mr.route('buyer_documents', 'QT', null, 'buyer@example.com')).from).toBeNull();
  });
});
