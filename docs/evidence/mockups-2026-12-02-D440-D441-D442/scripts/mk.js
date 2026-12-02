// Before/after mockups for D-440, D-442 and D-441 (as amended 2 Dec 2026).
// Each mockup: the real page region before, the same region after (new parts green "NEW", changed parts gold "CHANGED" with "Was: …").
const fs = require('fs');
const path = require('path');
const demo = require('/home/user/order-system/tutorials/lib/demo.js');
const { chromium } = require('playwright');
const OUT = path.join(__dirname, 'out');
fs.mkdirSync(OUT, { recursive: true });

const HELPERS = `
window.MK = {
  css() {
    if (document.getElementById('mkcss')) return;
    const s = document.createElement('style'); s.id = 'mkcss';
    s.textContent = '.mk-new{outline:3px dashed #1B7F4B;background:#EAF6EF;border-radius:6px;padding:10px 12px;margin:10px 0}'
      + '.mk-chg{outline:3px dashed #C9962B;background:#FFF6E0;border-radius:6px;padding:6px 8px}'
      + '.mk-tag{display:inline-block;font-size:11px;font-weight:700;padding:2px 7px;border-radius:4px;margin:0 6px 4px 0;vertical-align:middle;font-style:normal}'
      + '.mk-tag-new{background:#1B7F4B;color:#fff}.mk-tag-chg{background:#C9962B;color:#fff}'
      + '.mk-was{font-size:12px;color:#7a5b12;margin-top:4px}.mk-was b{font-weight:700}'
      + '.dev-server-banner{display:none!important}.mk-new table{border-collapse:collapse}.mk-new td,.mk-new th{padding:5px 10px;border-bottom:1px solid #d6e9dd;text-align:left}'
      + '.mk-new td.num,.mk-new th.num{text-align:right}.mk-hold{color:#8A8272;font-size:12px}';
    document.head.appendChild(s);
  },
  find(text, sel) {
    sel = sel || 'h1,h2,h3,legend,label,th,td,p,a,button,summary,strong,span,li,small';
    return [...document.querySelectorAll(sel)].find((e) => e.textContent.replace(/\\s+/g, ' ').includes(text));
  },
  box(html) { return '<div class="mk-new"><span class="mk-tag mk-tag-new">NEW</span>' + html + '</div>'; },
  after(el, html) { el.insertAdjacentHTML('afterend', MK.box(html)); },
  before(el, html) { el.insertAdjacentHTML('beforebegin', MK.box(html)); },
  inside(el, html) { el.insertAdjacentHTML('beforeend', MK.box(html)); },
  first(el, html) { el.insertAdjacentHTML('afterbegin', MK.box(html)); },
  chg(el, html, was) { el.innerHTML = '<span class="mk-tag mk-tag-chg">CHANGED</span>' + html + (was ? '<div class="mk-was"><b>Was:</b> ' + was + '</div>' : ''); el.classList.add('mk-chg'); },
  crop(el) { document.querySelectorAll('[data-mkcrop]').forEach((e) => e.removeAttribute('data-mkcrop')); el.setAttribute('data-mkcrop', '1'); },
};`;

// ---------------- the mockups ----------------
// who: 'md' | 'assoc'; crop(): returns the element to show (runs in the page); after(): the changes (runs in the page).
const M = [];
const add = (m) => M.push(m);

