// Updated B1, B2, B3, B6, B7, B8 (owner 2 Dec: market margins; procurement does not see the limit; BL difference never blocks).
module.exports = {
B1: { id: 'B1', who: 'md', url: '/pricing/settings', title: 'Pricing › Destination markets (NEW page) — v2',
  why: 'D-441: company market % AND market margin %, the floor "Lowest margin allowed", quotation drop-down setting, "Why these %".',
  changes: ['NEW page (tab under Pricing): per market the price % and its own margin % (Gulf and Value may have a lower margin, so their minimum price is lower)',
    'NEW: "Lowest margin allowed for any market" (MD only) — no market margin can go below it, so we never sell at a loss',
    'NEW setting: "Offer a market choice on quotations" (Off = only the Standard price, no drop-down)',
    'NEW: "Why these %" box with the research report link; categories and products may set their own % and margin'],
  before: 'none',
  crop: `document.querySelector('main')`,
  after: `const m = document.querySelector('main'); m.innerHTML = '<h1>Pricing › Destination markets</h1><p class="muted">MD / ED only. One % and one margin per market, worked from the Standard price you set on each product. A price never goes below that market\\'s minimum price.</p>'
      + MK.box('<table><tr><th>Market</th><th>Price %</th><th>Margin %</th><th>Countries</th><th></th></tr>'
      + '<tr><td><b>Premium</b></td><td><input value="+10" style="width:70px"> %</td><td><input placeholder="empty = 15" style="width:110px"> %</td><td>41</td><td><a href="#">Countries</a></td></tr>'
      + '<tr><td><b>Standard</b> (the price you set)</td><td><b>0 %</b> (fixed)</td><td><b>15 %</b> (Global pricing settings)</td><td>96</td><td><a href="#">Countries</a></td></tr>'
      + '<tr><td><b>Gulf</b></td><td><input value="−5" style="width:70px"> %</td><td><input value="12" style="width:110px"> %</td><td>6</td><td><a href="#">Countries</a></td></tr>'
      + '<tr><td><b>Value</b></td><td><input value="−10" style="width:70px"> %</td><td><input value="8" style="width:110px"> %</td><td>106</td><td><a href="#">Countries</a></td></tr></table>'
      + '<p class="help-line">Margin % empty = the Standard margin. A market\\'s minimum price = cost ÷ (1 − its margin); nobody goes below it (D-245). A category or a product may set its own % and margin (empty = this company value). Reason required (Audit Log).</p>'
      + '<label><b>Lowest margin allowed for any market</b> (MD only) *<input value="5" style="display:block;width:110px"></label><p class="help-line">No market margin, at any level, can be saved below this, so no price ever means a loss.</p>'
      + '<label><input type="checkbox"> <b>Offer a market choice on quotations</b></label><p class="help-line">Off (default): quotations use the Standard price only — no drop-down. On: the line shows a "Market" drop-down, pre-filled from the country of destination.</p>'
      + '<p><button class="btn">Save</button></p>')
      + MK.box('<h3 style="margin:0 0 6px">Why these %</h3><p>From the research report <b>Market price bands by country of destination</b> (27 Nov 2026, D-441): like-for-like premium markets pay about 15–20% above the average and price-sensitive markets about 20–25% below; we started at about half of that. <a href="#">Open the research report</a> · <a href="#">D-441</a> · <a href="#">History of changes</a></p>');` },

B2: { id: 'B2', who: 'md', url: '/products/1', title: 'Product page › Price build-up (MD / ED) — v2',
  why: 'D-441: you set the Standard price; the other markets are worked out at once, each with its own margin and minimum.',
  changes: ['NEW: table "Prices by destination market" — worked out automatically; each market has its own margin and minimum price',
    'NEW: in "This product’s own settings": price % and margin % per market for this product (empty = category / company)',
    'CHANGED (D-440): Level 1 associate lowest 49.10 → 50.65 — the same lowest price at every level'],
  crop: `document.getElementById('pricing')`,
  after: `const s = document.getElementById('pricing'); const t = s.querySelector('table');
    t.insertAdjacentHTML('afterend', MK.box('<h3 style="margin:0 0 6px">Prices by destination market (worked out automatically)</h3>'
      + '<table><tr><th>Market</th><th class="num">Margin</th><th class="num">Minimum</th><th class="num">Staff quote</th><th class="num">Staff lowest</th><th class="num">Associate quote</th><th class="num">Associate lowest</th></tr>'
      + '<tr><td><b>Standard</b> (0%)</td><td class="num">15%</td><td class="num">47.06</td><td class="num">49.56</td><td class="num">48.12</td><td class="num">52.17</td><td class="num">50.65</td></tr>'
      + '<tr><td><b>Premium</b> (+10%)</td><td class="num">15%</td><td class="num">47.06</td><td class="num">54.52</td><td class="num">52.93</td><td class="num">57.39</td><td class="num">55.72</td></tr>'
      + '<tr><td><b>Gulf</b> (−5%)</td><td class="num">12%</td><td class="num">45.45</td><td class="num">47.08</td><td class="num">45.71</td><td class="num">49.56</td><td class="num">48.12</td></tr>'
      + '<tr><td><b>Value</b> (−10%)</td><td class="num">8%</td><td class="num">43.48</td><td class="num">44.60</td><td class="num">43.48 <span class="mk-hold">held at minimum</span></td><td class="num">46.95</td><td class="num">45.59</td></tr></table>'
      + '<p class="help-line">Per SQM, FOB, USD, cost USD 40.00. With the Standard margin (15%) for every market, Value would be held at 47.06 on every column — the lower market margin is what lets the Value price really be lower. % and margins from: company (this product and its category have none).</p>'));
    const l1 = [...document.querySelectorAll('#pricing td')].find((td) => td.textContent.trim() === '49.10'); if (l1) MK.chg(l1, '50.65', '49.10');
    const o = MK.find("This product's own settings",'h2,h3'); if (o) MK.after(o, '<b>Destination markets for this product</b> (empty = category, else company):<table><tr><th></th><th>Premium</th><th>Gulf</th><th>Value</th></tr><tr><td>Price %</td><td><input placeholder="empty" style="width:70px"></td><td><input placeholder="empty" style="width:70px"></td><td><input placeholder="empty" style="width:70px"></td></tr><tr><td>Margin %</td><td><input placeholder="empty" style="width:70px"></td><td><input placeholder="empty" style="width:70px"></td><td><input placeholder="empty" style="width:70px"></td></tr></table><span class="help-line">Not below the lowest margin allowed (5%).</span>');` },

B3: { id: 'B3', who: 'md', url: '/products/categories/1', title: 'Products › Category page — v2',
  why: 'D-441: three levels — company, category, product — for both the price % and the margin %.',
  changes: ['NEW: "Destination markets" for this category — price % and margin % per market (empty = company), e.g. quartz to the USA Premium +5'],
  crop: `document.querySelector('main')`,
  after: `const h = MK.find('Settings','h2,h3'); MK.after(h, '<b>Destination markets for this category</b> (empty = company):<table><tr><th></th><th>Premium</th><th>Gulf</th><th>Value</th></tr><tr><td>Price %</td><td><input placeholder="empty = +10" style="width:100px"></td><td><input placeholder="empty = −5" style="width:100px"></td><td><input placeholder="empty = −10" style="width:100px"></td></tr><tr><td>Margin %</td><td><input placeholder="empty = 15" style="width:100px"></td><td><input placeholder="empty = 12" style="width:100px"></td><td><input placeholder="empty = 8" style="width:100px"></td></tr></table>'
      + '<p class="help-line">A product may set its own. Sub-categories follow this category. Not below the lowest margin allowed (5%). Example: a quartz category could set Premium +5 because of US duties.</p>');` },

B6: { id: 'B6', who: 'md', url: '/orders/1/products/1/price-approval', title: 'Order › Approve a lower price — v2',
  why: 'D-441 (3)(4) + D-440: switch the line to another market (its own margin applies); everyone’s loss shown; purchase limit for MD / ED only.',
  changes: ['NEW: "Switch line 1 to the Gulf market" — its range holds the asked price; Gulf’s own margin (12%) and minimum apply',
    'NEW: "If you approve this price" — loss per person and the purchase limit (MD / ED only; procurement never sees it)',
    'CHANGED: lowest price the same at every level (D-440); commission reduced, never "0"'],
  crop: `document.querySelector('main')`,
  after: `const h = document.querySelector('main h1'); h.textContent = 'Approve a lower price';
    const lw = MK.find('Lowest price for this order','td'); if (lw) MK.chg(lw.nextElementSibling, 'USD 50.65 Standard (the same at every level) · Gulf range: lowest 48.12 · quote 49.56 · Gulf minimum 45.45', 'USD 49.10 (lower at level 1)');
    const tbl = document.querySelector('main table'); tbl.insertAdjacentHTML('afterend', MK.box('<h3 style="margin:0 0 6px">How to approve</h3>'
      + '<label><input type="radio" name="how" checked> <b>Switch line 1 to the Gulf market</b> — its range (lowest 48.12 · quote 49.56) holds the asked 48.50; Gulf margin 12%</label><br>'
      + '<label><input type="radio" name="how"> Keep Standard and approve below the lowest (D-440: the difference comes out of the commission on this line)</label>'
      + '<p style="margin-top:6px">Grade / selection for this line: <select><option>Premium selection</option><option selected>Standard selection</option><option>Commercial selection</option></select> <span class="help-line">printed on the documents as shipped</span></p>')
      + MK.box('<h3 style="margin:0 0 6px">If you approve this price</h3><table><tr><th></th><th class="num">At the normal price (52.17)</th><th class="num">At 48.50 (Gulf)</th><th class="num">Difference</th></tr>'
      + '<tr><td>Associate commission, line 1 (USD)</td><td class="num">329.71</td><td class="num">306.52</td><td class="num">−23.19</td></tr>'
      + '<tr><td>Team incentive pool, this order (₹)</td><td class="num">40,600</td><td class="num">27,470</td><td class="num">−13,130</td></tr>'
      + '<tr><td>Company profit, line 1 (USD)</td><td class="num">2,846</td><td class="num">1,903</td><td class="num">−943</td></tr>'
      + '<tr><td>Purchase limit (MD / ED only) (₹ per m²)</td><td class="num">3,280 normal price</td><td class="num">3,500 limit</td><td class="num">keeps Gulf\\'s 12% margin</td></tr></table>'
      + '<p class="help-line">Never below the market\\'s minimum price. Each person sees only their own line: the associate his commission, staff their incentive share. Procurement does not see the limit — only "above the limit" if they go over it.</p>'));
    const c = MK.find('earns nothing on a line approved','td'); if (c) MK.chg(c, '<b>306.52</b> — at the Gulf price', '0 — the associate earns nothing on a line approved below their floor');
    const n = MK.find('comes out of the team incentive first','p'); if (n) MK.chg(n, 'Switched to Gulf: commission and team incentive are worked out from the Gulf price. Below a market\\'s lowest price, the difference comes out of the associate\\'s commission on this line first (D-440), then the team incentive.', n.textContent.slice(0, 140) + '…');` },

B7: { id: 'B7', who: 'md', url: '/orders/1', title: 'Order page › Purchase requirements — v2 (what procurement sees, what MD / ED see)',
  why: 'Owner 2 Dec: procurement must not see the maximum (they would always buy at it); someone must see purchase price vs limit so we are never at a loss.',
  changes: ['NEW (procurement): enter the price actually negotiated; only "Within the limit ✓" or "Above the limit — needs MD / ED approval" is shown — never the limit, selling price, commission or profit',
    'NEW: above the limit, the Supplier PO is blocked until the MD / ED approves (they are notified)',
    'NEW (MD / ED and anyone with "See purchase limits"): negotiated price vs limit vs normal price, per line'],
  crop: `MK.find('Purchase Requirements — for Procurement','h2').closest('.section, .card, details, div')`,
  after: `const h = MK.find('Ask Procurement for what this order needs','h3,h2'); MK.before(h, '<h3 style="margin:0 0 6px">What procurement sees — line 1</h3>'
      + '<table><tr><td>Grade / selection</td><td>Standard selection</td></tr><tr><td>Quantity · needed by</td><td>316 m² · 15 Jan 2027</td></tr>'
      + '<tr><td>Price negotiated with the supplier *</td><td><input value="3,620" style="width:110px"> ₹ per m² · supplier <select><option>TEST Demo Quarry</option></select></td></tr>'
      + '<tr><td>Check</td><td style="color:#A5402B"><b>Above the limit — needs MD / ED approval before the Supplier PO</b></td></tr></table>'
      + '<p class="help-line">At or under the limit it shows "Within the limit ✓" and the purchase goes on. The limit itself is never shown here.</p>');
    MK.before(h, '<h3 style="margin:0 0 6px">What the MD / ED see (and anyone given "See purchase limits")</h3>'
      + '<table><tr><th>Line</th><th class="num">Negotiated (₹/m²)</th><th class="num">Limit (₹/m²)</th><th class="num">Normal (₹/m²)</th><th class="num">Over by</th><th></th></tr>'
      + '<tr><td>1 · Black Galaxy, Gulf market</td><td class="num">3,620</td><td class="num">3,500</td><td class="num">3,280</td><td class="num" style="color:#A5402B"><b>₹120 (₹37,920 on 316 m²)</b></td><td><button class="btn-sm">Approve anyway</button> <button class="btn-sm">Ask to renegotiate</button></td></tr></table>'
      + '<p class="help-line">Approving above the limit needs a reason (Audit Log) and shows the margin left at that price.</p>');` },

B8: { id: 'B8', who: 'md', url: '/orders/1', title: 'Order page › Step 10f Confirm BL issued — destination check — v2',
  why: 'Owner 2 Dec: a different destination never stops the order; it is a warning for the MD / ED.',
  changes: ['NEW fields: country of discharge, port of discharge and consignee country as on the Bill of Lading',
    'NEW: "Destination check" — a warning only; the order always goes on. MD / ED are notified and may re-price or "Keep the quoted price"; commission is paid as normal; the case counts in the Prices by market report'],
  crop: `document.getElementById('mkwrap') || MK.find('Step 10f','h2').closest('.section, .card, details, div')`,
  after: `const h0 = MK.find('Step 10f','h2'); const card = h0.closest('.section, .card, details, div'); const w = document.createElement('div'); w.id = 'mkwrap'; w.style.background = '#fff'; card.parentNode.insertBefore(w, card); w.appendChild(card);
    MK.after(card, '<h3 style="margin:0 0 6px">Destination check (a warning — the order goes on)</h3>'
      + '<label>Country of discharge (as on the BL) *<select><option>United States</option></select></label> <label>Port of discharge (as on the BL) *<input placeholder="e.g. Newark, NJ" value="Newark, NJ"></label> <label>Consignee country *<select><option>United States</option></select></label>'
      + '<table><tr><th></th><th>Quoted</th><th>Bill of Lading</th><th></th></tr><tr><td>Country</td><td>Germany</td><td>United States</td><td style="color:#A67623"><b>⚠ Different — MD / ED notified</b></td></tr></table>'
      + '<p><button class="btn-sm">Re-price for United States</button> <button class="btn-sm">Keep the quoted price</button> <span class="help-line">(MD / ED; optional — nothing waits for it)</span></p>'
      + '<p class="help-line">Every step after this one carries on as normal and the associate\\'s commission is paid as usual. The case is counted under "Destination changed" in Reports › Prices by destination market.</p>');` },
};
