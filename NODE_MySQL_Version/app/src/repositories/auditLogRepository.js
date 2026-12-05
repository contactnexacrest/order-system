'use strict';

const db = require('../config/db');
const testModeService = require('../services/testModeService');
const requestContext = require('../helpers/requestContext');

// Port of App\Repositories\AuditLogRepository. Read-only viewer by design —
// no function here ever updates or deletes a row.

async function log(userId, actionType, entityType = null, entityId = null, fieldName = null, oldValue = null, newValue = null, reason = null, ipAddress = null) {
  // Test Mode (docs/schema.sql Section V) — no audit trail for actions on
  // test-flagged records. Only the entity types that can actually resolve
  // to a test order/client are checked; everything else (settings,
  // permissions, users, the Product Catalog, ...) is never test data and
  // always gets logged normally.
  if (await testModeService.isTestEntity(entityType, entityId)) {
    return;
  }
  // Owner decision D-214: which department (designation) the person acted as.
  const ctx = requestContext.get();
  const actingAs = ctx && userId !== null && Number(ctx.userId) === Number(userId) ? (ctx.actingAs || null) : null;
  await db.execute(
    `INSERT INTO audit_log
        (user_id, acting_as, action_type, entity_type, entity_id, field_name, old_value, new_value, reason, ip_address)
     VALUES
        (:user_id, :acting_as, :action_type, :entity_type, :entity_id, :field_name, :old_value, :new_value, :reason, :ip)`,
    {
      user_id: userId, acting_as: actingAs, action_type: actionType, entity_type: entityType, entity_id: entityId,
      field_name: fieldName, old_value: oldValue, new_value: newValue, reason, ip: ipAddress,
    }
  );

  // Owner decision (2026-10-26): the audit log is a record, never a mail
  // trigger. It used to email every logged action (90+ mails for one
  // order, so the few that needed someone to act got lost). Mail that asks
  // a person to do something goes out explicitly via
  // notificationRepository.create() at the action itself.
}

/**
 * The WHERE parts shared by search() and countMatching().
 * D-466: q is one search box — the person's name, the action (typed as words or as the code), an order
 * reference or a client's name. It never searches the old / new values or the reason, so it cannot be used
 * to find an amount someone may not see (D-229).
 */
function filters({ entityType = null, entityId = null, userId = null, actionType = null, dateFrom = null, dateTo = null, userIds = null, q = null } = {}) {
  const where = [];
  const params = {};
  // D-379: the Audit log at Own / Department — only these people's actions (an empty list matches nothing).
  if (userIds !== null && userIds !== undefined) {
    where.push(userIds.length === 0 ? '1 = 0' : `al.user_id IN (${userIds.map((v) => parseInt(v, 10)).filter((v) => Number.isInteger(v)).join(',')})`);
  }
  if (entityType) { where.push('al.entity_type = :entity_type'); params.entity_type = entityType; }
  if (entityId) { where.push('al.entity_id = :entity_id'); params.entity_id = entityId; }
  if (userId) { where.push('al.user_id = :user_id'); params.user_id = userId; }
  if (actionType) { where.push('al.action_type = :action_type'); params.action_type = actionType; }
  if (dateFrom) { where.push('DATE(al.created_at) >= :date_from'); params.date_from = dateFrom; }
  if (dateTo) { where.push('DATE(al.created_at) <= :date_to'); params.date_to = dateTo; }
  const text = String(q || '').trim();
  if (text !== '') {
    const like = `%${text.replace(/[\\%_]/g, (m) => `\\${m}`)}%`;
    where.push(`(u.name LIKE :q_name OR al.action_type LIKE :q_action
      OR (al.entity_type = 'orders' AND al.entity_id IN (SELECT id FROM orders WHERE order_reference LIKE :q_order))
      OR (al.entity_type = 'clients' AND al.entity_id IN (SELECT id FROM clients WHERE company_legal_name LIKE :q_client)))`);
    params.q_name = like;
    params.q_action = `%${text.replace(/\s+/g, '_').toUpperCase().replace(/[\\%]/g, (m) => `\\${m}`)}%`;
    params.q_order = like;
    params.q_client = like;
  }
  return { where, params };
}

function maskSecretRows(rows) {
  // Owner decision 1 Nov 2026 (C-14): a Zoho secret edited before secrets were masked may sit in an older row; never shown again.
  const secretSetting = require('../helpers/secretSetting');
  return rows.map((r) => (r.entity_type === 'company_settings' && secretSetting.isSecret(r.field_name)
    ? { ...r, old_value: secretSetting.forAudit(r.old_value), new_value: secretSetting.forAudit(r.new_value) } : r));
}

