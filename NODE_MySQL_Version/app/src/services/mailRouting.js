'use strict';

/**
 * Owner decision D-496 (4 Dec 2026): every e-mail to a buyer or supplier is sent FROM its department's mailbox, with
 * Reply-To that mailbox and a copy only to that mailbox — chosen by what the e-mail is about (document type, follow-up
 * template, e-mail kind), never by the person sending it. A department e-mail never goes to the company-wide copy list.
 * A mailbox not set = the main From / Reply-To as before, no copy. Port of App\Services\MailRouting (same tables).
 */
const companySettingsRepository = require('../repositories/companySettingsRepository');

const DEPARTMENTS = { sales: 'Sales', accounts: 'Accounts & Finance', purchase: 'Procurement', logistics: 'Logistics' };
const DOC_DEPARTMENT = {
  QT: 'sales', BUYERPO: 'sales', PI: 'sales', OC: 'sales', AMD: 'sales',
  CI: 'accounts', FDN: 'accounts', CHECKLIST_2_FINANCE: 'accounts',
  SUPPO: 'purchase',
  BLI: 'logistics', COOPREP: 'logistics', ESI: 'logistics',
};
const TEMPLATE_DEPARTMENT = {
  payment_followup: 'accounts', balance_receipt_confirmation: 'accounts',
  shipment_readiness: 'logistics', bl_copy_sent: 'logistics',
};
const KIND_DEPARTMENT = {
  buyer_documents: 'sales', buyer_links: 'sales', buyer_messages: 'sales',
  buyer_followups: 'accounts', supplier_links: 'purchase',
};

function department(kind, docType = null, template = null) {
  if (docType) return DOC_DEPARTMENT[docType] || null;
  if (template && TEMPLATE_DEPARTMENT[template]) return TEMPLATE_DEPARTMENT[template];
  return kind ? (KIND_DEPARTMENT[kind] || null) : null;
}

async function mailbox(dept) {
  const v = String((await companySettingsRepository.get(`mailbox_${dept}`)) || '').trim();
  return /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(v) ? v : '';
}

async function route(kind, docType = null, template = null, to = '') {
  const dept = department(kind, docType, template);
  if (dept === null) return { department: null, from: null, reply_to: null, cc: [] };
  const box = await mailbox(dept);
  if (!box) return { department: dept, from: null, reply_to: null, cc: [] };
  return { department: dept, from: box, reply_to: box, cc: box.toLowerCase() === String(to || '').toLowerCase() ? [] : [box] };
}

module.exports = { DEPARTMENTS, DOC_DEPARTMENT, TEMPLATE_DEPARTMENT, KIND_DEPARTMENT, department, mailbox, route };
