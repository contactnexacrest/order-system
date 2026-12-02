const fs = require('fs'); const path = require('path'); const { chromium } = require('playwright');
const M = require('./mk.js'); const OUT = path.join(__dirname, 'out'); const FIN = path.join(__dirname, 'final'); fs.mkdirSync(FIN, { recursive: true });
const img = (f) => fs.existsSync(f) ? 'data:image/png;base64,' + fs.readFileSync(f).toString('base64') : null;
(async () => {
  const b = await chromium.launch(); const p = await b.newPage({ viewport: { width: 1800, height: 900 } });
  for (const m of M) {
    const bf = img(path.join(OUT, `${m.id}-before.png`)), af = img(path.join(OUT, `${m.id}-after.png`));
    const li = m.changes.map((c) => { const k = c.split(':')[0]; const cls = /^NEW/.test(k) ? 'n' : /^CHANGED/.test(k) ? 'c' : 'o'; return `<li class="${cls}">${c.replace(/^(NEW[^:]*|CHANGED):/, '<b>$1:</b>')}</li>`; }).join('');
    const html = `<html><head><style>body{font-family:Arial,sans-serif;margin:0;padding:22px;background:#FBF8F2;color:#1F2430}
      h1{margin:0;color:#013090;font-size:26px}.why{color:#8A8272;margin:4px 0 10px;font-size:15px}
      ul{margin:0 0 14px 18px;padding:0;font-size:15px}li{margin:3px 0}li.n b{color:#1B7F4B}li.c b{color:#A67623}
      .row{display:flex;gap:18px;align-items:flex-start}.col{flex:1;min-width:0}.col h2{font-size:18px;margin:0 0 6px;padding:6px 10px;border-radius:6px;color:#fff}
      .bf h2{background:#8A8272}.af h2{background:#013090}.col img{width:100%;border:1px solid #ddd;background:#fff}
      .none{border:2px dashed #ccc;border-radius:8px;padding:40px;text-align:center;color:#8A8272;font-size:16px;background:#fff}
      .key{font-size:13px;color:#8A8272;margin-top:10px}</style></head><body>
      <h1>${m.id} · ${m.title}</h1><div class="why">${m.why}</div><ul>${li}</ul>
      <div class="row"><div class="col bf"><h2>BEFORE (today)</h2>${bf ? `<img src="${bf}">` : '<div class="none">This page does not exist today.</div>'}</div>
      <div class="col af"><h2>AFTER (mockup)</h2><img src="${af}"></div></div>
      <div class="key">Green dashed box "NEW" = added · gold dashed box "CHANGED" = replaced (the old wording is under "Was:"). Demo data only (TEST records).</div></body></html>`;
    await p.setContent(html); await p.waitForTimeout(150);
    await p.screenshot({ path: path.join(FIN, `D442-D441-${m.id}.png`), fullPage: true });
    console.log(m.id);
  }
  await b.close();
})();
