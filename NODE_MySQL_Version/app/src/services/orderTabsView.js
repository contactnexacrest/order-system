'use strict';

/**
 * App audit (owner "approve all and fix all bugs too", 5 Dec 2026; mockup docs/mockups/2026-12-05-app-audit a03):
 * the staff order page below "At a glance" sits in the sitewide tab bar (D-472). The Steps tab keeps every step
 * card in its order (D-473: "only changing the layout … with step, sequentially"); the other tabs hold the panels
 * used from any step. Layout and words only — nothing here gates or saves anything. PHP twin:
 * Services/OrderTabsView.php.
 */
const TABS = [
  ['order-tab-steps', 'Steps'],
  ['order-tab-products', 'Products'],
  ['order-tab-payments', 'Payments'],
  ['order-tab-documents', 'Documents'],
  ['order-tab-communication', 'Communication'],
  ['order-tab-admin', 'Admin'],
];

const WORDS = {
  draft: 'Draft', in_review: 'In review', approved: 'Approved', sent: 'Sent',
  superseded: 'Superseded', pending: 'Waiting', rejected: 'Rejected',
};

const BADGES = {
  draft: 'badge-muted', in_review: 'badge-warning', approved: 'badge-success', sent: 'badge-success',
  superseded: 'badge-danger', pending: 'badge-warning', rejected: 'badge-danger',
};

function esc(s) {
  return String(s).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
}

/** A document or review status in plain words ("in_review" → "In review"). */
function statusWord(status) {
  const s = String(status || '');
  if (WORDS[s]) return WORDS[s];
  const t = s.replace(/_/g, ' ');
  return t.charAt(0).toUpperCase() + t.slice(1);
}

/** The status as a badge in words, e.g. <span class="badge badge-success">Approved</span>. */
function statusBadge(status) {
  return `<span class="badge ${BADGES[String(status || '')] || 'badge-muted'}">${esc(statusWord(status))}</span>`;
}

/** A person in a pick list: "Name (Role)", or just "Name" when the role is empty or already in the name ("MM Executive Director"). */
function personLabel(name, role) {
  const n = String(name == null ? '' : name);
  const r = String(role == null ? '' : role).trim();
  return r === '' || n.toLowerCase().includes(r.toLowerCase()) ? n : `${n} (${r})`;
}

/** The stage of the 9-stage line that is in progress, or null. */
function currentStage(stages) {
  return (stages || []).find((st) => st && st.status === 'in_progress') || null;
}

/**
 * The tabs this viewer gets, with a count where something waits (Products: lines below the lowest price;
 * Documents: documents waiting for action). Admin only for those who may override (same check as its cards).
 */
function tabs(showAdmin, linesBelowLowest, docsWaiting) {
  return TABS.filter(([id]) => id !== 'order-tab-admin' || showAdmin).map(([id, label]) => ({
    id,
    label,
    count: Math.max(0, Number(id === 'order-tab-products' ? linesBelowLowest : (id === 'order-tab-documents' ? docsWaiting : 0)) || 0),
  }));
}

module.exports = { TABS, statusWord, statusBadge, personLabel, currentStage, tabs };