// ---------- A. Associate commission (D-442 + D-440) ----------
add({ id: 'A1', who: 'md', url: '/associates/ladder', title: 'Associates › Commission settings and ladder',
  why: 'D-442: minimum order ₹13 lakh; new-client rule from the top rate; highest commission 10%.',
  changes: ['CHANGED: minimum order value ₹5,00,000 → ₹13,00,000 (example text follows)',
    'NEW: "Keeping the top rate" — new clients a year (company 4), what a short year does, reminder',
    'NEW: "Highest commission % allowed" = 10 (MD only)'],
  crop: `MK.find('Ladder and registration','legend').closest('fieldset')`,
  after: `const fs = MK.find('Ladder and registration','legend').closest('fieldset');
    const inp = fs.querySelector('input[name=associate_counting_threshold_inr]'); const lab = inp.closest('label');
    MK.chg(lab, 'Minimum order value for commission and ladder steps (₹, FOB of the goods) *<input type="number" value="1300000" style="display:block;width:100%"><span class="help-line">Example: ₹13,00,000 → an order of ₹15 lakh earns commission and counts as a ladder step; one of ₹8 lakh earns nothing and does not count — except the client\\'s first order, which always earns.</span>',
      '₹5,00,000 ("an order of ₹6 lakh earns … one of ₹2 lakh earns nothing")');
    MK.inside(fs, '<h3 style="margin:0 0 6px">Keeping the top rate (D-442)</h3>'
      + '<label>New clients a year to keep the top rate *<input type="number" value="4" placeholder="e.g. 4" style="display:block;width:160px"></label>'
      + '<p class="help-line">Counts from the day the associate reaches the top rate of his ladder (order 21 on this ladder). New clients, not orders: a client counts when its first order has had its advance cleared. A brand or an associate may have its own number.</p>'
      + '<table><tr><th>In a year at or above the top rate</th><th>Result</th></tr>'
      + '<tr><td>4 or more new clients</td><td>keeps his rate</td></tr><tr><td>1 – 3 new clients</td><td>down one step (10 → 7 → 5 → 2); at the lowest step he stays</td></tr>'
      + '<tr><td>No new client</td><td>to the lowest step; already at the lowest step: the agreement ends</td></tr>'
      + '<tr><td>Reaches the number again during the year</td><td>up one step straight away</td></tr></table>'
      + '<label style="margin-top:8px">Remind the associate before his year ends (months)<input type="number" value="3" placeholder="e.g. 3" style="display:block;width:160px"></label>');
    MK.inside(fs, '<label>Highest commission % allowed (MD only) *<input type="number" value="10" placeholder="e.g. 10" style="display:block;width:160px"></label><p class="help-line">No level, ladder or associate\\'s own ladder may pay more. A level above it cannot be saved.</p>');` });

add({ id: 'A2', who: 'md', url: '/pricing/commission-levels', title: 'Pricing › Commission levels',
  why: 'D-440: the same lowest price at every level. D-442: no level above the highest % allowed.',
  changes: ['CHANGED: column "Associate lowest" → one lowest price for every level (was lower at level 1)',
    'NEW: note "No level above 10% (Highest commission % allowed)" at "Add a level"'],
  crop: `document.querySelector('main')`,
  after: `const h = MK.find('Add a level','h2,h3,legend'); if (h) MK.after(h, 'A level above <b>10%</b> cannot be saved — "Highest commission % allowed" in Associates › Commission settings (D-442).');
    const t = MK.find('Ladder','h2,h3'); if (t) MK.before(t, 'Every level has the <b>same lowest price</b> for the client (D-440): staff floor ÷ (1 − the % included in the client\\'s price). Below the included %, NexaCrest keeps the difference; above it, the rest is paid from our margin.');` });

add({ id: 'A3', who: 'md', url: '/associates/1/commission-rule', title: 'Associate › Commission rule (own ladder)',
  why: 'D-442 (5): a negotiated ladder is set once here; the new-client number per associate; 10% cap.',
  changes: ['NEW: "New clients a year to keep his top rate" for this associate (empty = brand / company number)',
    'NEW: the own ladder refuses a level above the highest % allowed (10%)',
    'NEW: a preview of how the new-client rule works on THIS ladder (top rate, steps down, lowest step)'],
  crop: `document.querySelector('main')`,
  after: `const r = MK.find('Reason *','label'); MK.before(r, '<label>New clients a year to keep his top rate<input type="number" placeholder="empty = company (4)" style="display:block;width:220px"></label>'
      + '<p class="help-line">For example 2 or 3 for a part-time associate. Kept in the Audit Log with the reason.</p>'
      + '<p><b>On this ladder:</b> top rate 10% (from order 21) · steps down 10% → 7% → 5% → 2% · lowest step 2%. For an own ladder 5% / 10%: top 10%, step down to 5%, lowest step 5%.</p>'
      + '<p class="help-line">Levels above 10% are not offered (Highest commission % allowed).</p>');` });

