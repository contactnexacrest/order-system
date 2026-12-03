'use strict';

/**
 * Owner decision D-451 (3 Dec 2026): the associate agreement as a PDF. The PDF is made from the SAME filled Word file
 * (one source — the Word copy and the PDF can never differ): the Word XML that build_associate_agreement.py writes
 * (tables, shaded cells, paragraphs, bold / italic / coloured runs, images, page breaks) is turned into plain HTML and
 * printed by the app's PDF renderer (Chromium here, dompdf in PHP) with the running footer "<agreement no.> · Page n of N".
 * Only the structures the generator writes are handled. Port of PHP App\Services\AssociateAgreementPdf.
 */
const JSZip = require('jszip');

const EMU_PER_PT = 12700;
const escHtml = (s) => String(s).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;').replace(/'/g, '&#039;');
const decodeXml = (s) => String(s).replace(/&lt;/g, '<').replace(/&gt;/g, '>').replace(/&quot;/g, '"').replace(/&apos;/g, "'").replace(/&#39;/g, "'").replace(/&amp;/g, '&');
const twipsToPt = (v) => `${(parseInt(v, 10) / 20).toFixed(2).replace(/\.?0+$/, '')}pt`;
const round = (v, d) => require('../helpers/money').phpRound(v, d); // the same as PHP round() (HNT-L01)

async function htmlFromDocx(buffer) {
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
  let html = '';
  for (const m of body.matchAll(/<w:tbl[ >][\s\S]*?<\/w:tbl>|<w:p[ >][\s\S]*?<\/w:p>|<w:p\/>/g)) {
    html += m[0].startsWith('<w:tbl') ? table(m[0], images) : paragraph(m[0], images);
  }
  return '<!DOCTYPE html><html><head><meta charset="UTF-8"><style>'
    + '@page { size: A4; margin: 12.7mm 15mm 18mm 15mm; }'
    + 'body { font-family: Aptos, Carlito, Calibri, sans-serif; font-size: 9pt; color: #000; margin: 0; }'
    + 'table { border-collapse: collapse; width: 100%; page-break-inside: auto; } tr { page-break-inside: avoid; }'
    + 'td { vertical-align: top; } p { margin: 0; line-height: 1.25; } .pb { page-break-before: always; height: 0; }'
    + `</style></head><body>${html}</body></html>`;
}

function table(tbl, images) {
  const tb = tbl.match(/<w:tblBorders>([\s\S]*?)<\/w:tblBorders>/);
  const noBorders = (tb ? tb[1] : '').includes('w:val="none"');
  const total = [...tbl.matchAll(/<w:gridCol w:w="(\d+)"\/>/g)].reduce((t, m) => t + parseInt(m[1], 10), 0) || 1;
  let out = '<table style="width:100%;table-layout:fixed">';
  for (const tr of tbl.match(/<w:tr[ >][\s\S]*?<\/w:tr>|<w:tr>[\s\S]*?<\/w:tr>/g) || []) {
    out += '<tr>';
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
    out += '</tr>';
  }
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
