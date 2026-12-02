'use strict';

/**
 * Owner decision D-445 (2 Dec 2026, confirmed twice; builds on D-438 and D-442 point 5c): "Download agreement (filled)"
 * on the associate page — the Reference Library Agreement or one-page Addendum filled with this associate's details,
 * his own ladder (own → brand → company), the highest commission rate, his new-client target and the minimum order value.
 * Every other [placeholder] stays yellow. Nothing is stored; every download is in the Audit Log.
 * Port of PHP App\Services\AssociateAgreementFill (same values, same text).
 */
const fs = require('fs');
const path = require('path');
const JSZip = require('jszip');
const env = require('../config/env');

const FILES = { agreement: 'associate_agreement_template.docx', addendum: 'associate_agreement_addendum_template.docx' };
const esc = (s) => String(s).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
const trim2 = (v) => Number(v).toFixed(2).replace(/\.?0+$/, '');

/** The associate's ladder as one line: "2% — Counting Orders 1 to 5;  5% — 6 to 10;  10% — 21 onward". */
async function ladderText(associate) {
  const { rateLabel } = require('./associateCommission');
  if ((associate.commission_mode || 'ladder') === 'fixed') {
    const level = associate.commission_level_id ? await require('../repositories/pricingRepository').findLevel(Number(associate.commission_level_id)) : null;
    return `Fixed rate: ${rateLabel(level)} on every Counting Order`;
  }
  const parts = [];
  (await require('./associateTopRate').steps(associate)).forEach((s, i) => {
    const range = s.to === null ? `${s.from} onward` : (s.to === s.from ? String(s.from) : `${s.from} to ${s.to}`);
    parts.push(`${rateLabel(s.level)} — ${i === 0 ? 'Counting Orders ' : ''}${range}`);
  });
  return parts.join(';  ');
}

/** What is filled in: { rows: { Schedule A label: value }, texts: { exact placeholder: value } }. */
async function values(a) {
  const topRate = require('./associateTopRate');
  const rows = {
    "The Associate's ladder": await ladderText(a),
    'Highest Commission Rate': `${trim2(await topRate.maxPct())}%`,
    'New-Client Target': String((await topRate.targetFor(a))[0]),
    'Minimum Order Value': `₹${require('../helpers/moneyFormat').indian(await require('./associateRules').minOrderInr(Number(a.id)), 0)}`,
  };
  const texts = {};
  for (const [k, v] of Object.entries({
    '[Associate full legal name as per ID]': a.name, '[Full residential address]': a.address, '[India / Country]': a.country,
    '[PAN]': a.pan, '[GSTIN / Not registered]': a.gstin, '[Associate e-mail]': a.email, '[Associate phone]': a.phone, '[Code]': a.personal_code,
  })) {
    if (v !== null && v !== undefined && String(v).trim() !== '') texts[k] = String(v).trim();
  }
  return { rows, texts };
}

/** Fills word/document.xml: the run's text is replaced and its yellow highlight removed. */
function fillXml(xml, vals) {
  const unhighlight = (x, tAt, value) => {
    const rStart = x.lastIndexOf('<w:r>', tAt);
    const rEnd = x.indexOf('</w:r>', tAt);
    if (rStart < 0 || rEnd < 0) return x;
    let run = x.slice(rStart, rEnd).split('<w:highlight w:val="yellow"/>').join('');
    run = run.replace(/<w:t xml:space="preserve">[\s\S]*?<\/w:t>/, () => `<w:t xml:space="preserve">${esc(value)}</w:t>`);
    return x.slice(0, rStart) + run + x.slice(rEnd);
  };
  let out = xml;
  for (const [label, value] of Object.entries(vals.rows)) {
    const at = out.indexOf(`>${esc(label)}</w:t>`);
    if (at < 0) continue;
    const end = out.indexOf('</w:tr>', at);
    const hl = out.indexOf('<w:highlight w:val="yellow"/>', at);
    if (end < 0 || hl < 0 || hl > end) continue;
    const tAt = out.indexOf('<w:t xml:space="preserve">', hl);
    if (tAt >= 0 && tAt < end) out = unhighlight(out, tAt, value);
  }
  for (const [placeholder, value] of Object.entries(vals.texts)) {
    const needle = `<w:t xml:space="preserve">${esc(placeholder)}</w:t>`;
    let at;
    while ((at = out.indexOf(needle)) >= 0) out = unhighlight(out, at, value);
  }
  return out;
}

/** The filled document as a Buffer, or null when the template is missing. */
async function build(associate, kind) {
  const file = FILES[kind];
  const src = file ? path.join(String(env.storageBasePath()).replace(/\/+$/, ''), 'assets', 'reference_library', file) : '';
  if (!file || !fs.existsSync(src)) return null;
  const zip = await JSZip.loadAsync(fs.readFileSync(src));
  const xml = await zip.file('word/document.xml').async('string');
  zip.file('word/document.xml', fillXml(xml, await values(associate)));
  return zip.generateAsync({ type: 'nodebuffer', compression: 'DEFLATE' });
}

module.exports = { FILES, ladderText, values, fillXml, build };