add({ id: 'A4', who: 'md', url: '/associates/1', title: 'Associate page (MD / staff with associate rights)',
  why: 'D-442: the MD sees the associate\'s top-rate status and history.',
  changes: ['NEW: box "Top rate and new clients" — rate earned on the ladder, rate now, new clients this year n of 4 by date, history of steps'],
  crop: `MK.find('Track record','h2,h3').closest('.section, .card, fieldset, div')`,
  after: `const h = MK.find('Track record','h2,h3'); MK.before(h, '<h3 style="margin:0 0 6px">Top rate and new clients (D-442)</h3>'
      + '<table><tr><td>Rate earned on the ladder</td><td><b>10%</b> (order 21 reached on 14 Jan 2027)</td></tr>'
      + '<tr><td>Rate now</td><td><b>7%</b> — down one step on 14 Jan 2028 (3 new clients in the year)</td></tr>'
      + '<tr><td>New clients this year</td><td><b>2 of 4</b> — year ends 14 Jan 2029 · reminder sent 14 Oct 2028</td></tr>'
      + '<tr><td>Target</td><td>4 (company) · <a href="#">change for this associate</a></td></tr></table>'
      + '<p class="help-line">History: 14 Jan 2027 reached 10% · 14 Jan 2028 3 new clients → 7%.</p>');` });

add({ id: 'A5', who: 'md', url: '/admin/brands/1', title: 'Admin › Brands › brand page',
  why: 'D-442: a brand may set its own new-client number (like its own minimum order value and ladder).',
  changes: ['NEW: "New clients a year to keep the top rate" for the brand (empty = company)',
    'CHANGED: the brand\'s minimum order value shows the new company default ₹13,00,000'],
  crop: `document.querySelector('main')`,
  after: `const h = [...document.querySelectorAll('h2,h3,legend')].pop(); MK.after(h, '<label>New clients a year to keep the top rate<input type="number" placeholder="empty = company (4)" style="display:block;width:220px"></label><p class="help-line">Empty = the company number. An associate may still have his own.</p>');
    document.querySelectorAll('input[placeholder*="500000"], input[placeholder*="5,00,000"]').forEach((i) => { i.placeholder = 'empty = company (₹13,00,000)'; const l = i.closest('label'); if (l) { l.classList.add('mk-chg'); l.insertAdjacentHTML('afterbegin','<span class="mk-tag mk-tag-chg">CHANGED</span>'); l.insertAdjacentHTML('beforeend','<div class="mk-was"><b>Was:</b> empty = company (₹5,00,000)</div>'); } });` });

add({ id: 'A6', who: 'assoc', url: '/associate', title: 'Associate portal › Home',
  why: 'D-442: the associate always sees where he stands (no surprises).',
  changes: ['NEW: card "Your rate and new clients" — rate now, rate earned, new clients this year n of 4 by date, what happens if short'],
  crop: `document.querySelector('main .card')`,
  after: `const h = document.querySelector('main h1'); MK.after(h, '<h3 style="margin:0 0 6px">Your rate and new clients</h3>'
      + '<p style="font-size:1.1em">Your rate now: <b>10%</b> · New clients this year: <b>2 of 4</b> — by <b>14 Jan 2029</b></p>'
      + '<p class="help-line">Bring 2 more new clients by 14 Jan 2029 to keep 10%. With 1–3 new clients in the year your rate goes down one step (to 7%); reach 4 again and it goes back up one step straight away.</p>');` });

add({ id: 'A7', who: 'assoc', url: '/associate/orders/1', title: 'Associate portal › Order (commission statement)',
  why: 'D-440 + D-441 (4): a lower approved price shows the associate what it cost him — only his own commission.',
  changes: ['NEW: "This line\'s price" — commission at the normal price vs at the agreed price (associate sees only his commission)',
    'D-440: a line approved below the lowest shows the reduced commission (never "earns nothing"); the Commission column shows the agreed-price figure'],
  crop: `MK.find('Commission statement','h2,h3').closest('.card, .section, div')`,
  after: `const h = MK.find('Commission statement','h2,h3'); MK.after(h, '<h3 style="margin:0 0 6px">This order\\'s price and your commission</h3>'
      + '<table><tr><th></th><th class="num">At the normal price</th><th class="num">At the agreed price</th><th class="num">Difference</th></tr>'
      + '<tr><td>Price per m² (USD)</td><td class="num">52.17</td><td class="num">48.50</td><td class="num">−3.67</td></tr>'
      + '<tr><td>Your commission on line 1 (USD)</td><td class="num">329.71</td><td class="num">306.52</td><td class="num"><b>−23.19</b></td></tr></table>'
      + '<p class="help-line">The client asked for a lower price; we agreed it to win the order. Selling at the normal price earns you more.</p>');` });

