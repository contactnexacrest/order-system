'use strict';

/**
 * Owner decisions D-445 (2 Dec 2026) and D-451 (3 Dec 2026, confirmed twice): "Generate agreement" on the associate page.
 * The staff member chooses the document (Agreement / Addendum), NexaCrest's signature (wet ink — no seal or signature image
 * in the file at all — or the seal and signature images printed, MD / ED only) and the file (Word / PDF). The template of
 * the associate's option (Option 1 the ladder, Option 2 the per-client rate card, D-450) is filled with EVERY field from
 * Company Settings, the brand, the associate's profile and KYC, and his terms; only signatures, date and place stay for
 * signing. If anything is missing the app lists what and where to add it and makes no file. Each copy gets the agreement
 * number (next in the series; the associate keeps his number when it is generated again), a row in
 * associate_agreement_documents and an Audit Log entry. Internal settings never appear (D-452).
 * Port of PHP App\Services\AssociateAgreementFill (same values, same texts).
 */
const fs = require('fs');
const path = require('path');
const JSZip = require('jszip');
const db = require('../config/db');
const env = require('../config/env');

const FILES = {
  agreement: {
    1: { images: 'associate_agreement_template.docx', wet: 'associate_agreement_template_wet.docx' },
    2: { images: 'associate_agreement_option2_template.docx', wet: 'associate_agreement_option2_template_wet.docx' },
  },
  addendum: {
    1: { images: 'associate_agreement_addendum_template.docx', wet: 'associate_agreement_addendum_template_wet.docx' },
  },
};
const KINDS = { agreement: 'Agreement', addendum: 'Addendum (for an associate who signed the earlier agreement)' };
const SIGNATURES = { wet: 'Wet ink — we sign and stamp by hand (no seal or signature image in the file)', images: 'Seal and signature images printed (MD / ED only)' };
const FORMATS = { pdf: 'PDF', docx: 'Word' };
const LADDER_PLACEHOLDER = '[2% — Counting Orders 1 to 5;  5% — 6 to 10;  7% — 11 to 20;  10% — 21 onward]';
const MONTHS = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];

const esc = (s) => String(s).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
const unesc = (s) => String(s).replace(/&lt;/g, '<').replace(/&gt;/g, '>').replace(/&quot;/g, '"').replace(/&apos;/g, "'").replace(/&amp;/g, '&');
const ymd = (v) => {
  if (!v) return '';
  return v instanceof Date ? require('../helpers/dbDateTime').ymd(v) : String(v).slice(0, 10);
};
const todayIst = () => require('../helpers/dbDateTime').todayIst();
const rateCard = () => require('./associateRateCard');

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

function optionOf(associate) {
  return rateCard().isRateCard(associate) ? 2 : 1;
}

/** "3 December 2026". */
function longDate(value) {
  const s = ymd(value);
  if (!/^\d{4}-\d{2}-\d{2}$/.test(s)) return String(value);
  const [y, m, d] = s.split('-').map(Number);
  return `${d} ${MONTHS[m - 1]} ${y}`;
}

/** Owner 4 Dec 2026: what the associate himself must add before NexaCrest can make his agreement, in his words, for the portal. */
async function associateToDo(a) {
  const out = [];
  if (String(a.address || '').trim() === '') out.push('Your full address (house / flat no., street, city, postal code, country) — add it under Contact and tax details on this page.');
  if (String(a.phone || '').trim() === '') out.push('Your phone number — add it under Contact and tax details on this page.');
  if ((a.based_in || 'india') === 'india' && String(a.pan || '').trim() === '') out.push('Your PAN — enter it under Contact and tax details on this page.');
  if (!(await hasIdUpload(Number(a.id)))) out.push('Your ID proof — upload it in the Documents tab (choose "ID document" or "Aadhaar card").'); // owner 4 Dec 2026: NexaCrest may add the number
  return out;
}

/** Owner 4 Dec 2026: true when an ID proof was uploaded (still valid), with or without its number. */
async function hasIdUpload(associateId) {
  return !!(await db.queryOne("SELECT 1 AS x FROM associate_documents WHERE associate_id = :a AND kind IN ('identity', 'aadhaar') AND status NOT IN ('rejected', 'removed') LIMIT 1", { a: associateId }));
}

