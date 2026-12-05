'use strict';

/**
 * Settings audit s4 (owner "approve all", 5 Dec 2026): Settings › Lists › Dropdown lists shows
 * every list by a plain name (as D-332 did for settings); the technical list_key stays only
 * as small grey text for support. A key not listed falls back to a readable form of its
 * name. The example is the placeholder of the list's "Add an option" box. Same wording in
 * the PHP stack (App\Helpers\DropdownListLabels) — the parity test compares the two.
 */

/** list_key => [plain name, example for "Add an option"] */
const LISTS = {
  agreement_type: ['Agreement type', 'Distribution Agreement'],
  container_type: ['Container type', '20ft Flat Rack'],
  coo_type: ['Certificate of origin type', 'GSP Form A'],
  dimensional_tolerance: ['Dimensional tolerance', '±1.5 mm'],
  dispute_status: ['Dispute status', 'Awaiting buyer reply'],
  export_benefit_scheme: ['Export benefit scheme', 'Advance Authorisation'],
  gst_rate: ['GST rate (%)', '3'],
  package_type: ['Packing type', 'Steel-strapped bundle'],
  rbi_purpose_code: ['RBI purpose code', 'P0101'],
  received_from: ['File received from', 'Surveyor'],
  supplier_type: ['Supplier type', 'Stone Yard'],
  surface_finish: ['Surface finish', 'Antique — added at no price change'],
  unit: ['Unit of measure', 'Running metre'],
};

function has(key) {
  return Object.prototype.hasOwnProperty.call(LISTS, key);
}

function humanise(key) {
  const t = String(key).replace(/_/g, ' ').replace(/\s+/g, ' ').trim();
  return t.charAt(0).toUpperCase() + t.slice(1);
}

function name(key) {
  return has(key) ? LISTS[key][0] : humanise(key);
}

/** The placeholder of the list's "Add an option" box. */
function addPlaceholder(key) {
  return `Add an option, e.g. ${has(key) ? LISTS[key][1] : 'New option name'}`;
}

/** The lists in the order of their plain names (A to Z), as a new object. */
function sortLists(grouped) {
  const keys = Object.keys(grouped).sort((a, b) => {
    const x = name(a).toLowerCase();
    const y = name(b).toLowerCase();
    return x < y ? -1 : (x > y ? 1 : 0);
  });
  const out = {};
  for (const k of keys) out[k] = grouped[k];
  return out;
}

module.exports = { LISTS, humanise, name, addPlaceholder, sortLists };