add({ id: 'A8', who: 'md', url: '/pricing/settings', title: 'Pricing › Global pricing settings — associate part',
  why: 'D-440: one lowest price for every level; the buffer is the room to negotiate.',
  changes: ['CHANGED: "Right now" text — the lowest price is the same at every level',
    'CHANGED: buffer help — the same room to negotiate for staff and every associate'],
  crop: `MK.find("Associate commission in the client",'legend,h2,h3').closest('fieldset, .section, .card, div')`,
  after: `const fs = MK.find("Associate commission in the client",'legend,h2,h3').closest('fieldset, .section, .card, div');
    MK.first(fs, 'Every associate has <b>the same lowest price at every level</b>: staff floor ÷ (1 − the included %). A client never sees a different price when the associate moves up. The room to negotiate is the buffer (3%), the same for staff and every associate (D-440). Below the lowest price the MD/ED may approve a line; the difference comes out of the associate\\'s commission on that line only.');` });

// ---------- B. Destination markets (D-441 as amended 2 Dec) ----------
add({ id: 'B1', who: 'md', url: '/pricing/settings', title: 'Pricing › Destination markets (NEW page)',
  why: 'D-441: company market %, quotation drop-down setting, "Why these %" with the research report, countries.',
  changes: ['NEW page (tab under Pricing): company % per market (Premium +10 / Standard 0 / Gulf −5 / Value −10)',
    'NEW setting: "Offer a market choice on quotations" (Off = only the Standard price, no drop-down)',
    'NEW: "Why these %" box with the research report link; categories and products may set their own %',
    'Named "Destination markets" so it is not confused with the existing "Market prices" (supplier prices)'],
  before: 'none',
  crop: `document.querySelector('main')`,
  after: `const m = document.querySelector('main'); m.innerHTML = '<h1>Pricing › Destination markets</h1><p class="muted">MD / ED only. One % per market, worked from the Standard price you set on each product. A price never goes below the product\\'s minimum price.</p>'
      + MK.box('<table><tr><th>Market</th><th>Company %</th><th>Countries</th><th></th></tr>'
      + '<tr><td><b>Premium</b></td><td><input value="+10" style="width:70px"> %</td><td>41</td><td><a href="#">Countries</a></td></tr>'
      + '<tr><td><b>Standard</b> (the price you set)</td><td><b>0 %</b> (fixed)</td><td>96</td><td><a href="#">Countries</a></td></tr>'
      + '<tr><td><b>Gulf</b></td><td><input value="−5" style="width:70px"> %</td><td>6</td><td><a href="#">Countries</a></td></tr>'
      + '<tr><td><b>Value</b></td><td><input value="−10" style="width:70px"> %</td><td>106</td><td><a href="#">Countries</a></td></tr></table>'
      + '<p class="help-line">Positive above Standard, negative below; a review moves a market by at most 5 points. A category or a product may set its own % (empty = this company %). Reason required (Audit Log).</p>'
      + '<label><input type="checkbox"> <b>Offer a market choice on quotations</b></label><p class="help-line">Off (default): quotations use the Standard price only — no drop-down. On: the line shows a "Market" drop-down, pre-filled from the country of destination.</p>'
      + '<p><button class="btn">Save</button></p>')
      + MK.box('<h3 style="margin:0 0 6px">Why these %</h3><p>From the research report <b>Market price bands by country of destination</b> (27 Nov 2026, D-441): like-for-like premium markets pay about 15–20% above the average and price-sensitive markets about 20–25% below; we started at about half of that. <a href="#">Open the research report</a> · <a href="#">D-441</a> · <a href="#">History of changes</a></p>');` });

