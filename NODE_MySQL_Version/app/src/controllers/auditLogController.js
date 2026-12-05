'use strict';

const auditMoneyMask = require('../services/auditMoneyMask');

const querystring = require('querystring');
const auditLogRepository = require('../repositories/auditLogRepository');
const orderRepository = require('../repositories/orderRepository');
const csv = require('../helpers/csv');

// Port of App\Controllers\AuditLogController. Spec Section 14/17 — Audit
// Log viewer. Read-only; no delete anywhere.

const PAGE_SIZE = 25; // D-466 (owner 4 Dec 2026): 25 per page with "Page X of Y" (was 100)

/** http_build_query(array_merge($filters, ['page' => N])) equivalent, skipping null/empty values like PHP's array_filter would leave out unset keys. */
function pageQuery(filters, page) {
  const params = {};
  for (const [k, v] of Object.entries(filters)) {
    if (v !== null && v !== undefined && v !== '') params[k] = v;
  }
  params.page = page;
  return querystring.stringify(params);
}

async function index(req, res) {
  const entityType = String(req.query.entity_type || '').trim() || null;
  const entityId = req.query.entity_id !== undefined && req.query.entity_id !== '' ? (parseInt(req.query.entity_id, 10) || null) : null;
  const userId = req.query.user_id !== undefined && req.query.user_id !== '' ? (parseInt(req.query.user_id, 10) || null) : null;
  const actionType = String(req.query.action_type || '').trim() || null;
  const dateFrom = String(req.query.date_from || '').trim() || null;
  const dateTo = String(req.query.date_to || '').trim() || null;
  const q = String(req.query.q || '').trim().slice(0, 100) || null; // D-466: one search box
  // Owner decision D-379: Own = the viewer's own actions, Department = the actions of the people of their departments.
  const userIds = await require('../services/reportAccess').peopleScope('audit_log');
  const opts = { entityType, entityId, userId, actionType, dateFrom, dateTo, userIds, q };
  const total = await auditLogRepository.countMatching(opts);
  const pages = Math.max(1, Math.ceil(total / PAGE_SIZE));
  // QA Round 6, R6-N30: a page that is not a number ("abc") is page 1, not a LIMIT NaN error.
  const page = Math.min(pages, Math.max(1, parseInt(req.query.page, 10) || 1));

  const rows = await auditLogRepository.search({ ...opts, limit: PAGE_SIZE, offset: PAGE_SIZE * (page - 1) })
    .then((r) => auditMoneyMask.maskAll(req.permissions, r));

  // Redesign 5 Dec 2026 (mockup a09): fields and records in words.
  const permissionNames = await permissionNamesMap();
  const entityNames = await entityNamesMap(rows);
  const auditWords = require('../helpers/auditWords');
  for (const r of rows) {
    r.field_label = auditWords.field(r.field_name, permissionNames);
    r.on_label = auditWords.on(r.entity_type, r.entity_id, entityNames);
  }

  const filters = { q, user_id: userId, action_type: actionType, date_from: dateFrom, date_to: dateTo, entity_type: entityType, entity_id: entityId };

  res.renderView(
    'audit_log/index',
    {
      rows,
      page,
      pages,
      total,
      pageSize: PAGE_SIZE,
      actionTypes: await auditLogRepository.distinctActionTypes(),
      people: await people(userIds),
      filters,
      moreOpen: entityType !== null || entityId !== null,
      firstPageQuery: page > 1 ? pageQuery(filters, 1) : null,
      prevPageQuery: page > 1 ? pageQuery(filters, page - 1) : null,
      nextPageQuery: page < pages ? pageQuery(filters, page + 1) : null,
      lastPageQuery: page < pages ? pageQuery(filters, pages) : null,
    },
    'layout/base'
  );
}

/** permission_key => its plain name, for the "Field" column. */
async function permissionNamesMap() {
  const out = {};
  for (const r of await require('../config/db').query('SELECT permission_key, name FROM permissions', {})) out[String(r.permission_key)] = String(r.name);
  return out;
}

