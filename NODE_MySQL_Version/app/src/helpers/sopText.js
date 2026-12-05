'use strict';

/**
 * App redesign (owner "approve all", 5 Dec 2026, mockup a10): the SOP as staff read it in the app.
 * The markdown files keep their decision numbers (D-266 …) for traceability; only the page shown in
 * the app leaves them out:
 *   - a bracket that only cites decisions — "(owner decision D-266, 7 Nov 2026)", "(D-280 / D-281)" — goes;
 *   - a bracket that also says something keeps its words — "(SWIFT / UTR; rule D-212)" → "(SWIFT / UTR)";
 *   - a decision number left in a heading or after a comma / dash goes;
 *   - a permission key in backticks (`manage_orders`) becomes the permission's own name when it has one.
 * A chapter page also gets an "On this page" list of its ## headings (each heading gets an id).
 * Mirrors PHP App\Helpers\SopText (tests compare both on the same sample text).
 */

const MONTHS = 'Jan|Feb|Mar|Apr|May|Jun|Jul|Aug|Sep|Oct|Nov|Dec';

/** One decision reference: "owner decision D-245 P2", "rule D-212", "D-382 – D-385, D-389", "D-257 Phase 5". */
const DEC = "(?:(?:owner(?:'s)?[ \\t]+)?(?:decisions?|rule)[ \\t]+)?D-\\d+[a-z]?(?:[ \\t]*(?:Phase|phase|P|point)[ \\t]*\\d+[a-z]?)?(?:[ \\t]*(?:[,–—\\/&]|-|to|and)[ \\t]*D-\\d+[a-z]?(?:[ \\t]*(?:Phase|phase|P)[ \\t]*\\d+[a-z]?)?)*";
const DATE = `\\d{1,2}[ \\t]+(?:${MONTHS})[a-z]*\\.?[ \\t]+\\d{4}`;

/** Words that say nothing once the decision number and its date are gone. */
const GLUE = new Set(['owner', "owner's", 'decision', 'decisions', 'rule', 'since', 'see', 'per', 'cf', 'and', 'the', 'from', 'under', 'by', 'on', 'of', 'made', 'also', 'changed', 'choices']);

/** Takes decision numbers (and a date written right next to one) out of one line and tidies the separators. */
function removeInline(text) {
  const sep = '\\s*(?:[,;:]|—|–|-)?\\s*(?:(?:since|see|per|under|by)[ \\t]+)?';
  let t = text
    .replace(new RegExp(`^([ \\t]*(?:#+[ \\t]+)?)(?:${DATE}[ \\t]*,[ \\t]*)?${DEC}(?:[ \\t]*,[ \\t]*${DATE})?[ \\t]*[:,;—–-][ \\t]*`, 'gmu'), '$1')
    .replace(new RegExp(`${sep}(?:${DATE}[ \\t]*,[ \\t]*)?${DEC}(?:[ \\t]*,[ \\t]*${DATE})?(?=[ \\t]*(?:[,;:.)*]|—|–|$))`, 'gmu'), '')
    .replace(new RegExp(`(?:${DATE}[ \\t]*,[ \\t]*)?${DEC}(?:[ \\t]*,[ \\t]*${DATE})?[ \\t]*[:,;—–-]?[ \\t]*`, 'gu'), '');
  t = t
    .replace(/\([ \t]*[,;:—–-][ \t]*/gu, '(')
    .replace(/\s*[,;:—–-]?\s*\)/gu, ')')
    .replace(/\([ \t]*\)/gu, '')
    .replace(/[ \t]+([,;.:])/gu, '$1')
    .replace(/([,;])(?:[ \t]*[,;])+/gu, '$1')
    .replace(/\*\*[ \t]*\*\*/gu, '')
    .replace(/(?<=\S)[ \t]{2,}(?=\S)/gu, ' ');
  return t;
}

