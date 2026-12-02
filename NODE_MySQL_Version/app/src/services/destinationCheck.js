'use strict';

/**
 * Owner decision D-441 point 7(c) (2 Dec 2026): the Bill of Lading destination check. The country of discharge, the port
 * of discharge and the consignee country are recorded with the BL; a country different from the order's country of
 * destination is only a WARNING — the order always goes on and the associate's commission is paid as usual. The MD / ED
 * ("See price build-up") are told; they may keep the quoted price (recorded) or re-price through an amendment. The case
 * counts under "Destination changed" in Reports › Prices by destination market. Port of PHP App\Services\DestinationCheck.
 */
const db = require('../config/db');
const countryList = require('../helpers/countryList');
const markets = require('./destinationMarkets');

const len = (s) => [...String(s)].length;

/** Saves the BL destination; returns the warning for the flash when it differs, else null. */
async function recordFromBl(orderId, country, port, consignee, userId) {
  const names = countryList.names();
  const c = String(country ?? '').trim();
  const g = String(consignee ?? '').trim();
  const p = String(port ?? '').trim();
  await db.execute('UPDATE order_shipping SET bl_discharge_country = :c, bl_discharge_port = :p, bl_consignee_country = :g WHERE order_id = :o', {
    c: names.includes(c) ? c : null, p: p !== '' ? [...p].slice(0, 150).join('') : null, g: names.includes(g) ? g : null, o: Number(orderId),
  });
  const st = await status(orderId);
  if (st === null || st.matches) return null;
  const order = await require('../repositories/orderRepository').find(Number(orderId));
  const text = `Order ${(order && order.order_reference) || `#${orderId}`}: the Bill of Lading shows ${st.bl}, the order was quoted for ${st.quoted}`
    + ` (${await markets.name(st.quoted_market)} → ${await markets.name(st.bl_market)} market). The order goes on; keep the quoted price or re-price (D-441).`;
  for (const uid of await require('../repositories/permissionRepository').usersWithPermission('view_price_buildup')) {
    await require('../repositories/notificationRepository').create(Number(uid), null, 'destination_changed', Number(orderId), text);
  }
  await require('../repositories/auditLogRepository').log(userId, 'BL_DESTINATION_DIFFERS', 'orders', Number(orderId), 'country_of_destination', st.quoted, st.bl);
  return `⚠ The Bill of Lading shows ${st.bl}, not ${st.quoted} — the MD / ED have been told; the order goes on.`;
}

/** Where the order stands, or null before the BL destination is recorded. */
async function status(orderId) {
  const r = await db.queryOne(`SELECT o.country_of_destination, s.bl_discharge_country, s.bl_consignee_country, s.destination_kept_at, s.destination_note
                                 FROM orders o LEFT JOIN order_shipping s ON s.order_id = o.id WHERE o.id = :o`, { o: Number(orderId) });
  if (!r || !r.bl_discharge_country) return null;
  const quoted = String(r.country_of_destination ?? '');
  const bl = String(r.bl_discharge_country);
  const consignee = String(r.bl_consignee_country ?? '');
  const lc = (s) => s.toLowerCase();
  const matches = quoted !== '' && lc(quoted) === lc(bl) && (consignee === '' || lc(consignee) === lc(quoted));
  return {
    quoted: quoted !== '' ? quoted : '—', bl: bl + (consignee !== '' && consignee !== bl ? ` (consignee in ${consignee})` : ''),
    matches, quoted_market: await markets.forCountry(quoted), bl_market: await markets.forCountry(bl),
    kept: !!r.destination_kept_at, kept_note: r.destination_note !== null && r.destination_note !== undefined ? String(r.destination_note) : null,
  };
}

/** The MD / ED keep the quoted price (optional). Null on success. */
async function keep(orderId, userId, note) {
  const n = String(note ?? '').trim();
  // QA R11-N04: only an open order whose Bill of Lading shows another destination.
  const order = await require('../repositories/orderRepository').find(Number(orderId));
  const st = await status(orderId);
  if (!order || String(order.status || '') !== 'active' || st === null || st.matches) {
    return 'There is nothing to keep: the order is closed, or its Bill of Lading shows the quoted destination.';
  }
  if (len(n) > 300) return 'Keep the note under 300 characters.';
  await db.execute('UPDATE order_shipping SET destination_kept_by = :u, destination_kept_at = NOW(), destination_note = :n WHERE order_id = :o',
    { u: userId, n: n !== '' ? n : null, o: Number(orderId) });
  await require('../repositories/auditLogRepository').log(userId, 'BL_DESTINATION_KEPT', 'orders', Number(orderId), null, null, 'Quoted price kept', n !== '' ? n : null);
  return null;
}

module.exports = { recordFromBl, status, keep };