const ENTITY_NAME_SQL = {
  users: 'SELECT id, name FROM users WHERE id IN (%s)',
  user_department_memberships: 'SELECT m.id, u.name FROM user_department_memberships m JOIN users u ON u.id = m.user_id WHERE m.id IN (%s)',
  orders: 'SELECT id, order_reference AS name FROM orders WHERE id IN (%s)',
  clients: 'SELECT id, company_legal_name AS name FROM clients WHERE id IN (%s)',
  suppliers: 'SELECT id, supplier_legal_name AS name FROM suppliers WHERE id IN (%s)',
  associates: 'SELECT id, name FROM associates WHERE id IN (%s)',
  documents: 'SELECT id, document_reference AS name FROM documents WHERE id IN (%s)',
};

/** The names of the records on this page, one query per record type (only the cheap, common ones). "table:id" => name. */
async function entityNamesMap(rows) {
  const ids = {};
  for (const r of rows) {
    const t = String(r.entity_type || '');
    const id = parseInt(r.entity_id, 10);
    if (ENTITY_NAME_SQL[t] && id > 0) (ids[t] = ids[t] || new Set()).add(id);
  }
  const out = {};
  for (const [t, set] of Object.entries(ids)) {
    const list = [...set].map((v) => parseInt(v, 10)).join(',');
    for (const r of await require('../config/db').query(ENTITY_NAME_SQL[t].replace('%s', list), {})) {
      if (r.name !== null && r.name !== '') out[`${t}:${Number(r.id)}`] = String(r.name);
    }
  }
  return out;
}

/** D-466: the "Person" picker — staff by name (not a user number). At Own / Department level only the people whose actions the viewer may see. */
async function people(scope) {
  if (Array.isArray(scope) && scope.length === 0) return [];
  const ids = Array.isArray(scope) ? scope.map((v) => parseInt(v, 10)).filter((v) => Number.isInteger(v)) : null;
  const rows = await require('../config/db').query(`SELECT id, name FROM users${ids ? ` WHERE id IN (${ids.join(',')})` : ''} ORDER BY name`, {});
  return rows.map((r) => ({ id: Number(r.id), name: String(r.name) }));
}

/**
 * Everything logged against this order — its own row, plus every
 * document/dispute/amendment/email_log row that belongs to it. See
 * auditLogRepository.forOrder()'s docblock for why this needed its own
 * query rather than reusing search()'s single entity_type filter.
 */
async function forOrder(req, res) {
  const orderId = parseInt(req.params.id, 10);
  const order = await orderRepository.find(orderId);
  if (!order) {
    res.status(404).send('Order not found.');
    return;
  }

  // Owner points 6/15: values hidden unless the viewer may see that money.
  const rows = await auditMoneyMask.maskAll(req.permissions, await auditLogRepository.forOrder(orderId));

  // External QA report M-03: "One-click export of an order's audit log
  // (privileged only)." Reuses this page's own existing view_audit_log
  // permission gate rather than adding a separate export route — same
  // ?format=csv-on-the-same-GET convention reportController already uses.
  if (req.query.format === 'csv') {
    csv.stream(
      res,
      `audit_log_order_${String(order.order_reference).replace(/[^A-Za-z0-9_-]+/g, '-')}.csv`,
      CSV_HEADERS,
      orderAuditLogCsvRows(rows)
    );
    return;
  }

  res.renderView('audit_log/order', { order, rows }, 'layout/base');
}

const CSV_HEADERS = ['When', 'User', 'Action', 'Entity', 'Field', 'Old', 'New', 'Reason'];

/** Pure row-mapping, exported so it can be unit-tested directly — same pattern as reportController's own orderAuditCsvRows(). */
function orderAuditLogCsvRows(rows) {
  return rows.map((r) => ({
    When: r.created_at,
    User: r.user_name || 'system',
    Action: r.action_type,
    Entity: (r.entity_type || '') + (r.entity_id ? ` #${r.entity_id}` : ''),
    Field: r.field_name || '',
    Old: r.old_value || '',
    New: r.new_value || '',
    Reason: r.reason || '',
  }));
}

module.exports = { index, forOrder, orderAuditLogCsvRows, entityNamesMap, permissionNamesMap };