/** Leaves out decision references from a piece of markdown (see the note at the top). */
function stripDecisionRefs(input) {
  let text = String(input);
  if (!/\bD-\d/.test(text)) return text;
  // 1. "**Since D-471** two tabs" → "Two tabs".
  const bold = `\\*\\*(?:Since|since|Per|per|Under|under|From|from)[ \\t]+${DEC}(?:[ \\t]*\\([^()]*\\))?\\*\\*`;
  text = text.replace(new RegExp(`^([ \\t]*(?:[-*>][ \\t]+)?)${bold}[ \\t]*([a-z])`, 'gmu'), (m, lead, ch) => lead + ch.toUpperCase());
  text = text.replace(new RegExp(`[ \\t]*${bold}`, 'gu'), '');
  // 2. Brackets that cite a decision (a bracket may run over two lines).
  const decRe = new RegExp(DEC, 'gu');
  const dateRe = new RegExp(DATE, 'gu');
  text = text.replace(/((?:[ \t]*\n)?[ \t]*)\(([^()]*\bD-\d+[^()]*)\)(?=([,.;:)]?))/gu, (m, lead, inner) => {
    const rest = inner.replace(decRe, ' ').replace(dateRe, ' ');
    const words = rest.toLowerCase().split(/[^\p{L}\p{N}₹%*`"'_]+/u).filter((w) => w !== '' && !GLUE.has(w));
    if (words.length === 0) return ''; // the text either side keeps its own space
    return `${lead}(${removeInline(inner).replace(/^[\s,;:—–-]+|[\s,;:—–-]+$/gu, '')})`;
  });
  // 3. A decision number still in a line (a heading, after a comma or dash, inside a longer bracket).
  return text.split('\n').map((line) => (/\bD-\d/.test(line) ? removeInline(line) : line)).join('\n');
}

/**
 * The markdown as staff read it: decision references out, permission keys in words.
 * Text inside ``` fences is left alone. permissionNames: { permission_key: name }.
 */
function cleanMarkdown(markdown, permissionNames = {}) {
  const parts = String(markdown).replace(/\r\n|\r/g, '\n').split(/(^[ \t]*```[^\n]*\n[\s\S]*?^[ \t]*```[^\n]*$)/mu);
  const hasNames = Object.keys(permissionNames).length > 0;
  return parts.map((part, i) => {
    if (i % 2 === 1) return part; // a fenced block
    let p = stripDecisionRefs(part);
    if (hasNames) {
      p = p.replace(/`([a-z][a-z0-9_]*)`/g, (m, key) => (Object.prototype.hasOwnProperty.call(permissionNames, key) ? permissionNames[key] : m));
    }
    return p;
  }).join('');
}

const ENTITIES = { amp: '&', lt: '<', gt: '>', quot: '"', apos: "'", nbsp: ' ' };
function decodeEntities(s) {
  return String(s).replace(/&(#x[0-9a-f]+|#\d+|[a-z]+);/gi, (m, e) => {
    if (e[0] === '#') return String.fromCodePoint(e[1].toLowerCase() === 'x' ? parseInt(e.slice(2), 16) : parseInt(e.slice(1), 10));
    return Object.prototype.hasOwnProperty.call(ENTITIES, e.toLowerCase()) ? ENTITIES[e.toLowerCase()] : m;
  });
}

function stripTags(s) {
  return String(s).replace(/<[^>]*>/g, '');
}

/** GitHub-style anchor of a heading: "Finding your way around" → "finding-your-way-around". */
function slug(text) {
  return decodeEntities(stripTags(text)).trim().toLowerCase()
    .replace(/[^\p{L}\p{N}\s_-]/gu, '')
    .replace(/\s/gu, '-');
}

function escapeAttr(s) {
  return String(s).replace(/&/g, '&amp;').replace(/"/g, '&quot;').replace(/'/g, '&#039;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
}

/**
 * Gives every <h2>/<h3> an id (GitHub-style, so links like 00-getting-started#finding-your-way-around
 * keep working) and lists the <h2> headings for "On this page". Returns { html, toc: [{ id, text }] }.
 */
function withHeadingIds(html) {
  const seen = new Set();
  const toc = [];
  const out = String(html).replace(/<(h[23])>([\s\S]*?)<\/\1>/gu, (m, tag, inner) => {
    const base = slug(inner);
    if (base === '') return m;
    let id = base;
    let n = 0;
    while (seen.has(id)) id = `${base}-${++n}`;
    seen.add(id);
    if (tag === 'h2') toc.push({ id, text: decodeEntities(stripTags(inner)).trim() });
    return `<${tag} id="${escapeAttr(id)}">${inner}</${tag}>`;
  });
  return { html: out, toc };
}

/** The SOP index's own text: no first heading (the page has its own), no old "Menu paths" note. */
function indexMarkdown(markdown) {
  return String(markdown)
    .replace(/^\s*# [^\n]*\n/u, '')
    // The "Menu paths (11 Nov 2026) … 13 entries" note describes an old menu: left out (the file keeps it).
    .replace(/^> \*\*Menu paths[^\n]*(?:\n>[^\n]*)*\n?/gmu, '');
}

function listTables(html) {
  return String(html).split('<table>').join('<table class="list">');
}

/**
 * A chapter's name in the list, numbered one way: "Stage 1 · Enquiry & Quotation", "Departments, …",
 * "Overview & Permissions" (CA chapters sit under their own heading, so the "CA / Accounting —" prefix goes).
 */
function chapterLabel(slugValue, title) {
  const t = String(title).trim();
  const m = t.match(/^Stage\s+(\d+)\s*[—–-]\s*(.+)$/u);
  if (m) return `Stage ${m[1]} · ${m[2].trim()}`;
  return t.replace(/^CA\s*\/\s*Accounting\s*[—–-]\s*/u, '').replace(/^(?:CA-)?\d+\s*(?:[—–.-]\s*)/u, '').trim();
}

/** Which fold a chapter sits in on the SOP index. */
function group(slugValue) {
  const s = String(slugValue);
  if (s.startsWith('ca-')) return 'ca';
  if (s.startsWith('00-')) return 'start';
  if (/^0[1-9]-stage/.test(s)) return 'stages';
  return 'modules';
}

/** fold key => title, in the order shown. */
const GROUPS = {
  start: 'Start here',
  stages: 'Order stages 1–9',
  modules: 'Admin, associates, pricing and other modules',
  ca: 'CA / Accounting',
};

module.exports = { stripDecisionRefs, cleanMarkdown, slug, withHeadingIds, indexMarkdown, listTables, chapterLabel, group, GROUPS };
