'use strict';

const fs = require('fs');
const path = require('path');

/**
 * Sheet a00 — one standard style for every page (owner "approve all and fix all bugs too", 5 Dec 2026), the CSS part:
 * a link written as a button looks like the button, every badge colour used in a view exists, legends keep the
 * case they are written in, link tabs look like the D-472 tabs, Related pages chips, How it works, empty state,
 * filter bar, pager and a long id in a heading wrapping on a phone. Port of PHP's AppStandardA00Test.php.
 */
describe('Sheet a00 — the app-wide standard (CSS)', () => {
  const css = fs.readFileSync(path.join(__dirname, '../../public/css/app.css'), 'utf8');
  const block = (text) => {
    const at = text.indexOf('/* ===== App-wide standard, sheet a00');
    expect(at).toBeGreaterThan(-1);
    return text.slice(at);
  };

  it('a link written as a button looks like the button', () => {
    expect(css).toContain('a.btn,a.btn-sm{display:inline-block;text-decoration:none;');
    expect(css).toContain('a.btn-sm:not(.btn-secondary):not(.btn-danger-outline):not(.btn-danger):not(.btn-success):not(.btn-warning):not(.btn-accent):not(.btn-primary):not(.btn-link){background:var(--navy);color:#fff;border:1px solid var(--navy);}');
    expect(css).toContain('a.btn-secondary,a.btn.btn-secondary,a.btn-sm.btn-secondary{background:var(--surface);color:var(--navy);border:1px solid var(--navy);text-decoration:none;}');
    expect(css).toContain('a.btn-danger-outline,a.btn.btn-danger-outline,a.btn-sm.btn-danger-outline{background:var(--surface);color:var(--danger);border:1px solid var(--danger);text-decoration:none;}');
    expect(css).toContain('a.btn-sm.btn-secondary.is-active,a.btn-sm.btn-secondary.active,a.btn-sm.btn-secondary[aria-current="true"],a.btn-sm.btn-secondary[aria-current="page"]{background:var(--navy);color:#fff;');
  });

  it('every badge colour used in a view is defined', () => {
    const used = new Set();
    const walk = (dir) => {
      for (const e of fs.readdirSync(dir, { withFileTypes: true })) {
        const p = path.join(dir, e.name);
        if (e.isDirectory()) walk(p);
        else if (p.endsWith('.njk')) for (const m of fs.readFileSync(p, 'utf8').matchAll(/(?<=[\s"'])badge-[a-z0-9]+(?:-[a-z0-9]+)*\b/g)) used.add(m[0]);
      }
    };
    walk(path.join(__dirname, '../../views'));
    expect(used.has('badge-pending')).toBe(true);
    for (const cls of used) expect([cls, new RegExp(`\\.${cls}(?![a-z0-9-])`).test(css)]).toEqual([cls, true]);
    for (const family of ['badge-success', 'badge-warning', 'badge-danger', 'badge-muted', 'badge-info']) expect(css).toMatch(new RegExp(`\\.${family}[,{]`));
    expect(css).toContain('.badge-warning,.badge-pending{background:#fff1db;color:#8a5a00;}');
  });

  it('legends keep the case they are written in', () => {
    expect(css).toContain('legend{padding:0 0.5rem;font-weight:700;color:var(--navy);}');
    expect(css).not.toMatch(/(^|\})legend\{[^}]*capitalize/m);
  });

  it('link tabs, Related pages, How it works and the list helpers', () => {
    const b = block(css);
    expect(b).toContain('.tabs-nav a.tab-btn{display:inline-flex;align-items:center;gap:.35rem;text-decoration:none;}');
    expect(b).toContain('.tabs-nav a.tab-btn[aria-selected="true"]{background:var(--navy);color:#fff;}');
    expect(b).toContain('.related-pages a{display:inline-flex;');
    expect(b).toMatch(/\.related-pages a\{[^}]*border-radius:999px;[^}]*color:var\(--navy\);[^}]*text-decoration:none;/);
    expect(b).toContain('details.how-it-works,details.settings-how{');
    expect(b).toContain('p.empty-state,td.empty-state');
    expect(b).toContain('.filter-bar input[type="search"],.filter-bar input[type="text"],.filter-row input[type="search"],.filter-row input[type="text"]{width:16rem;');
    expect(b).toContain('.pager{display:flex;');
    expect(b).toContain('h1{overflow-wrap:anywhere;}');
  });

  it('the block is the same in both stacks', () => {
    const php = path.join(__dirname, '../../../../PHP_MySQL_Version/public_html/assets/css/app.css');
    if (!fs.existsSync(php)) return;
    expect(block(css)).toBe(block(fs.readFileSync(php, 'utf8')));
  });
});