/** D-502 (owner 5 Dec 2026, confirmed twice): what is printed when a document is on file but its number is not. */
const NO_NUMBER = ' — copy provided, number not available';

/** D-502: true when the associate has a document of this kind on file (not rejected or removed), with or without its number. */
async function hasDocument(associateId, kind) {
  return !!(await db.queryOne("SELECT 1 AS x FROM associate_documents WHERE associate_id = :a AND kind = :k AND status NOT IN ('rejected', 'removed') LIMIT 1", { a: associateId, k: kind }));
}

/** D-500 (owner 5 Dec 2026, confirmed twice): a stand-in such as "NOT-AVAILABLE", "N/A", "None", "TBD" or "-" is not a real number. */
function isPlaceholder(v) {
  return ['', 'notavailable', 'na', 'none', 'nil', 'tbd', 'tba', 'unknown', 'null', '0'].includes(String(v).toLowerCase().replace(/[^a-z0-9]/g, ''));
}

/**
 * The associate's ID document as printed: "Passport — Z1234567", "Aadhaar — XXXX XXXX 1234" (D-290: only the last 4 kept).
 * D-502 (owner 5 Dec 2026, confirmed twice; changes D-500): on file without a number, or with a stand-in such as
 * "NOT-AVAILABLE", it reads "National ID card — copy provided, number not available". Null only when no ID proof is on file.
 */
async function idDocument(associateId) {
  const d = await db.queryOne(`SELECT kind, reference, id_doc_type FROM associate_documents WHERE associate_id = :a AND kind IN ('identity', 'aadhaar')
      AND status NOT IN ('rejected', 'removed') ORDER BY (reference IS NOT NULL AND reference <> '') DESC, (status = 'accepted') DESC, id DESC LIMIT 1`, { a: associateId });
  if (!d) return null;
  const label = d.kind === 'aadhaar' ? 'Aadhaar' : (require('./associateKyc').ID_DOC_TYPES[String(d.id_doc_type || '')] || 'ID document');
  const ref = String(d.reference || '').trim();
  if (isPlaceholder(ref)) return label + NO_NUMBER;
  return d.kind === 'aadhaar' ? `Aadhaar — XXXX XXXX ${ref.replace(/^X{4} X{4} /, '')}` : `${label} — ${ref}`;
}

/** The agreement number the associate already has (latest generated), or null. */
async function existingNumber(associateId) {
  const r = await db.queryOne("SELECT agreement_no, effective_on FROM associate_agreement_documents WHERE associate_id = :a AND kind = 'agreement' ORDER BY id DESC LIMIT 1", { a: associateId });
  return r ? { no: String(r.agreement_no), effective_on: ymd(r.effective_on) } : null;
}

/** Next number in the series: "<BRAND CODE>/ASA/<year>/<nnn>". */
async function nextNumber(prefix, year) {
  let max = 0;
  for (const r of await db.query('SELECT agreement_no FROM associate_agreement_documents WHERE agreement_no LIKE :p', { p: `${prefix}/ASA/${year}/%` })) {
    const no = String(r.agreement_no);
    max = Math.max(max, parseInt(no.slice(no.lastIndexOf('/') + 1), 10) || 0);
  }
  return `${prefix}/ASA/${year}/${String(max + 1).padStart(3, '0')}`;
}

const prefixOf = (brand) => String((brand && brand.code) || '').replace(/[^A-Za-z0-9]/g, '').toUpperCase() || 'NX';

/** Agreement starts on (mockup 5): Option 2 — the start of his current agreement period; Option 1 — his signed date, else today. */
async function defaultEffective(a, today = null) {
  today = today || todayIst();
  if (rateCard().isRateCard(a)) {
    const p = await rateCard().currentPeriod(a);
    if (p) return ymd(p.starts_on);
  }
  return a.agreement_signed_on ? ymd(a.agreement_signed_on) : today;
}

