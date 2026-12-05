'use strict';

const fs = require('fs');
const path = require('path');
const sopText = require('../../src/helpers/sopText');
const auditWords = require('../../src/helpers/auditWords');
const referenceContent = require('../../src/helpers/referenceContent');

/**
 * Port of ReportsHelpRedesignTest.php. App redesign (owner "approve all and fix all bugs too", 5 Dec 2026,
 * mockups a09 / a10) — Reports, Audit log, Sales targets and Help & SOP. The SOP files keep their decision numbers;
 * the page staff read leaves them out. Same samples, same expected text as the PHP test.
 */
const SOP_SAMPLES = {
  'Approvals are kept (owner decision D-266, 7 Nov 2026) for the MD.': 'Approvals are kept for the MD.',
  'Two rules (D-280 / D-281) apply.': 'Two rules apply.',
  'The page (D-245) shows it.': 'The page shows it.',
  '## Price check — D-361': '## Price check',
  '## D-266: Who sees which chapter': '## Who sees which chapter',
  'Bank reference (SWIFT / UTR; rule D-212) is required.': 'Bank reference (SWIFT / UTR) is required.',
  'Set the base (₹, set on **Configure** — D-361).': 'Set the base (₹, set on **Configure**).',
  'A note (rule D-212, owner decision 13 Nov 2026).': 'A note.',
  'Pricing (D-382 – D-385, D-389) works.': 'Pricing works.',
  'Shown (since 12 Nov 2026, D-338) to all.': 'Shown to all.',
  'Merchant trade (D-257 Phase 4).': 'Merchant trade.',
  'also per supplier since D-381, Edit price': 'also per supplier, Edit price',
  '**Since D-471** two tabs:': 'Two tabs:',
  'On an order (every order created\n   since 12 Nov 2026, D-339) the PL': 'On an order (every order created) the PL',
  'enter the code only once\n(D-507), so colleagues': 'enter the code only once, so colleagues',
  'Nothing to change (see page 3).': 'Nothing to change (see page 3).',
  'Form RFD-01 and ORD-14 stay.': 'Form RFD-01 and ORD-14 stay.',
  '```\nkeep D-123 (D-9)\n```': '```\nkeep D-123 (D-9)\n```',
  '- item (owner decision D-1, 2 Nov 2026)\n   indented line stays': '- item\n   indented line stays',
  'Use `manage_orders` and `unknown_key` here.': 'Use Manage orders and `unknown_key` here.',
};