add({ id: 'B2', who: 'md', url: '/products/1', title: 'Product page › Price build-up (MD / ED)',
  why: 'D-441: you set the Standard price; the other markets are worked out at once and shown here.',
  changes: ['NEW: table "Prices by destination market" — worked out automatically from the Standard price; held at the minimum where needed',
    'NEW: in "This product\'s own settings": market % for this product (empty = category / company)',
    'CHANGED (D-440): Level 1 associate lowest 49.10 → 50.65 — the same lowest price at every level'],
  crop: `document.getElementById('pricing')`,
  after: `const s = document.getElementById('pricing'); const t = s.querySelector('table');
    t.insertAdjacentHTML('afterend', MK.box('<h3 style="margin:0 0 6px">Prices by destination market (worked out automatically)</h3>'
      + '<table><tr><th>Market</th><th class="num">Staff quote</th><th class="num">Staff lowest</th><th class="num">Associate quote</th><th class="num">Associate lowest</th></tr>'
      + '<tr><td><b>Standard</b> (0%)</td><td class="num">49.56</td><td class="num">48.12</td><td class="num">52.17</td><td class="num">50.65</td></tr>'
      + '<tr><td><b>Premium</b> (+10%)</td><td class="num">54.52</td><td class="num">52.93</td><td class="num">57.39</td><td class="num">55.72</td></tr>'
      + '<tr><td><b>Gulf</b> (−5%)</td><td class="num">47.08</td><td class="num">47.06 <span class="mk-hold">held at minimum</span></td><td class="num">49.56</td><td class="num">48.12</td></tr>'
      + '<tr><td><b>Value</b> (−10%)</td><td class="num">47.06 <span class="mk-hold">held</span></td><td class="num">47.06 <span class="mk-hold">held</span></td><td class="num">47.06 <span class="mk-hold">held</span></td><td class="num">47.06 <span class="mk-hold">held</span></td></tr></table>'
      + '<p class="help-line">Per SQM, FOB, USD. Minimum price USD 47.06 — nobody goes below it. % from: company (this product and its category have none).</p>'));
    const l1 = [...document.querySelectorAll('#pricing td')].find((td) => td.textContent.trim() === '49.10'); if (l1) MK.chg(l1, '50.65', '49.10'); const r1 = [...document.querySelectorAll('#pricing td')].find((td) => td.textContent.includes('3% room to negotiate')); if (r1) MK.chg(r1, '— (we keep 3%)', '— (3% room to negotiate)'); const o = MK.find("This product's own settings",'h2,h3'); if (o) MK.after(o, '<b>Destination market %</b> for this product: Premium <input placeholder="empty" style="width:70px"> Gulf <input placeholder="empty" style="width:70px"> Value <input placeholder="empty" style="width:70px"> <span class="help-line">Empty = the category\\'s %, else the company %.</span>');` });

add({ id: 'B3', who: 'md', url: '/products/categories/1', title: 'Products › Category page',
  why: 'D-441: three levels — company, category, product. A sub-category follows its main category (D-435).',
  changes: ['NEW: "Destination market %" for this category (empty = company), e.g. quartz to the USA Premium +5'],
  crop: `document.querySelector('main')`,
  after: `const h = MK.find('Settings','h2,h3'); MK.after(h, '<b>Destination market %</b> for this category: Premium <input placeholder="empty = +10" style="width:110px"> Gulf <input placeholder="empty = −5" style="width:110px"> Value <input placeholder="empty = −10" style="width:110px">'
      + '<p class="help-line">Empty = the company %. A product may set its own. Sub-categories follow this category. Example: a quartz category could set Premium +5 because of US duties.</p>');` });

add({ id: 'B4', who: 'md', url: '/clients/create', title: 'Clients › New client',
  why: 'D-441: country of destination chosen from the list (one country list across the app).',
  changes: ['CHANGED: "Country of Destination" free text → a required choice from the country list (the same list as the public quotation form)'],
  crop: `MK.find('Buyer Details','legend,h2,h3').closest('fieldset, .card, .section, div')`,
  after: `const i = document.querySelector('input[name=country_of_destination]'); const l = i.closest('label');
    MK.chg(l, 'Country of Destination *<select style="display:block;width:100%"><option>Choose…</option><option selected>Germany</option></select><span class="help-line">The usual destination for this client; each order can have its own. It suggests the destination market.</span>', 'free text, e.g. "Hungary / UK / France"');` });

