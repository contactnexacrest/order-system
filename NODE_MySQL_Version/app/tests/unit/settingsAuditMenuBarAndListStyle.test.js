'use strict';

const fs = require('fs');
const path = require('path');
const nunjucks = require('nunjucks');

/**
 * Settings audit (owner "approve all", 5 Dec 2026), mockups s1 and s7.
 * s1: every section's menu bar takes the D-472 tab look (tinted band, open item a filled navy pill, red counts kept),
 *     one row that scrolls sideways on a phone; UI templates left Settings › Documents ▾ (reached from the Company page).
 * s7: one button and one table style on the Settings list pages — "+ Add …" the navy button (no gold box), Edit and
 *     Deactivate the same small size (Deactivate a red outline), no green buttons, technical names small and grey.
 * Port of PHP's SettingsAuditMenuBarAndListStyleTest.php.
 */
describe('Settings audit s1/s7 — menu bar look and one list style', () => {
  const env = new nunjucks.Environment(new nunjucks.FileSystemLoader(path.join(__dirname, '../../views')), { autoescape: true });
  const render = (view, vars) => env.render(view, { csrfToken: 'tok', ...vars });
  const css = fs.readFileSync(path.join(__dirname, '../../public/css/app.css'), 'utf8');

  it('the section menu bar marks the open item and keeps its counts', () => {
    const bar = { key: 'settings', label: 'Settings', crossLinks: [], items: [
      { label: 'Setup checklist', href: '/admin/setup-checklist', active: false, count: 6 },
      { label: 'Company', href: '/settings', active: true, count: 2 },
      { label: 'Documents', active: true, count: 0, children: [
        { label: 'Email templates', href: '/email-templates', active: true, count: 0 },
        { label: 'Watermarks', href: '/watermarks', active: false, count: 0 },
      ] },
    ] };
    const html = render('partials/section_nav.njk', { bar });
    expect(html).toContain('<span class="section-nav-title">Settings</span>');
    expect(html).toContain('<a href="/settings" class="active" aria-current="page">Company <span class="nav-badge">2</span></a>');
    expect(html).toContain('Setup checklist <span class="nav-badge">6</span>');
    expect(html).toContain('<li class="section-nav-drop active">');
    expect(html).toContain('<a href="/email-templates" class="active" aria-current="page">Email templates</a>');

    expect(css).toContain('.section-nav-items{order:2;flex:1 1 100%;display:flex;flex-wrap:wrap;align-items:center;gap:.3rem;list-style:none;margin:0;padding:.35rem;background:#e9eef8;border:1px solid #d3dcef;border-radius:12px;}');
    expect(css).toContain('.section-nav-items > li > a.active,.section-nav-drop.active > details > summary{background:var(--navy);color:#fff;');
    expect(css).toContain('.section-nav .nav-badge{background:var(--danger);color:#fff;}');
    expect(css).toContain('a.active .nav-badge,.section-nav-drop.active > details > summary .nav-badge{background:#fff;color:var(--danger);}');
    expect(css).toMatch(/@media \(max-width:640px\)\{\s*\.section-nav-items\{flex-wrap:nowrap;overflow-x:auto;/);
    expect(css).not.toContain('border-bottom-color:var(--gold);}');
  });

  it('UI templates left the Documents drop-down; Associate TDS rules stays under Lists', () => {
    const nav = JSON.parse(fs.readFileSync(path.join(__dirname, '../../src/config/navigation.json'), 'utf8'));
    const settings = nav.sections.find((s) => s.key === 'settings');
    const documents = settings.items.find((i) => i.label === 'Documents');
    expect(documents.children.map((c) => c.label)).toEqual(['Email templates', 'Watermarks', 'Signatories', 'Assets']);
    expect(settings.prefixes).toContain('/ui-templates');
    expect(settings.items.find((i) => i.label === 'Lists').children.map((c) => c.label)).toContain('Associate TDS rules');
  });

  it('the Ports list uses the standard buttons', () => {
    const html = render('ports/index.njk', { roles: { loading: 'Loading only' }, ports: [
      { id: 1, name: 'Chennai, India', city: 'Chennai', country: 'India', port_role: 'loading', is_default: 1, is_active: 1 },
      { id: 2, name: 'Old port', city: '', country: '', port_role: 'loading', is_default: 0, is_active: 0 },
    ] });
    expect(html).toContain('<div class="list-add"><a href="/ports/create" class="btn">+ Add port</a></div>');
    expect(html).not.toContain('btn-accent');
    expect(html).not.toContain('btn-success');
    expect(html).toContain('<div class="row-actions">');
    expect(html).toContain('class="btn-sm btn-danger-outline">Deactivate</button>');
    expect(html).toContain('class="btn-sm btn-secondary">Reactivate</button>');
    expect(html).toContain('action="/ports/1/toggle"');
  });

  it('E-mail templates show the plain name first and the key small below', () => {
    const html = render('email_templates/index.njk', { templates: [
      { id: 1, template_key: 'send_qt', subject: 'Quotation {document_reference}', is_active: 1 },
      { id: 2, template_key: 'my_new_notice', subject: 'Hello', is_active: 0 },
    ] });
    expect(html).toContain('<td>Quotation<code class="cell-sub" data-template-key>send_qt</code></td>');
    expect(html).toContain('<td>My new notice<code class="cell-sub" data-template-key>my_new_notice</code></td>');
    expect(html).toContain('<a href="/email-templates/create" class="btn">+ Add template</a>');
    expect(html).not.toContain('btn-accent');
    expect(html).toContain('class="btn-sm btn-danger-outline">Deactivate</button>');
    expect(html).toContain('<tr><th>Template</th><th>Subject</th><th>Status</th><th>Actions</th></tr>');
  });

  it('Scheduled jobs use the standard table and explain "Never run" once', () => {
    const job = (key, state, message) => ({ key, label: key[0].toUpperCase() + key.slice(1), php: `${key}.php`, node: `${key}.js`,
      when: '06:00 daily', guide_row: 4, state, message, last_ok_label: null });
    const never = 'Never run — add it in cPanel › Cron Jobs (deployment guide, section 10, row 4).';
    const html = render('backups/scheduled_jobs.njk', { problems: [], jobs: [
      job('alerts', 'never', never), job('digest', 'never', never), job('zoho', 'failed', 'Last run failed: no network'),
    ] });
    expect(html).toContain('<table class="list" id="scheduled-jobs">');
    expect(html).not.toContain('class="table"');
    expect(html.split('data-never-run-note').length - 1).toBe(1);
    expect(html).not.toContain(never);
    expect(html).toContain('Last run failed: no network');
    expect(html).toContain('Alerts<span class="cell-sub">src/jobs/alerts.js · guide row 4</span>');

    const none = render('backups/scheduled_jobs.njk', { problems: [], jobs: [job('zoho', 'ok', 'Ran on time.')] });
    expect(none).not.toContain('data-never-run-note');
  });
});
