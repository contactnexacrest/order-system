'use strict';

/**
 * Owner decision D-451 (3 Dec 2026): the associate agreement as a PDF. The PDF is made from the SAME filled Word file
 * (one source — the Word copy and the PDF can never differ): the Word XML that build_associate_agreement.py writes
 * (tables, shaded cells, paragraphs, bold / italic / coloured runs, images, page breaks) is turned into plain HTML and
 * printed by the app's PDF renderer (Chromium here, dompdf in PHP) with the running footer "<agreement no.> · Page n of N".
 * Only the structures the generator writes are handled. Owner 4 Dec 2026 (confirmed twice): professional page flow —
 * a clause section flows across pages with its heading kept beside its first clauses, a heading bar stays with what
 * follows it, and a table's heading row repeats on the next page. Port of PHP App\Services\AssociateAgreementPdf.
 */
const JSZip = require('jszip');

const EMU_PER_PT = 12700;
const escHtml = (s) => String(s).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;').replace(/'/g, '&#039;');
const decodeXml = (s) => String(s).replace(/&lt;/g, '<').replace(/&gt;/g, '>').replace(/&quot;/g, '"').replace(/&apos;/g, "'").replace(/&#39;/g, "'").replace(/&amp;/g, '&');
const twipsToPt = (v) => `${(parseInt(v, 10) / 20).toFixed(2).replace(/\.?0+$/, '')}pt`;
const round = (v, d) => require('../helpers/money').phpRound(v, d); // the same as PHP round() (HNT-L01)

/** watermark — D-501: the Final watermark (documentGenerationService.finalWatermark()) on every page. */
async function htmlFromDocx(buffer, watermark = null) {
  const wm = require('./documentGenerationService').watermarkHtml(watermark);
  const zip = await JSZip.loadAsync(buffer);
  const xml = await zip.file('word/document.xml').async('string');
  const relsFile = zip.file('word/_rels/document.xml.rels');
  const rels = relsFile ? await relsFile.async('string') : '';
  const images = {};
  for (const m of rels.matchAll(/<Relationship [^>]*Id="([^"]+)"[^>]*Target="(media\/[^"]+)"/g)) {
    const f = zip.file(`word/${m[2]}`);
    if (f) {
      const ext = m[2].split('.').pop().toLowerCase();
      images[m[1]] = `data:image/${ext === 'jpg' ? 'jpeg' : ext};base64,${(await f.async('nodebuffer')).toString('base64')}`;
    }
  }
  const b = xml.match(/<w:body>([\s\S]*)<\/w:body>/);
  const body = (b ? b[1] : xml).replace(/<w:sectPr[\s\S]*?<\/w:sectPr>/g, '');
  // Blocks in order. A heading bar is kept on the same page as what follows it; a long clause section flows
  // across pages with its heading kept beside its first clauses (no heading alone at the bottom of a page).
  const strip = (x) => x.replace(/<[^>]+>/g, '');
  const blocks = [];
  for (const m of body.matchAll(/<w:tbl[ >][\s\S]*?<\/w:tbl>|<w:p[ >][\s\S]*?<\/w:p>|<w:p\/>/g)) {
    if (m[0].startsWith('<w:tbl')) blocks.push(tableBlock(m[0], images));
    else blocks.push({ html: paragraph(m[0], images), bar: false, len: strip(m[0]).length, spacer: strip(m[0]).trim() === '' });
  }
  let html = '';
  for (let i = 0; i < blocks.length; i += 1) {
    const b = blocks[i];
    if (b.bar) {
      let j = i + 1;
      let glue = '';
      while (j < blocks.length && blocks[j].spacer) { glue += blocks[j].html; j += 1; }
      if (j < blocks.length && blocks[j].len < 1800) { // bar + a short block: one unbreakable unit
        html += `<div class="keep">${b.html}${glue}${blocks[j].html}</div>`;
        i = j;
        continue;
      }
      if (j < blocks.length && blocks[j].head !== undefined) { // bar + the first rows of a long table
        html += `<div class="keep">${b.html}${glue}${blocks[j].head}</div>${blocks[j].tail}`;
        i = j;
        continue;
      }
    }
    html += b.html;
  }
  return '<!DOCTYPE html><html><head><meta charset="UTF-8"><style>'
    + '@page { size: A4; margin: 12.7mm 15mm 18mm 15mm; }'
    + 'body { font-family: Aptos, Carlito, Calibri, sans-serif; font-size: 9pt; color: #000; margin: 0; }'
    + 'table { border-collapse: collapse; width: 100%; page-break-inside: auto; } tr { page-break-inside: avoid; }'
    + 'td { vertical-align: top; } p { margin: 0; line-height: 1.25; } .pb { page-break-before: always; height: 0; }'
    + '.keep { page-break-inside: avoid; break-inside: avoid; } thead { display: table-header-group; }'
    + wm.style + `</style></head><body>${wm.html}${html}</body></html>`;
}

/** A table as a block: a one-column "section" (heading row + clauses) becomes flowing boxes; a heading bar is marked. */
function tableBlock(tbl, images) {
  const grid = [...tbl.matchAll(/<w:gridCol w:w="(\d+)"\/>/g)].map((m) => m[1]);
  const rows = tbl.match(/<w:tr[ >][\s\S]*?<\/w:tr>|<w:tr>[\s\S]*?<\/w:tr>/g) || [];
  const len = tbl.replace(/<[^>]+>/g, '').length;
  const navy = (tr) => /w:fill="17233A"/i.test(tr);
  if (grid.length === 1) {
    if (rows.length === 1 && navy(rows[0])) return { html: table(tbl, images), bar: true, len, spacer: false }; // a heading bar on its own
    if (rows.length === 2 && navy(rows[0])) { // a clause section: heading + its clauses
      const pr = tbl.match(/<w:tblPr>[\s\S]*?<\/w:tblPr>/);
      const head = table(`<w:tbl>${pr ? pr[0] : ''}<w:tblGrid>${grid.map((w) => `<w:gridCol w:w="${w}"/>`).join('')}</w:tblGrid>${rows[0]}</w:tbl>`, images);
      const ps = rows[1].replace(/<w:tcPr>[\s\S]*?<\/w:tcPr>/, '').match(/<w:p[ >][\s\S]*?<\/w:p>|<w:p\/>/g) || [];
      const paras = ps.map((p) => paragraph(p, images));
      const f = rows[1].match(/w:fill="([0-9A-Fa-f]{6})"/);
      const fill = f ? f[1] : 'F9FAFB';
      const box = (inner, extra) => `<div style="background:#${fill};border:0.5pt solid #D0D8E4;border-top:none;padding:3pt 8pt;${extra}">${inner}</div>`;
      const first = paras.slice(0, 2).join('');
      const rest = paras.slice(2).join('');
      return { html: `<div class="keep">${head}${box(first, rest === '' ? 'margin-bottom:0;' : 'border-bottom:none;padding-bottom:0;')}</div>${rest !== '' ? box(rest, 'padding-top:0;') : ''}`, bar: false, len, spacer: false };
    }
  }
  // A table with columns: its navy heading row repeats on each page; with a heading bar before it the first rows stay with the bar.
  const html = table(tbl, images);
  const out = { html, bar: false, len, spacer: false };
  if (rows.length > 3) {
    const cut = html.indexOf('</tr>', html.indexOf('</tr>', html.indexOf('</tr>') + 5) + 5);
    if (cut !== -1) {
      out.head = `${html.slice(0, cut + 5)}</table>`;
      out.tail = html.slice(0, html.indexOf('>') + 1) + html.slice(cut + 5);
    }
  }
  return out;
}

function table(tbl, images) {
  const tb = tbl.match(/<w:tblBorders>([\s\S]*?)<\/w:tblBorders>/);
  const noBorders = (tb ? tb[1] : '').includes('w:val="none"');
  const total = [...tbl.matchAll(/<w:gridCol w:w="(\d+)"\/>/g)].reduce((t, m) => t + parseInt(m[1], 10), 0) || 1;
  let out = '<table style="width:100%;table-layout:fixed">';
  const allRows = tbl.match(/<w:tr[ >][\s\S]*?<\/w:tr>|<w:tr>[\s\S]*?<\/w:tr>/g) || [];
  const cols = (tbl.match(/<w:gridCol /g) || []).length;
  allRows.forEach((tr, ri) => {
    const isHead = ri === 0 && cols > 1 && /w:fill="17233A"/i.test(tr) && allRows.length > 1;
    out += isHead ? '<thead><tr>' : '<tr>';
    for (const tc of tr.match(/<w:tc>[\s\S]*?<\/w:tc>/g) || []) {
      const cw = tc.match(/<w:tcW w:w="(\d+)"/);
      const w = cw ? parseInt(cw[1], 10) : 0;
      const cf = tc.match(/<w:shd [^>]*w:fill="([0-9A-Fa-f]{6})"/);
      const mt = tc.match(/<w:tcMar><w:top w:w="(\d+)"/);
      const ml = tc.match(/<w:left w:w="(\d+)" w:type="dxa"\/>/);
      const cellNoBorder = noBorders || tc.includes('<w:top w:val="nil"/>');
      const inner = tc.replace(/<w:tcPr>[\s\S]*?<\/w:tcPr>/, '');
      const content = (inner.match(/<w:p[ >][\s\S]*?<\/w:p>|<w:p\/>/g) || []).map((p) => paragraph(p, images)).join('');
      out += `<td style="width:${round(w / total * 100, 2)}%;background:#${cf ? cf[1] : 'FFFFFF'};padding:${mt ? twipsToPt(mt[1]) : '3pt'} ${ml ? twipsToPt(ml[1]) : '6pt'};${cellNoBorder ? 'border:none' : 'border:0.5pt solid #D0D8E4'}">${content}</td>`;
    }
    out += isHead ? '</tr></thead>' : '</tr>';
  });
  return `${out}</table>`;
}

function paragraph(p, images) {
  if (p.includes('<w:br w:type="page"/>')) return '<div class="pb"></div>';
  const pp = p.match(/<w:pPr>([\s\S]*?)<\/w:pPr>/);
  const ppr = pp ? pp[1] : '';
  const sb = ppr.match(/w:before="(\d+)"/);
  const sa = ppr.match(/w:after="(\d+)"/);
  let style = `margin:${sb ? twipsToPt(sb[1]) : '0'} 0 ${sa ? twipsToPt(sa[1]) : '0'} 0;`;
  const ind = ppr.match(/<w:ind w:left="(\d+)"(?: w:hanging="(\d+)")?/);
  if (ind) style += `padding-left:${twipsToPt(ind[1])};${ind[2] ? `text-indent:-${twipsToPt(ind[2])};` : ''}`;
  const jc = ppr.match(/<w:jc w:val="(\w+)"\/>/);
  if (jc) style += `text-align:${jc[1] === 'both' ? 'justify' : jc[1]};`;
  if (ppr.includes('<w:pBdr><w:top ')) style += 'border-top:0.75pt solid #000;padding-top:3pt;';
  const runs = (p.match(/<w:r>[\s\S]*?<\/w:r>|<w:r [^>]*>[\s\S]*?<\/w:r>/g) || []).map((r) => run(r, images)).join('');
  return `<p style="${style}">${runs === '' ? '&#8203;' : runs}</p>`;
}

function run(r, images) {
  const e = r.match(/r:embed="([^"]+)"/);
  if (e) {
    const ex = r.match(/<wp:extent cx="(\d+)" cy="(\d+)"/);
    const [cx, cy] = ex ? [parseInt(ex[1], 10), parseInt(ex[2], 10)] : [0, 0];
    return images[e[1]] ? `<img src="${images[e[1]]}" style="width:${round(cx / EMU_PER_PT, 1)}pt;height:${round(cy / EMU_PER_PT, 1)}pt">` : '';
  }
  const rp = r.match(/<w:rPr>([\s\S]*?)<\/w:rPr>/);
  const rpr = rp ? rp[1] : '';
  let css = '';
  if (rpr.includes('<w:b/>')) css += 'font-weight:bold;';
  if (rpr.includes('<w:i/>')) css += 'font-style:italic;';
  const c = rpr.match(/<w:color w:val="([0-9A-Fa-f]{6})"\/>/);
  if (c) css += `color:#${c[1]};`;
  const s = rpr.match(/<w:sz w:val="(\d+)"\/>/);
  if (s) css += `font-size:${parseInt(s[1], 10) / 2}pt;`;
  if (rpr.includes('<w:highlight w:val="yellow"/>')) css += 'background:#FFFF00;';
  let text = '';
  for (const t of r.matchAll(/<w:t(?: [^>]*)?>([\s\S]*?)<\/w:t>|<w:t\/>|<w:br\/>|<w:tab\/>/g)) {
    if (t[0] === '<w:br/>') text += '<br>';
    else if (t[0] === '<w:tab/>') text += '&nbsp;&nbsp;&nbsp;&nbsp;';
    else if (t[0] !== '<w:t/>') text += escHtml(decodeXml(t[1])).split('  ').join(' &nbsp;');
  }
  if (r.includes('<w:fldChar') || r.includes('<w:instrText')) return '';
  if (text === '') return '';
  return css === '' ? text : `<span style="${css}">${text}</span>`;
}

module.exports = { htmlFromDocx };