add({ id: 'B5', who: 'md', url: '/orders/create', title: 'Orders › New order',
  why: 'D-441: each order has its own country of destination; the market drop-down only when the setting is on.',
  changes: ['NEW: "Country of destination *" (filled from the client, can be changed, e.g. a buyer in Pakistan shipping to the USA)',
    'NEW (only when "Offer a market choice on quotations" is on): "Market" drop-down on each product line, pre-filled from the country'],
  crop: `document.querySelector('select[name=port_of_discharge_id]').closest('fieldset, .card, .section')`,
  after: `const s = document.querySelector('select[name=port_of_discharge_id]'); const l = s.closest('label') || s.parentElement;
    MK.before(l, '<label>Country of destination *<select style="display:block;width:100%"><option>Choose…</option><option selected>United States</option></select></label><p class="help-line">Filled from the client; change it when the goods go elsewhere. Suggests the market: <b>Premium</b> (shown to MD / ED only).</p>'
      + '<p class="help-line"><b>When the setting is on</b>, each product line also shows <select><option>Standard</option><option selected>Premium</option><option>Gulf</option><option>Value</option></select> and its prices follow the choice. Off: no drop-down, Standard price.</p>');` });

add({ id: 'B6', who: 'md', url: '/orders/1/products/1/price-approval', title: 'Order › Approve a lower price',
  why: 'D-441 (3)(4) + D-440: switch the line to another market; everyone\'s loss shown; grade linked.',
  changes: ['NEW: "Switch this line to a market whose range holds the asked price" — e.g. Gulf; everything is then worked out from that market',
    'NEW: "If you approve this price" — loss per person (associate commission, team incentive, company profit) and the procurement maximum',
    'CHANGED: "the associate\'s commission on this line becomes 0" → commission reduced by the difference, never below 0 (D-440)'],
  crop: `document.querySelector('main')`,
  after: `const h = document.querySelector('main h1'); h.textContent = 'Approve a lower price';
    const tbl = document.querySelector('main table'); tbl.insertAdjacentHTML('afterend', MK.box('<h3 style="margin:0 0 6px">How to approve</h3>'
      + '<label><input type="radio" name="how" checked> <b>Switch line 1 to the Gulf market</b> — its range (lowest 48.12 · quote 49.56) holds the asked 48.50</label><br>'
      + '<label><input type="radio" name="how"> Keep Standard and approve below the lowest (D-440: the difference comes out of the commission on this line)</label>'
      + '<p style="margin-top:6px">Grade / selection for this line: <select><option>Premium selection</option><option selected>Standard selection</option><option>Commercial selection</option></select> <span class="help-line">printed on the documents as shipped</span></p>')
      + MK.box('<h3 style="margin:0 0 6px">If you approve this price</h3><table><tr><th></th><th class="num">At the normal price (52.17)</th><th class="num">At 48.50 (Gulf)</th><th class="num">Difference</th></tr>'
      + '<tr><td>Associate commission, line 1 (USD)</td><td class="num">329.71</td><td class="num">306.52</td><td class="num">−23.19</td></tr>'
      + '<tr><td>Team incentive pool, this order (₹)</td><td class="num">40,600</td><td class="num">27,470</td><td class="num">−13,130</td></tr>'
      + '<tr><td>Company profit, line 1 (USD)</td><td class="num">2,846</td><td class="num">1,903</td><td class="num">−943</td></tr>'
      + '<tr><td>Procurement: maximum purchase price (₹ per m²)</td><td class="num">3,280 (normal)</td><td class="num">3,380</td><td class="num">keeps the 15% minimum margin</td></tr></table>'
      + '<p class="help-line">Never below the minimum price (USD 47.06). Each person is shown only their own line: the associate his commission, staff their incentive share, procurement the maximum purchase price.</p>'));
    const lw = MK.find('Lowest price for this order','td'); if (lw) MK.chg(lw.nextElementSibling, 'USD 50.65 Standard (the same at every level) · Gulf range: lowest 48.12 · quote 49.56', 'USD 49.10 (lower at level 1)'); const c = MK.find('earns nothing on a line approved','td'); if (c) MK.chg(c, '<b>306.52</b> — at the Gulf price', '0 — the associate earns nothing on a line approved below their floor');
    const n = MK.find('comes out of the team incentive first','p'); if (n) MK.chg(n, 'Switched to Gulf: commission and team incentive are worked out from the Gulf price. Below a market\\'s lowest price, the difference comes out of the associate\\'s commission on this line first (D-440), then the team incentive.', n.textContent.slice(0, 140) + '…');` });

