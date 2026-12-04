'use strict';

/**
 * D-501 (owner 5 Dec 2026: "doesn't our agreement should have the watermark, like all other documents"; "can we use the same
 * watermark setting which we already have in our DB"; "yes payment advice too"; confirm 1 and confirm 2): the associate
 * agreement and Addendum (Word) carry the Final watermark of Settings › Watermarks on every page — Word's own diagonal text
 * watermark in the page header, centred, behind the text, in the setting's colour, transparency, angle and text.
 * A template-built Word file has no docx-library section, so the header part is added to the file here.
 * PHP twin: Services/AssociateDocWatermark.php (the same header, with the GD-drawn picture order Word copies use there).
 */
const REL_ID = 'rIdNxWatermark';

const esc = (v) => String(v).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');

/** The header part: Word's standard text watermark (shape type 136), or null when the watermark is off. */
function headerXml(wm) {
  if (!wm || !wm.enabled || !wm.text) return null;
  const color = /^#[0-9a-f]{6}$/i.test(String(wm.color || '')) ? wm.color : '#7a7a7a';
  const opacity = Math.max(0, Math.min(1, Number(wm.opacity ?? 0.15)));
  const rotation = (360 - Number(wm.angle ?? 45)) % 360;
  return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
    + '<w:hdr xmlns:o="urn:schemas-microsoft-com:office:office" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships" xmlns:v="urn:schemas-microsoft-com:vml" xmlns:w10="urn:schemas-microsoft-com:office:word" xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">'
    + '<w:p><w:r><w:pict>'
    + '<v:shapetype id="_x0000_t136" coordsize="21600,21600" o:spt="136" adj="10800" path="m@7,l@8,m@5,21600l@6,21600e">'
    + '<v:formulas><v:f eqn="sum #0 0 10800"/><v:f eqn="prod #0 2 1"/><v:f eqn="sum 21600 0 @1"/><v:f eqn="sum 0 0 @2"/><v:f eqn="sum 21600 0 @3"/>'
    + '<v:f eqn="if @0 @3 0"/><v:f eqn="if @0 21600 @1"/><v:f eqn="if @0 0 @2"/><v:f eqn="if @0 @4 21600"/><v:f eqn="mid @5 @6"/><v:f eqn="mid @8 @5"/>'
    + '<v:f eqn="mid @7 @8"/><v:f eqn="mid @6 @7"/><v:f eqn="sum @6 0 @5"/></v:formulas>'
    + '<v:path textpathok="t" o:connecttype="custom" o:connectlocs="@9,0;@10,10800;@11,21600;@12,10800" o:connectangles="270,180,90,0"/>'
    + '<v:textpath on="t" fitshape="t"/><o:lock v:ext="edit" text="t" shapetype="t"/></v:shapetype>'
    + `<v:shape id="NxWaterMarkObject" o:spid="_x0000_s2049" type="#_x0000_t136" style="position:absolute;margin-left:0;margin-top:0;width:470pt;height:52pt;rotation:${rotation};z-index:-251658240;mso-position-horizontal:center;mso-position-horizontal-relative:margin;mso-position-vertical:center;mso-position-vertical-relative:margin" o:allowincell="f" fillcolor="${esc(color)}" stroked="f">`
    + `<v:fill opacity="${opacity}"/><v:textpath style="font-family:&quot;Carlito&quot;;font-size:1pt;font-weight:bold" string="${esc(wm.text)}"/>`
    + '<w10:wrap anchorx="margin" anchory="margin"/></v:shape>'
    + '</w:pict></w:r></w:p></w:hdr>';
}

/** Adds the watermark header to every section of the open Word file (JSZip). Nothing is added when the watermark is off. */
async function addToDocx(zip, wm) {
  const hdr = headerXml(wm);
  if (!hdr) return;
  zip.file('word/header_nx_watermark.xml', hdr);
  const rels = await zip.file('word/_rels/document.xml.rels').async('string');
  if (!rels.includes(REL_ID)) {
    zip.file('word/_rels/document.xml.rels', rels.replace('</Relationships>', `<Relationship Id="${REL_ID}" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/header" Target="header_nx_watermark.xml"/></Relationships>`));
  }
  let types = await zip.file('[Content_Types].xml').async('string');
  if (!types.includes('/word/header_nx_watermark.xml')) {
    types = types.replace('</Types>', '<Override PartName="/word/header_nx_watermark.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.header+xml"/></Types>');
  }
  zip.file('[Content_Types].xml', types);
  let doc = await zip.file('word/document.xml').async('string');
  doc = doc.replace(/<w:headerReference w:type="default"[^>]*\/>/g, ''); // the template has none; never two
  doc = doc.replace(/(<w:sectPr(?:\s[^>]*)?>)/g, `$1<w:headerReference w:type="default" r:id="${REL_ID}"/>`);
  zip.file('word/document.xml', doc);
}

module.exports = { addToDocx, headerXml, REL_ID };