/** What the form shows before generating: the number (kept, or the next one) and the defaults. */
async function preview(a) {
  const brand = await require('./associateBrands').forAssociate(a);
  const existing = await existingNumber(Number(a.id));
  return {
    number: existing ? existing.no : await nextNumber(prefixOf(brand), todayIst().slice(0, 4)), kept: !!existing, effective_on: await defaultEffective(a),
    place: String((await require('../repositories/companySettingsRepository').companyValue('agreement_place')) || '').trim(), option: optionOf(a),
    agreement_dated: a.agreement_signed_on ? ymd(a.agreement_signed_on) : '',
  };
}

/**
 * Everything the template needs, and what is missing.
 * input (mockup 5): effective_on (Agreement starts on), place (Place of signing); for the Addendum agreement_no /
 * agreement_dated when the app has no agreement of his on file.
 */
async function values(a, kind, input = {}, today = null) {
  today = today || todayIst();
  const option = optionOf(a);
  const missing = [];
  const need = (v, what) => {
    const t = String(v ?? '').trim();
    if (t === '') missing.push(what);
    return t;
  };
  const settingsRepo = require('../repositories/companySettingsRepository');
  const c = async (k) => String((await settingsRepo.companyValue(k)) || '').trim();
  const brand = await require('./associateBrands').forAssociate(a);
  const brandName = need(brand && brand.name, "The associate's brand — choose it on this page (Brand)");
  const brandSite = String((brand && brand.website) || '').trim(); // optional (owner 4 Dec 2026): without it the header line ends after the brand line
  const existing = await existingNumber(Number(a.id));
  let number;
  let effective;
  let dated = '';
  if (kind === 'addendum') {
    number = need(existing ? existing.no : (input.agreement_no || ''), 'The number of the agreement he signed — type it in the form');
    dated = need(existing ? existing.effective_on : ((a.agreement_signed_on ? ymd(a.agreement_signed_on) : '') || input.agreement_dated || ''),
      'The date of the agreement he signed — type it in the form, or record it on the associate (Agreement signed on)');
    effective = today;
  } else {
    number = existing ? existing.no : await nextNumber(prefixOf(brand), today.slice(0, 4));
    effective = await defaultEffective(a, today);
  }
  if (/^\d{4}-\d{2}-\d{2}$/.test(String(input.effective_on || ''))) effective = String(input.effective_on);
  const india = (a.based_in || 'india') === 'india';
  const country = String(a.country || '').trim() || (india ? 'India' : '');
  const gstin = String(a.gstin || '').trim();
  const gstinShown = !isPlaceholder(gstin) ? gstin : (india && (await hasDocument(Number(a.id), 'gst')) ? `GST certificate${NO_NUMBER}` : 'Not registered');
  const commission = require('./associateCommission');
  const settings = await commission.settings();
  const payDay = settings.run === 'weekly' ? `Every ${commission.WEEKDAYS[settings.day]}`
    : (settings.last_day ? 'Last day of each month' : `${commission.ordinal(Number(settings.day))} of each month`);
  const cutoff = settings.run === 'monthly' && settings.cutoff_day > 0 ? `${commission.ordinal(Number(settings.cutoff_day))} of the month` : 'None — paid in the next payout';
  const md = need(await c('md_name'), "Managing Director's name — Settings › Company (md_name)");
  const mdTitle = need(await c('md_title'), "Managing Director's title — Settings › Company (md_title)");
  const place = String(input.place || '').trim() !== '' ? String(input.place).trim() : await c('agreement_place');
  const texts = {
    '[SC/ASA/YYYY/NNN]': number,
    '[Bengaluru, Karnataka, India]': need(place, 'Place of signing — type it in the form (default: Settings › Company, agreement_place)'),
    '[DD Month YYYY]': longDate(effective),
    '[Agreement dated]': dated !== '' ? longDate(dated) : '',
    '[StoneCrest International]': brandName,
    '[stonecrestinternational.com]': brandSite,
    '[Registered office address]': need(await c('registered_office'), 'Registered office — Settings › Company'),
    '[Corporate office address]': (await c('corporate_office')) || (await c('registered_office')),
    '[CIN]': need(require('./setupChecklist').isPlaceholder('cin', await c('cin')) ? '' : await c('cin'), 'CIN — Settings › Company (cin): enter the real CIN'),
    '[GSTIN]': need(await c('gstin'), 'Company GSTIN — Settings › Company'),
    '[notices e-mail address]': need(await c('email'), 'Company e-mail — Settings › Company'),
    '[+91-0000000000]': need(await c('phone'), 'Company phone — Settings › Company'),
    '[Name — Designation]': `${md} — ${mdTitle}`,
    '[Managing Director]': md,
    '[Founder & Managing Director]': mdTitle,
    '[Associate full legal name as per ID]': need(a.name, "The associate's full legal name — Edit associate"),
    '[Full residential address]': need(a.address, "The associate's address — his Profile in the portal, or Edit associate"),
    '[India / Country]': need(country, "The associate's country — Edit associate"),
    '[Passport / National ID / Aadhaar — number]': need(await idDocument(Number(a.id)), "The associate's ID proof — KYC documents on this page"),
    // Owner 4 Dec 2026 (confirmed twice): abroad, the line reads "Tax ID: <his tax ID or None given>" (cleanXml relabels it).
    // D-502: a PAN card on file without its number prints "PAN card — copy provided, number not available".
    '[PAN]': india ? (!isPlaceholder(String(a.pan || '')) ? String(a.pan).trim()
      : ((await hasDocument(Number(a.id), 'pan')) ? `PAN card${NO_NUMBER}` : need('', "The associate's PAN — KYC documents on this page"))) : (String(a.tax_id || '').trim() !== '' ? String(a.tax_id).trim() : 'None given'),
    // D-502: a GST certificate on file without its number prints "GST certificate — copy provided, number not available" and he is "registered".
    '[GSTIN / Not registered]': gstinShown,
    '[registered / not registered]': gstinShown !== 'Not registered' ? 'registered' : 'not registered',
    '[Associate e-mail]': need(a.email, "The associate's e-mail — Edit associate"),
    '[Associate phone]': need(a.phone, "The associate's phone — Edit associate"),
    '[Code]': need(a.personal_code, "The associate's personal code — Personal code on this page"),
    '[None / details]': 'None',
    '[No expiry / DD Month YYYY]': a.agreement_ends_on ? longDate(a.agreement_ends_on) : 'No expiry',
    '[6]': String(await require('./associateService').protectionMonths()),
    '[30]': String(await require('./priceRequestService').validDays(a)),
    '[Last day of each month]': payDay,
    '[the Working Day before]': settings.holiday_rule === 'after' ? 'the next Working Day' : 'the Working Day before',
    '[20th of the month]': cutoff,
    '[USD 100]': `USD ${Number(settings.abroad_min_usd).toFixed(2).replace(/\.?0+$/, '')}`,
  };
  if (option === 2) {
    const p = await rateCard().currentPeriod(a);
    texts['[First-Order Rate]'] = rateCard().pct(Number((p && p.first_pct) || 0));
    texts['[Repeat-Order Rate]'] = rateCard().pct(Number((p && p.repeat_pct) || 0));
    texts['[Earning months]'] = String(Number((p && p.earning_months) || 0));
    texts['[Agreement months]'] = String(p ? rateCard().monthsBetween(p.starts_on, p.ends_on) : 0);
  } else {
    texts[LADDER_PLACEHOLDER] = await ladderText(a);
    texts['[4]'] = String((await require('./associateTopRate').targetFor(a))[0]);
    texts['[₹13,00,000]'] = `₹${require('../helpers/moneyFormat').indian(await require('./associateRules').minOrderInr(Number(a.id)), 0)}`;
    texts['[15]'] = String(await require('./associateRules').groupDays(Number(a.id)));
  }
  return { texts, missing: [...new Set(missing)], number, effective_on: effective };
}

