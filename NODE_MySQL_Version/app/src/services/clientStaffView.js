'use strict';

/**
 * D-473 (owner 4 Dec 2026: "approve staff mockups, go with recommendation"; mockups
 * docs/mockups/2026-12-04-staff-order-client/staff-2/3): the summary at the top of the staff client
 * page — five key facts (red when something needs action) and the "Needs attention" list. Reads only
 * what the page already shows; changes no rule. PHP twin: Services/ClientStaffView.php.
 */
const dates = require('../helpers/dates');

const fmt = (n) => Number(n).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
const r2 = require('../helpers/money').round2; // PHP round() (HNT-L01)

/** Open order value by currency: active and disputed orders, from their product lines. */
async function openValues(orders) {
  const orderProductRepository = require('../repositories/orderProductRepository');
  const out = {};
  for (const o of orders) {
    if (!['active', 'disputed'].includes(String(o.status))) continue;
    const cur = String(o.currency_code || '');
    out[cur] = r2((out[cur] || 0) + Number(await orderProductRepository.totalFobValue(o.id) || 0));
  }
  return Object.fromEntries(Object.keys(out).sort().map((k) => [k, out[k]]));
}

/** "USD 1,250.00 + EUR 90.00", or '' when none. */
function money(values) {
  return Object.entries(values).filter(([, a]) => a > 0).map(([c, a]) => `${c} ${fmt(a)}`.trim()).join(' + ');
}

/**
 * @param ecgc complianceTrackingService.ecgcPosition() or null when not shown to this person
 * @param login client_logins row or null; agreements a count or null when not shown
 */
async function summary(orders, showMoney, ecgc, login, agreements) {
  const active = orders.filter((o) => ['active', 'disputed'].includes(String(o.status))).length;
  const shipped = orders.filter((o) => ['shipped_docs_sent', 'complete'].includes(String(o.status))).length;
  const facts = [{ k: 'Orders', v: String(orders.length), s: `${active} active · ${shipped} shipped`, tab: 'client-orders' }];
  if (showMoney) {
    const open = money(await openValues(orders));
    facts.push({ k: 'Open order value', v: open !== '' ? open : 'None', s: 'active orders', tab: 'client-orders' });
  }
  const attention = [];
  if (ecgc) {
    const openOrders = Number(ecgc.open_orders || 0);
    if (ecgc.limit === null || ecgc.limit === undefined) {
      facts.push({ k: 'ECGC credit limit', v: 'Not recorded', s: openOrders > 0 ? 'open orders not covered' : 'no open orders', alert: openOrders > 0, tab: 'ecgc' });
      if (openOrders > 0) {
        attention.push({ text: `No ECGC credit limit recorded — ${openOrders} open order${openOrders === 1 ? '' : 's'} not covered`, button: 'Record limit', tab: 'ecgc' });
      }
    } else {
      facts.push({ k: 'ECGC credit limit', v: showMoney ? `${ecgc.currency || ''} ${fmt(ecgc.limit)}`.trim() : 'Recorded',
        s: ecgc.warning !== null ? 'open orders above the limit' : (ecgc.valid_to ? `valid until ${dates.short(ecgc.valid_to)}` : 'recorded'),
        alert: ecgc.warning !== null, tab: 'ecgc' });
      if (ecgc.warning !== null) {
        attention.push({ text: showMoney ? String(ecgc.warning) : 'Open orders are above (or outside) the ECGC-approved limit — check with Finance.', button: 'Open', tab: 'ecgc' });
      }
    }
  }
  if (!login) {
    facts.push({ k: 'Portal login', v: 'Not created yet', s: 'made when the first advance clears', tab: 'client-portal' });
  } else {
    facts.push({ k: 'Portal login', v: Number(login.is_active) === 1 ? 'Active' : 'Switched off',
      s: login.last_login_at ? `last login ${dates.short(String(login.last_login_at).slice(0, 10))}` : 'never logged in', tab: 'client-portal' });
  }
  if (agreements !== null && agreements !== undefined) {
    facts.push({ k: 'Agreements', v: agreements === 0 ? 'None' : String(agreements), s: agreements === 0 ? 'add one if signed' : 'on record', tab: 'client-documents' });
  }
  return { facts, attention };
}

module.exports = { openValues, money, summary };