add({ id: 'B7', who: 'md', url: '/orders/1', title: 'Order page › Purchase requirements (Procurement)',
  why: 'D-441 (3)(4): procurement sees what it needs to buy — never the selling price, commission or profit.',
  changes: ['NEW: "Buy for this order" — maximum purchase price, normal purchase price, grade/selection, quantity, date, suppliers under the maximum'],
  crop: `MK.find('Purchase Requirements — for Procurement','h2').closest('.section, .card, details, div')`,
  after: `const h = MK.find('Purchase Requirements — for Procurement','h2'); MK.after(h, '<h3 style="margin:0 0 6px">Buy for this order — line 1</h3>'
      + '<table><tr><td>Maximum purchase price</td><td><b>₹3,380 per m²</b> (keeps the minimum margin)</td></tr>'
      + '<tr><td>Normal purchase price</td><td>₹3,280 per m² (TEST Demo Quarry, used for pricing)</td></tr>'
      + '<tr><td>Grade / selection</td><td>Standard selection</td></tr><tr><td>Quantity · needed by</td><td>316 m² · 15 Jan 2027</td></tr>'
      + '<tr><td>Suppliers under the maximum</td><td>TEST Demo Quarry ₹3,280 ✓</td></tr><tr><td>Your incentive share</td><td>₹2,750 (normal ₹4,060)</td></tr></table>'
      + '<p class="help-line">Procurement never sees the selling price, commission or profit.</p>');` });

add({ id: 'B8', who: 'md', url: '/orders/1', title: 'Order page › Step 10f Confirm BL issued — destination check',
  why: 'D-441 (5): the market follows the real destination; the Bill of Lading is checked against the quote.',
  changes: ['NEW fields: country of discharge, port of discharge and consignee country as on the Bill of Lading',
    'NEW: "Destination check" — matches / does not match the quoted country; associate commission waits until it matches, or the line is re-priced / the reason recorded'],
  crop: `document.getElementById('mkwrap') || MK.find('Step 10f','h2').closest('.section, .card, details, div')`,
  after: `const h0 = MK.find('Step 10f','h2'); const card = h0.closest('.section, .card, details, div'); const w = document.createElement('div'); w.id = 'mkwrap'; w.style.background = '#fff'; card.parentNode.insertBefore(w, card); w.appendChild(card); const h = card; MK.after(h, '<h3 style="margin:0 0 6px">Destination check</h3>'
      + '<label>Country of discharge (as on the BL) *<select><option>United States</option></select></label> <label>Port of discharge (as on the BL) *<input placeholder="e.g. Newark, NJ" value="Newark, NJ"></label> <label>Consignee country *<select><option>United States</option></select></label>'
      + '<table><tr><th></th><th>Quoted</th><th>Bill of Lading</th><th></th></tr><tr><td>Country</td><td>Germany (market shown to MD / ED)</td><td>United States</td><td style="color:#A5402B"><b>Does not match</b></td></tr></table>'
      + '<p><button class="btn">Re-price for United States</button> <button class="btn-sm">Destination was agreed — note the reason</button></p>'
      + '<p class="help-line">Until it matches (or is re-priced / the reason recorded by MD / ED), the associate\\'s commission on this order waits. When it matches, this shows a green "Matches the quote".</p>');` });