/**
 * Owner 4 Dec 2026 (confirmed twice): a generated copy carries no template instructions — the "Yellow fields …"
 * sentence, the "Fields marked * …" line and the red "*" marks go; without a brand website the " · [website]" goes.
 */
function cleanXml(xml, hasWebsite, abroad = false) {
  let out = xml;
  if (abroad) { // owner 4 Dec 2026 (confirmed twice): Tax ID, no GSTIN line, "not registered for GST in India"
    out = out.split('>PAN (if resident in India):<').join('>Tax ID:<');
    out = out.replace(/<w:p>(?:(?!<\/w:p>)[\s\S])*?GSTIN \(if registered\):(?:(?!<\/w:p>)[\s\S])*?<\/w:p>/g, '');
    out = out.split('<w:t xml:space="preserve"> for GST;</w:t>').join('<w:t xml:space="preserve"> for GST in India;</w:t>');
  }
  out = out.split(' Yellow fields are filled in for each Associate before the Agreement is issued.').join('');
  out = out.replace(/<w:p>(?:(?!<\/w:p>)[\s\S])*?Fields marked (?:(?!<\/w:p>)[\s\S])*?<\/w:p>/g, '');
  out = out.replace(/<w:r><w:rPr>(?:(?!<\/w:r>)[\s\S])*?<w:color w:val="C0392B"\/><\/w:rPr><w:t xml:space="preserve"> \*<\/w:t><\/w:r>/g, '');
  if (!hasWebsite) out = out.replace(/ · <\/w:t><\/w:r><w:r>(?:(?!<\/w:r>)[\s\S])*?\[stonecrestinternational\.com\]<\/w:t><\/w:r>/g, '</w:t></w:r>');
  return out;
}

