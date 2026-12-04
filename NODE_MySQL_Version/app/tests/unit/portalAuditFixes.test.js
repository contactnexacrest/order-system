'use strict';

const fs = require('fs');
const path = require('path');
const auditWords = require('../../src/helpers/auditWords');

/** Port of PortalAuditFixesTest.php — audit 4 Dec 2026 (D-465): the small fixes found in the portal / staff audit. */
describe('Portal audit fixes (D-465)', () => {
  const root = path.join(__dirname, '../../../..');
  const read = (p) => fs.readFileSync(path.join(root, p), 'utf8');

  it('shows Recent Activity in plain words', () => {
    expect(auditWords.action('LOGIN_SUCCESS_2FA')).toBe('Signed in');
    expect(auditWords.action('DEPARTMENT_SELECTED')).toBe('Chose a department');
    expect(auditWords.action('ASSOCIATE_PAYMENT_ADVICE_REVISED')).toBe('Associate payment advice revised');
    expect(auditWords.entity('clients', 1)).toBe('Client #1');
    expect(auditWords.entity('user_department_memberships', '3')).toBe('Department membership #3');
    expect(auditWords.entity('associate_registrations', 2)).toBe('Associate registration #2');
    expect(auditWords.entity('address', null)).toBe('Address');
    expect(auditWords.entity(null, null)).toBe('—');
    expect(auditWords.when('2026-12-04 10:20:16')).toBe('04 Dec 2026, 10:20');
    const view = read('NODE_MySQL_Version/app/views/dashboard/index.njk');
    expect(view).toContain('<th>When</th><th>Who</th><th>What</th><th>On</th>');
    expect(view).toContain('| auditAction');
  });

  it('uses clear wording in the associate portal', () => {
    const orders = read('NODE_MySQL_Version/app/views/associate_portal/orders.njk');
    expect(orders).toContain('Earned — to be paid on the date shown');
    expect(orders).not.toContain('[date]');
    const statement = read('NODE_MySQL_Version/app/views/associate_portal/_statement.njk');
    expect(statement).toContain('In our payment of {{ c.payout_run_on | shortDate }} (due from {{ c.due_on | shortDate }})');
    expect(statement).not.toContain(', paid on ');
    expect(read('NODE_MySQL_Version/app/views/associate_portal/profile.njk')).toContain('Not signed yet');
    expect(read('NODE_MySQL_Version/app/views/associate_portal/order.njk')).toContain('No notices about this order yet.');
  });

  it('never answers a portal download with bare text', () => {
    const c = read('NODE_MySQL_Version/app/src/controllers/associatePortalController.js');
    for (const m of ['Payment advice not found.', 'Document not found.', 'No signed agreement is on file yet.', 'No agreement has been sent to you yet.']) {
      expect(c).toContain(`await notFoundPage(req, res, '${m}')`);
      expect(c).not.toContain(`notFound(res, '${m}')`);
    }
  });

  it('keeps labels whole and styles search boxes', () => {
    for (const css of ['PHP_MySQL_Version/public_html/assets/css/app.css', 'NODE_MySQL_Version/app/public/css/app.css']) {
      const s = read(css);
      expect(s).toContain('table.kv th { overflow-wrap: normal; white-space: nowrap;');
      expect(s).toContain('input[type=search]{padding:0.55rem 0.75rem;');
    }
  });
});