add({ id: 'B9', who: 'md', url: '/orders/1', title: 'Order page › Products — staff view of a lower price',
  why: 'D-441 (4): staff see only their own team-incentive share, never commission or profit.',
  changes: ['NEW: under the price check — "Your incentive share on this order: at the normal price ₹X, at this price ₹Y"'],
  crop: `MK.find('Products','h2').closest('.section, .card, details, div')`,
  after: `const h = MK.find('Products','h2'); MK.after(h, 'Your team incentive share on this order: at the normal price <b>₹16,240</b> · at this price <b>₹10,990</b> (<b>−₹5,250</b>). <span class="help-line">Shown to each staff member for their own share only.</span>');` });

add({ id: 'B10', who: 'md', url: '/reports', title: 'Reports › Prices by destination market (NEW report)',
  why: 'D-441 (5): the monthly MD / ED review and the July reset.',
  changes: ['NEW report (Reports › Management): quotes, won / lost, win rate, lines at the minimum, lines switched to another market, destination changes — per market and per associate'],
  before: 'none',
  crop: `document.querySelector('main')`,
  after: `const m = document.querySelector('main'); m.innerHTML = '<h1>Reports › Prices by destination market</h1><p class="muted">MD / ED only. Period: October 2026.</p>' + MK.box('<table><tr><th>Market</th><th>%</th><th class="num">Quotes</th><th class="num">Won</th><th class="num">Lost</th><th class="num">Win rate</th><th class="num">Lines at the minimum</th><th class="num">Switched to this market at approval</th><th class="num">Destination changed</th></tr>'
      + '<tr><td>Premium</td><td>+10</td><td class="num">18</td><td class="num">7</td><td class="num">6</td><td class="num">54%</td><td class="num">1</td><td class="num">0</td><td class="num">0</td></tr>'
      + '<tr><td>Standard</td><td>0</td><td class="num">24</td><td class="num">11</td><td class="num">8</td><td class="num">58%</td><td class="num">2</td><td class="num">1</td><td class="num">1</td></tr>'
      + '<tr><td>Gulf</td><td>−5</td><td class="num">9</td><td class="num">3</td><td class="num">5</td><td class="num">38%</td><td class="num">3</td><td class="num">4</td><td class="num">0</td></tr>'
      + '<tr><td>Value</td><td>−10</td><td class="num">12</td><td class="num">6</td><td class="num">3</td><td class="num">67%</td><td class="num">5</td><td class="num">2</td><td class="num">2</td></tr></table>'
      + '<p class="help-line">Many lines at the minimum in a market = that % is too low for our costs; a low win rate = it may be too high. Per associate: share of Gulf / Value orders and destinations changed after the quote.</p>');` });

const NEWB = require('./newB.js'); for (let i = 0; i < M.length; i++) if (NEWB[M[i].id]) M[i] = NEWB[M[i].id];
M.push(require('./b11.js'));
module.exports = M;

// ---------------- run ----------------
if (require.main === module) (async () => {
  const only = process.argv[2] ? process.argv[2].split(',') : null;
  const cookies = { md: await demo.staffCookies('md'), assoc: await demo.associateCookies({ email: 'mock.associate@email.com', password: 'TutorialDemo#2026' }) };
  const b = await chromium.launch();
  for (const m of M) {
    if (only && !only.includes(m.id)) continue;
    for (const phase of ['before', 'after']) {
      if (phase === 'before' && m.before === 'none') continue;
      const ctx = await b.newContext({ baseURL: 'http://127.0.0.1:8080', viewport: { width: 1400, height: 1000 } });
      await ctx.addCookies(cookies[m.who]); const p = await ctx.newPage();
      await p.goto(m.url, { waitUntil: 'load' });
      await p.addScriptTag({ content: HELPERS });
      await p.evaluate(() => { MK.css(); document.querySelectorAll('details').forEach((d) => { d.open = true; }); document.querySelectorAll('body *').forEach((e) => { const ps = getComputedStyle(e).position; if (ps === 'sticky' || ps === 'fixed') e.style.position = 'static'; }); });
      if (phase === 'after') await p.evaluate(m.after);
      await p.evaluate(`MK.crop(${m.crop})`);
      const el = p.locator('[data-mkcrop]');
      await el.screenshot({ path: path.join(OUT, `${m.id}-${phase}.png`) });
      await ctx.close();
    }
    console.log('ok', m.id);
  }
  await b.close();
})().catch((e) => { console.error(e); process.exit(1); });