/** Fills word XML: each "[placeholder]" run gets its value and loses its yellow highlight. */
function fillXml(xml, texts) {
  let out = xml;
  for (const [placeholder, value] of Object.entries(texts)) {
    const needle = `<w:t xml:space="preserve">${esc(placeholder)}</w:t>`;
    const repl = `<w:t xml:space="preserve">${esc(value)}</w:t>`;
    let at;
    while ((at = out.indexOf(needle)) >= 0) {
      const rStart = out.lastIndexOf('<w:r>', at);
      const rEnd = out.indexOf('</w:r>', at);
      if (rStart < 0 || rEnd < 0) {
        out = out.slice(0, at) + repl + out.slice(at + needle.length);
        continue;
      }
      const run = out.slice(rStart, rEnd).split('<w:highlight w:val="yellow"/>').join('').split(needle).join(repl);
      out = out.slice(0, rStart) + run + out.slice(rEnd);
    }
  }
  return out;
}

/** The associate's own box under "FOR THE ASSOCIATE": Full Legal Name and Associate Code (the empty cell after each label). */
function fillSignatureBox(xml, name, code) {
  let out = xml;
  const blank = '<w:t xml:space="preserve"> </w:t>';
  for (const [label, value] of [['>Full Legal Name<', name], ['>Associate Code<', code]]) {
    const at = out.indexOf(label);
    if (at < 0) continue;
    const cell = out.indexOf('</w:tc>', at);
    const b = cell >= 0 ? out.indexOf(blank, cell) : -1;
    if (b >= 0) out = out.slice(0, b) + `<w:t xml:space="preserve">${esc(value)}</w:t>` + out.slice(b + blank.length);
  }
  return out;
}

/** Placeholders still in the XML ("[...]" in a run of its own) — none may remain in a generated copy. */
function leftovers(xml) {
  return [...new Set([...xml.matchAll(/<w:t xml:space="preserve">(\[[^<\]]{1,120}\])<\/w:t>/g)].map((m) => unesc(m[1])))];
}

function templatePath(kind, option, signature) {
  const file = ((FILES[kind] || {})[option] || {})[signature];
  const src = file ? path.join(String(env.storageBasePath()).replace(/\/+$/, ''), 'assets', 'reference_library', file) : '';
  return file && fs.existsSync(src) ? src : null;
}

