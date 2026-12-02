<script>
// Owner decision D-402 (21 Nov 2026): on a CIF order the Insurance box fills itself from the CIF value —
// rate × cover % × (FOB + freight) ÷ (1 − rate × cover %) — at the highest rate among the order's product
// categories (Natural Stone 0.30 % incl. breakage), else the default rate (Global pricing settings).
// A figure typed by staff is kept; the note then offers "Use calculated". The same script on both stacks.
(function () {
  var fs = document.getElementById('freight-insurance-fieldset');
  if (!fs || !fs.getAttribute('data-ins-cover')) { return; }
  var ins = fs.querySelector('input[name="indicative_insurance_amount"]');
  var fr = fs.querySelector('input[name="indicative_freight_amount"]');
  var inc = document.getElementById('incoterm-select');
  if (!ins || !fr) { return; }
  var cats = JSON.parse(fs.getAttribute('data-ins-categories') || '{}');
  var prods = JSON.parse(fs.getAttribute('data-ins-products') || '{}');
  var note = document.createElement('div');
  note.className = 'ins-note small';
  note.hidden = true;
  (ins.closest('label') || ins).insertAdjacentElement('afterend', note);

  // R10-N01: the same rounding as the server (PHP round(): half away from zero, decimal-exact).
  function r2(x) { var a = Number(Math.abs(x).toPrecision(15)); return (x < 0 ? -1 : 1) * Number(Math.round(Number(a + 'e2')) + 'e-2'); }
  function num(v) { v = String(v == null ? '' : v).replace(/,/g, '').trim(); return v !== '' && isFinite(v) ? parseFloat(v) : null; }
  function money(n) { return Number(n).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 }); }
  function pct(n) { return String(Math.round(n * 10000) / 10000); }
  function esc(s) { return String(s).replace(/[&<>"]/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]; }); }
  function incoterm() {
    if (!inc) { return ''; }
    var o = inc.options[inc.selectedIndex];
    return ((o && o.getAttribute('data-code')) || '').toUpperCase();
  }
  function categoryIds() {
    var fixed = fs.getAttribute('data-ins-order-categories');
    if (fixed) { return JSON.parse(fixed); }
    var ids = [];
    document.querySelectorAll('select[name="product_catalog_id[]"]').forEach(function (s) {
      var c = prods[s.value];
      ids.push(c ? c : null);
    });
    return ids.length ? ids : [null];
  }
  function rate() {
    var ids = categoryIds();
    var best = null;
    Object.keys(cats).forEach(function (k) {
      var c = cats[k];
      var id = parseInt(k, 10);
      if (ids.indexOf(id) < 0 && !(c[3] === 1 && ids.indexOf(null) >= 0)) { return; }
      var r = c[0] !== null ? c[0] : parseFloat(fs.getAttribute('data-ins-rate'));
      if (!best || r > best.r) { best = { r: r, w: c[1] || fs.getAttribute('data-ins-wording'), n: c[2] }; }
    });
    return best || { r: parseFloat(fs.getAttribute('data-ins-rate')), w: fs.getAttribute('data-ins-wording'), n: '' };
  }
  function fob() {
    if (fs.hasAttribute('data-ins-fob')) { return num(fs.getAttribute('data-ins-fob')); }
    var t = 0, any = false;
    document.querySelectorAll('.product-row').forEach(function (row) {
      var q = num((row.querySelector('input[name="product_quantity[]"]') || {}).value);
      var p = num((row.querySelector('input[name="product_unit_price[]"]') || {}).value);
      if (q !== null && p !== null) { t += r2(q * p); any = true; }
    });
    return any && t > 0 ? r2(t) : null;
  }
  function premium(f, freight, r) {
    var k = (r / 100) * (parseFloat(fs.getAttribute('data-ins-cover')) / 100);
    if (f + freight <= 0 || k <= 0 || k >= 1) { return 0; }
    var p = k * (f + freight) / (1 - k);
    if (fs.getAttribute('data-ins-gst') === '1') { p *= 1.18; }
    var m = num(fs.getAttribute('data-ins-min'));
    // D-447: the minimum premium is in USD and applies to USD orders only.
    var cu = ((document.getElementById('insurance-currency-unit') || {}).textContent || '').trim().toUpperCase();
    if (m !== null && m > 0 && p < m && cu === 'USD') { p = m; }
    p = Math.round(p * 1e6) / 1e6;
    return fs.getAttribute('data-ins-round') === '2dp' ? r2(p) : Math.ceil(p - 1e-9);
  }
  // D-405 (22 Nov 2026): a change of the freight or the products recalculates the premium, even a typed figure.
  function update(changed) {
    if (incoterm() !== 'CIF' || ins.disabled) { note.hidden = true; return; }
    var f = fob(), freight = num(fr.value);
    note.hidden = false;
    if (f === null || freight === null) {
      note.className = 'ins-note small muted';
      note.textContent = 'The insurance is worked out once the products and the freight are entered.';
      return;
    }
    var rt = rate();
    var p = premium(f, freight, rt.r);
    var pv = p.toFixed(2);
    var unit = (document.getElementById('insurance-currency-unit') || {}).textContent || '';
    var how = pct(rt.r) + '% (' + (rt.n ? rt.n + ' — ' : '') + rt.w + ') × ' + pct(parseFloat(fs.getAttribute('data-ins-cover'))) + '% of CIF value (FOB ' + money(f) + ' + freight ' + money(freight) + ' + insurance)';
    var typed = ins.value.trim();
    note.className = 'ins-note small';
    if (changed === true && typed !== '' && num(typed) !== p) {
      ins.value = pv;
      ins.setAttribute('data-ins-prev', pv);
      note.innerHTML = '<strong>Recalculated</strong> because the products / freight changed (was ' + esc(typed) + '): ' + esc(how) + ' = <strong>'
        + esc((unit + ' ' + money(p)).trim()) + '</strong>' + (fs.getAttribute('data-ins-round') === '2dp' ? '' : ' (rounded up)') + '. You can change it again.';
      return;
    }
    if (typed === '' || typed === ins.getAttribute('data-ins-prev') || num(typed) === p) {
      ins.value = pv;
      ins.setAttribute('data-ins-prev', pv);
      note.innerHTML = '<strong>Calculated:</strong> ' + esc(how) + ' = <strong>' + esc((unit + ' ' + money(p)).trim()) + '</strong>'
        + (fs.getAttribute('data-ins-round') === '2dp' ? '' : ' (rounded up)') + '. You can change it — the buyer is billed the actual premium by Debit Note.';
    } else {
      note.innerHTML = '<strong>Your own figure is kept.</strong> The calculated amount is ' + esc((unit + ' ' + money(p)).trim()) + ' (' + esc(how) + '). '
        + '<button type="button" class="btn-sm ins-use">Use calculated</button>';
      note.querySelector('.ins-use').addEventListener('click', function () {
        ins.value = pv;
        ins.setAttribute('data-ins-prev', pv);
        update(false);
      });
    }
  }
  function changedNow() { update(true); }
  fr.addEventListener('input', changedNow);
  ins.addEventListener('input', function () { update(false); });
  if (inc) { inc.addEventListener('change', function () { setTimeout(function () { update(false); }, 0); }); }
  document.addEventListener('input', function (e) {
    var n = e.target && e.target.name;
    if (n === 'product_quantity[]' || n === 'product_unit_price[]') { changedNow(); }
  });
  document.addEventListener('change', function (e) {
    var n = e.target && e.target.name;
    if (n === 'product_catalog_id[]' || n === 'product_quantity[]' || n === 'product_unit_price[]') { setTimeout(changedNow, 0); }
  });
  document.addEventListener('click', function (e) {
    if (e.target && e.target.closest && e.target.closest('.duplicate-row, .remove-row, .add-row, #add-product-row')) { setTimeout(changedNow, 0); }
  });
  // The product picker fills prices after a look-up: check again when someone reaches the freight box.
  fs.addEventListener('focusin', function (e) { if (!note.contains(e.target)) { update(false); } });
  update(false);
})();
</script>