describe('App redesign 5 Dec 2026 — Reports, Audit log, Sales targets, Help & SOP', () => {
  it('the SOP text leaves out decision references cleanly', () => {
    for (const [input, out] of Object.entries(SOP_SAMPLES)) {
      expect([input, sopText.cleanMarkdown(input, { manage_orders: 'Manage orders' })]).toEqual([input, out]);
    }
  });

  it('every shipped chapter reads without decision numbers, and the files keep them', () => {
    const dir = path.join(__dirname, '../../../docs/SOP');
    const files = fs.readdirSync(dir).filter((f) => f.endsWith('.md'));
    expect(files.length).toBeGreaterThan(0);
    const odd = /\(\s*\)|\(\s*[,;]|,\s*,|\*\*\s*\*\*/g;
    let before = 0;
    for (const f of files) {
      const raw = fs.readFileSync(path.join(dir, f), 'utf8');
      before += (raw.match(/\bD-\d+/g) || []).length;
      const clean = sopText.cleanMarkdown(raw);
      expect([f, /\bD-\d+/.test(clean)]).toEqual([f, false]);
      expect((clean.match(odd) || []).length).toBeLessThanOrEqual((raw.match(odd) || []).length);
    }
    expect(before).toBeGreaterThan(100);
  });

  it('chapter names are numbered one way', () => {
    expect(sopText.chapterLabel('01-stage1-enquiry-quotation', 'Stage 1 — Enquiry & Quotation')).toBe('Stage 1 · Enquiry & Quotation');
    expect(sopText.chapterLabel('21-departments', '21 — Departments, "Log in as" and who sees what')).toBe('Departments, "Log in as" and who sees what');
    expect(sopText.chapterLabel('33-sales-targets', '33. Sales targets (MD / ED)')).toBe('Sales targets (MD / ED)');
    expect(sopText.chapterLabel('ca-04-expenses', 'CA / Accounting — Expenses')).toBe('Expenses');
    expect(sopText.chapterLabel('ca-09-gst-refunds', 'CA-09 — GST refunds under LUT')).toBe('GST refunds under LUT');
    expect(['00-introduction', '05-stage5-supplier-po', '27-pricing', 'ca-01-overview'].map(sopText.group)).toEqual(['start', 'stages', 'modules', 'ca']);
  });

  it('headings get ids and the chapter gets On this page', () => {
    const r = sopText.withHeadingIds('<h1>Ch</h1><h2>What it is for</h2><p>x</p><h3>Detail &amp; more</h3><h2>What it is for</h2><h2>Finding your way around</h2>');
    expect(r.html).toContain('<h2 id="what-it-is-for">');
    expect(r.html).toContain('<h2 id="what-it-is-for-1">');
    expect(r.html).toContain('<h3 id="detail--more">');
    expect(r.toc).toEqual([{ id: 'what-it-is-for', text: 'What it is for' }, { id: 'what-it-is-for-1', text: 'What it is for' }, { id: 'finding-your-way-around', text: 'Finding your way around' }]);
  });

  it('the SOP index leaves out the old Menu paths note', () => {
    const md = "# Title\n\nIntro\n\n## Modules\n\n> **Menu paths (11 Nov 2026).** The app's left menu has 13 entries\n> more\n\n- [Amendments](./10-amendments.md)\n";
    const out = sopText.indexMarkdown(md);
    expect(out).not.toContain('# Title');
    expect(out).not.toContain('Menu paths');
    expect(out).toContain('- [Amendments]');
    expect(sopText.listTables('<table><tr></tr></table>')).toBe('<table class="list"><tr></tr></table>');
  });

  it('audit fields and records in words', () => {
    expect(auditWords.field('acting_as')).toBe('Acting as');
    expect(auditWords.field('manage_pricing|view_price_buildup', { manage_pricing: 'Manage pricing', view_price_buildup: 'View price build-up' })).toBe('Manage pricing or View price build-up');
    expect(auditWords.field('report:sales_targets')).toBe('Report: sales targets');
    expect(auditWords.field('pricing_fx_rate_at_qt')).toBe('Pricing FX rate at QT');
    expect(auditWords.field(null)).toBe('');
    expect(auditWords.on('users', 7, { 'users:7': 'Export Executive' })).toBe('Export Executive (user)');
    expect(auditWords.on('user_department_memberships', 1, {})).toBe('Department membership #1');
    expect(auditWords.on('orders', 3, { 'orders:3': 'NC/SC/ORD/26/0001' })).toBe('NC/SC/ORD/26/0001 (order)');
  });

  it('a reference document does not repeat its title', () => {
    const html = referenceContent.toHtml('# Cross-Verification Checklist 1 of 4\nUse this checklist.');
    expect(referenceContent.withoutRepeatedTitle(html, 'Cross-verification  checklist 1 of 4')).toBe('<p>Use this checklist.</p>');
    expect(referenceContent.withoutRepeatedTitle(html, 'Another title')).toBe(html);
  });

  it('the report and help views follow the standard', () => {
    const views = path.join(__dirname, '../../views');
    const list = (d) => fs.readdirSync(path.join(views, d)).filter((f) => f.endsWith('.njk')).map((f) => path.join(views, d, f));
    const files = [...list('reports'), ...list('sales_targets'), ...list('audit_log'), ...list('sop'), ...list('reference_docs'), path.join(views, 'gallery/index.njk'), path.join(views, 'coordination/cockpit.njk')];
    for (const f of files) {
      const text = fs.readFileSync(f, 'utf8').replace(/{#[\s\S]*?#}/g, '');
      expect([f, /\(D-\d+\)/.test(text)]).toEqual([f, false]);
      expect([f, text.includes('Back to Reports')]).toEqual([f, false]);
      expect([f, /btn-accent|btn-success|"btn-sm btn-danger"/.test(text)]).toEqual([f, false]);
    }
    expect(fs.readFileSync(path.join(views, 'gallery/index.njk'), 'utf8')).not.toContain('docs/gallery');
  });
});