async function search({ limit = 100, offset = 0, ...rest } = {}) {
  const { where, params } = filters(rest);
  let sql = `SELECT al.*, u.name AS user_name FROM audit_log al LEFT JOIN users u ON u.id = al.user_id`;
  if (where.length) sql += ' WHERE ' + where.join(' AND ');
  // D-268: id breaks ties within the same second, so "latest first" is stable.
  sql += ` ORDER BY al.created_at DESC, al.id DESC LIMIT ${parseInt(limit, 10)} OFFSET ${parseInt(offset, 10)}`;
  return maskSecretRows(await db.query(sql, params));
}

/** D-466: how many entries match the same filters as search() — for "Page 2 of 14". */
async function countMatching(opts = {}) {
  const { where, params } = filters(opts);
  const rows = await db.query(`SELECT COUNT(*) AS n FROM audit_log al LEFT JOIN users u ON u.id = al.user_id${where.length ? ' WHERE ' + where.join(' AND ') : ''}`, params);
  return Number(rows[0].n);
}

/**
 * D-466 (owner 4 Dec 2026, replaces D-268's "plus actions on the orders they can open"): the dashboard's
 * Recent Activity for everyone without the audit-log permission — only their own actions.
 */
async function recentOwn(userId, limit = 10) {
  return search({ userId: parseInt(userId, 10), limit, offset: 0 });
}

/**
 * App audit 5 Dec 2026 (owner "approve all", mockup a01): the dashboard's Recent Activity without the
 * routine sign-in / sign-out rows; the Audit Log page still lists them. userId null = everyone (D-466:
 * only with the audit-log permission). PHP twin: AuditLogRepository::recentWithout().
 */
async function recentWithout(excludeActions, userId, limit = 10) {
  const where = [];
  const params = {};
  if (userId !== null && userId !== undefined) { where.push('al.user_id = :user_id'); params.user_id = parseInt(userId, 10); }
  if (excludeActions && excludeActions.length) {
    where.push(`al.action_type NOT IN (${excludeActions.map((code, i) => { params[`x${i}`] = code; return `:x${i}`; }).join(', ')})`);
  }
  const sql = 'SELECT al.*, u.name AS user_name FROM audit_log al LEFT JOIN users u ON u.id = al.user_id'
    + (where.length ? ` WHERE ${where.join(' AND ')}` : '')
    + ` ORDER BY al.created_at DESC, al.id DESC LIMIT ${parseInt(limit, 10)}`;
  return maskSecretRows(await db.query(sql, params));
}

async function distinctActionTypes() {
  const rows = await db.query('SELECT DISTINCT action_type FROM audit_log ORDER BY action_type');
  return rows.map((r) => r.action_type);
}

/**
 * Real gap this closes: audit_log has no order_id column — every row is
 * keyed by (entity_type, entity_id) against whatever table it actually
 * happened to (documents, disputes, amendments, email_log), one hop away
 * from the order itself. search()'s entity_type/entity_id filter can only
 * show ONE of those at a time, so there was no way to see "everything
 * that happened on this order" without already knowing every document/
 * dispute/amendment/email_log id it has and filtering each separately.
 * This unions across every order-scoped entity_type the app actually logs
 * against, using each related table's own order_id to resolve which rows
 * belong to this order.
 */
async function forOrder(orderId) {
  // External QA report L-23: order_payment_status/order_supplier_po are
  // logged against (CA_INR_ACTUAL_* already did before this fix;
  // ADVANCE/BALANCE_PAYMENT_*, SUPPLIER_PO_SAVED/SIGNED are new), but this
  // never looked at either entity type — every one of those entries
  // existed in audit_log yet was invisible on the order's own audit
  // trail, the one place a "cannot be traced" defect actually gets fixed
  // from a user's point of view.
  return db.query(
    `SELECT al.*, u.name AS user_name
     FROM audit_log al LEFT JOIN users u ON u.id = al.user_id
     WHERE (al.entity_type = 'orders' AND al.entity_id = :order_id)
        OR (al.entity_type = 'documents' AND al.entity_id IN (SELECT id FROM documents WHERE order_id = :order_id))
        OR (al.entity_type = 'disputes' AND al.entity_id IN (SELECT id FROM disputes WHERE order_id = :order_id))
        OR (al.entity_type = 'amendments' AND al.entity_id IN (SELECT id FROM amendments WHERE order_id = :order_id))
        OR (al.entity_type = 'email_log' AND al.entity_id IN (SELECT id FROM email_log WHERE order_id = :order_id))
        OR (al.entity_type = 'order_payment_status' AND al.entity_id = :order_id)
        OR (al.entity_type = 'order_supplier_po' AND al.entity_id IN (SELECT id FROM order_supplier_po WHERE order_id = :order_id))
     ORDER BY al.created_at DESC`,
    { order_id: orderId }
  );
}

module.exports = { log, search, countMatching, recentOwn, recentWithout, distinctActionTypes, forOrder };
