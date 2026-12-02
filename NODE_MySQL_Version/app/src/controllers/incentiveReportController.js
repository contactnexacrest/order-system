'use strict';

/**
 * Owner decision D-245 P5: the incentive & commission register, "To pay", "Owed at month end"
 * and a person's statement. For whoever manages or pays incentives or sees the price build-up
 * (MD / ED / Accounts) — staff see only their own amounts on My incentives, associates on their
 * portal. Twin of PHP IncentiveReportController.
 *
 * Owner decision D-379: the person's level for "Incentives & commission" limits the rows — Own = their
 * own shares, Department = the shares of the people of their departments; associates' commission only
 * at All (reportAccess.peopleScope()).
 */
const csv = require('../helpers/csv');
const svc = require('../services/incentiveReportService');
const reportAccess = require('../services/reportAccess');
const associateBrands = require('../services/associateBrands');

/** QA Round 11, R11-N18 (D-432): another brand's associate answers "Not found." for a brand manager. */
async function refuseOtherBrand(res, associateId) {
  const brand = associateId > 0 ? await associateBrands.associateIds() : null;
  if (brand === null || brand.includes(associateId)) return false;
  res.status(404).send('Not found.');
  return true;
}

/** D-379: the rows the person's level shows. */
async function scoped(rows) {
  // QA Round 11, R11-N18 (D-432): a brand manager sees only their brand's associates.
  const brand = await associateBrands.associateIds();
  if (brand !== null) {
    const mine = new Set(brand);
    rows = rows.filter((r) => (r.payee_kind || '') !== 'associate' || mine.has(Number(r.associate_id || 0)));
  }
  const people = await reportAccess.peopleScope('incentives');
  if (people === null) return rows;
  const keep = new Set(people.map(Number));
  return rows.filter((r) => (r.payee_kind || '') === 'staff' && r.user_id !== null && r.user_id !== undefined && keep.has(Number(r.user_id)));
}

/** D-379: the payees the person's level may pick ({people, associates}). */
async function payees() {
  const p = await svc.payeeOptions();
  const brand = await associateBrands.associateIds(); // QA R11-N18 (D-432)
  if (brand !== null) p.associates = p.associates.filter((x) => brand.includes(Number(x.id)));
  const people = await reportAccess.peopleScope('incentives');
  if (people === null) return p;
  const keep = new Set(people.map(Number));
  return { people: p.people.filter((x) => keep.has(Number(x.id))), associates: [] };
}

function today() {
  const d = new Date();
  const p = (n) => String(n).padStart(2, '0');
  return `${d.getFullYear()}-${p(d.getMonth() + 1)}-${p(d.getDate())}`;
}

function filters(q) {
  const month = String(q.month || '');
  const from = String(q.from || '');
  const to = String(q.to || '');
  const state = String(q.state || '');
  return {
    state: svc.STATES[state] ? state : '',
    month: /^\d{4}-\d{2}$/.test(month) ? month : '',
    user_id: Math.max(0, parseInt(q.user_id, 10) || 0),
    associate_id: Math.max(0, parseInt(q.associate_id, 10) || 0),
    from: /^\d{4}-\d{2}-\d{2}$/.test(from) ? from : '',
    to: /^\d{4}-\d{2}-\d{2}$/.test(to) ? to : '',
  };
}


function query(obj) {
  return Object.entries(obj).filter(([, v]) => v !== '' && v !== 0 && v !== null && v !== undefined)
    .map(([k, v]) => `${encodeURIComponent(k)}=${encodeURIComponent(v)}`).join('&');
}

async function register(req, res) {
  const f = filters(req.query || {});
  if (await refuseOtherBrand(res, f.associate_id)) return;
  // D-259: the register also lists what the company kept from people who were not eligible.
  const rows = await scoped(await svc.rows({ ...f, with_kept: true }));
  if (req.query.format === 'csv') {
    csv.stream(res, 'incentive_commission_register.csv', svc.HEADERS, svc.csvRows(rows));
    return;
  }
  // D-245 P6: one page on screen; the totals (and the CSV) are over the whole filtered set.
  const pg = svc.page(rows, parseInt(req.query.page, 10) || 1);
  res.renderView('incentives/report_register', { rows: pg.rows, page: pg.page, pages: pg.pages, totals: svc.totals(rows), filters: f, csvQuery: query(f), ...(await payees()) }, 'layout/base');
}

async function toPay(req, res) {
  const kind = ['staff', 'associate'].includes(req.query.payee) ? req.query.payee : '';
  const groups = await svc.toPay(kind);
  for (const g of Object.values(groups)) g.rows = await scoped(g.rows);
  if (req.query.format === 'csv') {
    const rows = [];
    for (const g of Object.values(groups)) for (const r of svc.csvRows(g.rows)) rows.push({ Group: g.label, ...r });
    csv.stream(res, 'incentive_to_pay.csv', ['Group', ...svc.HEADERS], rows);
    return;
  }
  res.renderView('incentives/report_to_pay', { groups, payee: kind }, 'layout/base');
}

async function owed(req, res) {
  let date = String(req.query.date || '');
  // UI-003: an impossible day (2026-13-45, 0000-00-00) falls back to the default like any other bad value.
  const m = /^(\d{4})-(\d{2})-(\d{2})$/.exec(date);
  const real = m && Number(m[1]) >= 1 && (() => { const d = new Date(Date.UTC(Number(m[1]), Number(m[2]) - 1, Number(m[3]))); return d.getUTCMonth() + 1 === Number(m[2]) && d.getUTCDate() === Number(m[3]); })();
  if (!real) {
    const t = today();
    const [y, m] = t.split('-').map(Number);
    date = `${t.slice(0, 7)}-${String(new Date(y, m, 0).getDate()).padStart(2, '0')}`;
  }
  const rows = await scoped(await svc.owedAt(date));
  if (req.query.format === 'csv') {
    csv.stream(res, `incentive_owed_${date}.csv`, svc.HEADERS, svc.csvRows(rows));
    return;
  }
  res.renderView('incentives/report_owed', { rows, totals: svc.totals(rows), date }, 'layout/base');
}

async function statement(req, res) {
  let userId = Math.max(0, parseInt(req.query.user_id, 10) || 0);
  let associateId = userId > 0 ? 0 : Math.max(0, parseInt(req.query.associate_id, 10) || 0);
  if (await refuseOtherBrand(res, associateId)) return;
  const p = await payees();
  // D-379: only a payee the person's level covers (Own: themselves).
  const limited = (await reportAccess.peopleScope('incentives')) !== null;
  if (userId > 0 && limited && !p.people.some((x) => x.id === userId)) userId = 0;
  if (associateId > 0 && limited && !p.associates.some((x) => x.id === associateId)) associateId = 0;
  const rows = await scoped(await svc.statement(userId || null, associateId || null));
  if (req.query.format === 'csv' && rows.length > 0) {
    csv.stream(res, 'incentive_statement.csv', svc.HEADERS, svc.csvRows(rows));
    return;
  }
  const find = (list, id) => (list.find((x) => x.id === id) || {}).name || '';
  const name = userId ? find(p.people, userId) : (associateId ? find(p.associates, associateId) : '');
  res.renderView('incentives/report_statement', { rows, totals: svc.totals(rows), userId, associateId, name, csvQuery: query({ user_id: userId, associate_id: associateId }), ...p }, 'layout/base');
}

module.exports = { register, toPay, owed, statement };