/** Builds the filled Word file: { buffer, number, effective_on } or { missing: [...] } / { error }. */
async function build(a, kind, signature, input = {}) {
  const option = optionOf(a);
  if (kind === 'addendum' && option !== 1) return { error: 'The Addendum is for associates on Option 1 (the ladder). An associate on Option 2 signs the Option 2 Agreement.' };
  const src = templatePath(kind, option, signature);
  if (!src) return { error: `The template is missing from the Reference Library (upload ${((FILES[kind] || {})[option] || {})[signature] || '?'}).` };
  const v = await values(a, kind, input);
  if (v.missing.length) return { missing: v.missing };
  const uploaded = signature === 'images' ? await uploadedImages() : null;
  if (uploaded && uploaded.error) return { error: uploaded.error };
  const zip = await JSZip.loadAsync(fs.readFileSync(src));
  let left = [];
  for (const name of Object.keys(zip.files)) {
    if (name === 'word/document.xml' || /^word\/(footer|header)\d*\.xml$/.test(name)) {
      let xml = fillXml(cleanXml(await zip.file(name).async('string'), v.texts['[stonecrestinternational.com]'] !== '', (a.based_in || 'india') !== 'india'), v.texts);
      if (name === 'word/document.xml') xml = fillSignatureBox(xml, String(a.name), String(a.personal_code || ''));
      left = left.concat(leftovers(xml));
      zip.file(name, xml);
    }
  }
  if (left.length) return { error: `The template still has fields the app does not know: ${[...new Set(left)].join(', ')}.` };
  // Owner 5 Dec 2026 (confirm 1 and confirm 2): "with seal and signature images" prints the pictures uploaded in the app,
  // never pictures kept inside the template — replaced after the fill, before the watermark.
  if (uploaded) {
    const put = await putImages(zip, uploaded);
    if (put) return { error: put };
  }
  await require('./associateDocWatermark').addToDocx(zip, await require('./documentGenerationService').finalWatermark()); // D-501: the Final watermark on every page
  return { buffer: await zip.generateAsync({ type: 'nodebuffer', compression: 'DEFLATE' }), number: v.number, effective_on: v.effective_on };
}

/**
 * Owner 5 Dec 2026 (confirm 1 and confirm 2): the pictures of the "images" templates, by media part (the logo,
 * word/media/image1.jpg, stays). The templates hold sample pictures only; build() puts the uploaded ones in their place.
 */
const IMAGE_PARTS = {
  'word/media/image2.jpg': 'seal',
  'word/media/image3.png': 'signature',
  'word/media/image4.jpg': 'designation_seal',
};
const IMAGE_LABELS = {
  seal: 'the company seal',
  signature: "the Managing Director's signature",
  designation_seal: "the Managing Director's designation seal",
};

/**
 * The pictures uploaded in the app that an agreement "with seal and signature images" prints: the active company seal
 * (Settings › Documents › Assets, as on every document) and the default signature and designation seal of the default
 * signatory (Signatories › Default signatory — the Managing Director named by md_name, who signs the agreement; the same
 * person documents fall back to). Returns { kind: { path, mime } } or { error }.
 */
async function uploadedImages() {
  const out = {};
  const seal = await require('../repositories/assetRepository').findActiveByType('seal');
  if (seal && seal.server_path && fs.existsSync(seal.server_path)) out.seal = { path: seal.server_path, mime: seal.mime_type || '' };
  const userId = await require('../repositories/signatoryRepository').globalDefaultSignatoryUserId();
  if (userId !== null && userId !== undefined) {
    for (const kind of ['signature', 'designation_seal']) {
      const row = await db.queryOne(`SELECT server_path, mime_type FROM user_signature_assets
        WHERE user_id = :u AND asset_kind = :k AND is_active = 1 ORDER BY is_default_for_kind DESC, id DESC LIMIT 1`, { u: Number(userId), k: kind });
      if (row && row.server_path && fs.existsSync(row.server_path)) out[kind] = { path: row.server_path, mime: row.mime_type || '' };
    }
  }
  const missing = Object.keys(IMAGE_LABELS).filter((k) => !out[k]).map((k) => IMAGE_LABELS[k]);
  if (missing.length) return { error: `Upload ${missing.join(', ')} first (Settings › Documents › Assets / Signatories › People & signatures) — the agreement with seal and signature images uses them.` };
  return out;
}

/** The picture type from its first bytes: 'png', 'jpg', 'gif', 'webp' or null. */
function imageExt(buf) {
  if (buf.length >= 8 && buf.slice(0, 8).equals(Buffer.from([0x89, 0x50, 0x4e, 0x47, 0x0d, 0x0a, 0x1a, 0x0a]))) return 'png';
  if (buf.length >= 3 && buf[0] === 0xff && buf[1] === 0xd8 && buf[2] === 0xff) return 'jpg';
  if (buf.length >= 6 && ['GIF87a', 'GIF89a'].includes(buf.slice(0, 6).toString('latin1'))) return 'gif';
  if (buf.length >= 12 && buf.slice(0, 4).toString('latin1') === 'RIFF' && buf.slice(8, 12).toString('latin1') === 'WEBP') return 'webp';
  return null;
}

