module.exports = { id: 'B11', who: 'md', url: '/pricing/settings', title: 'Pop-up "How price % and margin % work together" (with a live calculator)',
  why: 'Owner 2 Dec: an explanation must always be at hand, so nobody forgets how the two % work together.',
  changes: ['NEW: button "How price % and margin % work together" on Pricing › Destination markets (B1), and a "?" beside the market table on every product page (B2) — opens this pop-up',
    'NEW: the 4 rules in plain words, a worked example with this product’s own numbers, and "Try it": change cost, margins or % and see every step at once (nothing is saved)'],
  before: 'none',
  crop: `document.getElementById('mkmodal')`,
  after: `document.body.insertAdjacentHTML('beforeend', '<div id="mkmodal" style="width:1100px;background:#fff;border:3px dashed #1B7F4B;border-radius:10px;padding:18px 22px;margin:20px auto;font-size:15px">'
   + '<div style="display:flex;justify-content:space-between;align-items:center"><h2 style="margin:0;color:#013090"><span class="mk-tag mk-tag-new">NEW</span>How price % and margin % work together</h2><span style="font-size:22px">✕</span></div>'
   + '<p class="muted small" style="margin:2px 0 10px">Opens from Pricing › Destination markets and from the "?" beside every product\\'s market table (MD / ED). Example numbers: Black Galaxy Granite (demo), per m², USD.</p>'
   + '<div style="display:grid;grid-template-columns:1fr 1fr;gap:18px">'
   + '<div><h3 style="margin:0 0 6px">The 4 rules</h3><ol style="margin:0 0 0 18px;padding:0;line-height:1.5">'
   + '<li><b>Price %</b> moves the Standard price for that market: Value −10% = the Standard quote and lowest × 0.90.</li>'
   + '<li><b>Margin %</b> sets that market\\'s <b>minimum price</b> = cost ÷ (1 − margin). Nobody goes below it, not even the MD.</li>'
   + '<li>The price used is the <b>higher</b> of the two: the moved price, or the market\\'s minimum.</li>'
   + '<li>If the minimum holds the price up, the price % cannot work. To really sell lower, lower <b>that market\\'s margin</b> — never below the lowest margin allowed (5%).</li></ol>'
   + '<h3 style="margin:12px 0 6px">Worked example — Value market</h3>'
   + '<table style="width:100%"><tr><th></th><th class="num">Value margin 15%<br><span class="muted small">(same as Standard)</span></th><th class="num">Value margin 8%</th></tr>'
   + '<tr><td>Cost</td><td class="num">40.00</td><td class="num">40.00</td></tr>'
   + '<tr><td>Standard quote · lowest</td><td class="num">49.56 · 48.12</td><td class="num">49.56 · 48.12</td></tr>'
   + '<tr><td>Moved by −10%</td><td class="num">44.61 · 43.31</td><td class="num">44.61 · 43.31</td></tr>'
   + '<tr><td>Value minimum = cost ÷ (1 − margin)</td><td class="num">47.06</td><td class="num">43.48</td></tr>'
   + '<tr><td><b>Price used</b> (higher of the two)</td><td class="num"><b>47.06 · 47.06</b><br><span class="mk-hold">held — only −5% in practice</span></td><td class="num"><b>44.61 · 43.48</b><br><span class="mk-hold">the −10% works; lowest held at 43.48</span></td></tr>'
   + '<tr><td>Our margin at the quote</td><td class="num">15.0%</td><td class="num">10.3%</td></tr></table></div>'
   + '<div style="background:#F7EAD1;border-radius:8px;padding:12px 14px"><h3 style="margin:0 0 8px">Try it <span class="muted small">(nothing is saved)</span></h3>'
   + '<div style="display:grid;grid-template-columns:1fr 1fr;gap:8px 12px">'
   + '<label>Cost (USD)<input id="c_cost" value="40.00" style="display:block;width:100%"></label>'
   + '<label>Standard margin %<input id="c_sm" value="15" style="display:block;width:100%"></label>'
   + '<label>Team incentive reserve (% of profit)<input id="c_ir" value="15" style="display:block;width:100%"></label>'
   + '<label>Buffer %<input id="c_bf" value="3" style="display:block;width:100%"></label>'
   + '<label>Market price %<input id="c_mp" value="-10" style="display:block;width:100%"></label>'
   + '<label>Market margin %<input id="c_mm" value="8" style="display:block;width:100%"></label></div>'
   + '<table id="c_out" style="width:100%;margin-top:10px"></table>'
   + '<p class="help-line" id="c_note"></p></div></div></div>');
   const r2 = (x) => (Math.round(x * 100) / 100).toFixed(2);
   const calc = () => { const g = (i) => parseFloat(document.getElementById(i).value);
     const cost = g('c_cost'), sm = g('c_sm'), ir = g('c_ir'), bf = g('c_bf'), mp = g('c_mp'), mm = g('c_mm');
     const min = cost / (1 - sm / 100), floor = min + (min - cost) * ir / 100, quote = floor * (1 + bf / 100);
     const mq = quote * (1 + mp / 100), ml = floor * (1 + mp / 100), mmin = cost / (1 - mm / 100);
     const uq = Math.max(mq, mmin), ul = Math.max(ml, mmin);
     const rows = [['1. Standard minimum = cost ÷ (1 − ' + sm + '%)', r2(min)], ['2. + team incentive reserve → Standard lowest', r2(floor)], ['3. + ' + bf + '% buffer → Standard quote', r2(quote)],
       ['4. Moved by ' + mp + '% → quote · lowest', r2(mq) + ' · ' + r2(ml)], ['5. Market minimum = cost ÷ (1 − ' + mm + '%)', r2(mmin)],
       ['<b>6. Price used: quote · lowest</b>', '<b>' + r2(uq) + ' · ' + r2(ul) + '</b>'], ['7. Our margin at that quote', r2((uq - cost) / uq * 100) + '%']];
     document.getElementById('c_out').innerHTML = rows.map((r) => '<tr><td>' + r[0] + '</td><td class="num">' + r[1] + '</td></tr>').join('');
     document.getElementById('c_note').textContent = (mq < mmin ? 'The market minimum holds the quote up: lower this market\\'s margin to go lower. ' : 'The price % works fully. ') + (mm < 5 ? 'Refused: below the lowest margin allowed (5%).' : '');
   };
   calc();` };