/**
 * Puts the uploaded pictures in place of the template's media parts. Each part keeps its name; a picture of another type
 * gets the same name with its own extension (word/_rels and [Content_Types].xml follow). Node has no image library, so a
 * WebP or GIF is kept as it is with its own extension and content type (PHP turns them into PNG). Returns null or the reason.
 */
async function putImages(zip, images) {
  let types = await zip.file('[Content_Types].xml').async('string');
  const rels = {};
  for (const n of Object.keys(zip.files)) {
    if (/^word\/_rels\/[^/]+\.rels$/.test(n)) rels[n] = await zip.file(n).async('string');
  }
  for (const [part, kind] of Object.entries(IMAGE_PARTS)) {
    if (!zip.file(part)) return `The template has no ${IMAGE_LABELS[kind]} picture to replace (${part}).`;
    const data = fs.readFileSync(images[kind].path);
    const ext = imageExt(data);
    if (!ext) return `The uploaded ${IMAGE_LABELS[kind].slice(4)} is not a PNG, JPEG, WebP or GIF picture — upload it again.`;
    const partExt = part.split('.').pop().toLowerCase();
    if ((partExt === 'jpeg' ? 'jpg' : partExt) === ext) {
      zip.file(part, data, { createFolders: false });
      continue;
    }
    const newPart = part.slice(0, -partExt.length) + ext;
    zip.remove(part);
    zip.file(newPart, data, { createFolders: false });
    const oldT = part.slice('word/'.length);
    const newT = newPart.slice('word/'.length);
    for (const n of Object.keys(rels)) rels[n] = rels[n].split(`Target="${oldT}"`).join(`Target="${newT}"`);
    types = types.split(`PartName="/${part}"`).join(`PartName="/${newPart}"`);
    if (!types.includes(`Extension="${ext}"`)) {
      types = types.replace('<Default ', `<Default Extension="${ext}" ContentType="image/${ext === 'jpg' ? 'jpeg' : ext}"/><Default `);
    }
  }
  for (const [n, x] of Object.entries(rels)) zip.file(n, x);
  zip.file('[Content_Types].xml', types);
  return null;
}

/** Records the generated copy (and so the number in the series). */
/** fileId — D-459: the copy kept when it is sent to his portal for signing (sent_to_portal_at = now). */
/** fileId: the kept copy (D-475: every generated copy is kept); sent: true = shown in his portal now, null = the D-459 rule (sent when a file is kept). */
async function record(a, kind, signature, format, number, effectiveOn, userId, fileId = null, sent = null) {
  const shown = sent === null ? fileId !== null : !!sent;
  const res = await db.execute(`INSERT INTO associate_agreement_documents (associate_id, kind, option_no, signature, file_format, agreement_no, effective_on, generated_by, file_id, sent_to_portal_at)
                    VALUES (:a, :k, :o, :s, :f, :n, :e, :u, :fid, ${shown ? 'NOW()' : 'NULL'})`, { a: Number(a.id), k: kind, o: optionOf(a), s: signature, f: format, n: number, e: effectiveOn, u: userId, fid: fileId });
  return Number(res.insertId);
}

/** The footer line of the PDF (the Word file has it in its own footer). */
function pdfReference(kind, number) {
  return `${kind === 'addendum' ? `Addendum to the Associate Agreement · ${number} · Add.01` : `Associate Agreement · ${number} · Rev.00`} · Signature — NexaCrest: ________   Associate: ________`;
}

module.exports = { hasIdUpload, associateToDo,
  FILES, KINDS, SIGNATURES, FORMATS, LADDER_PLACEHOLDER, ladderText, optionOf, longDate, idDocument, isPlaceholder, hasDocument, NO_NUMBER, existingNumber, nextNumber, defaultEffective, preview,
  values, cleanXml, fillXml, fillSignatureBox, leftovers, templatePath, build, record, pdfReference,
  IMAGE_PARTS, uploadedImages, putImages, imageExt,
};
