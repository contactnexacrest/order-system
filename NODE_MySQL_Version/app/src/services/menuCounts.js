'use strict';

/**
 * D-487 (owner 4 Dec 2026: "we should get the numbers … quotation request has 4 numbers, but when we click on clients we
 * totally missed we got quotation requests"; "as we are showing on the left column, no need of right sections"): what
 * waits on the Orders, Associates and Products bars — each left-menu section shows the total of its bar's counts.
 * PHP twin: Services/MenuCounts.php.
 */
const db = require('../config/db');
const division = require('./divisionService');

const one = async (sql) => Number(Object.values((await db.queryOne(sql)) || { n: 0 })[0] || 0);

/** Reorder requests the buyer sent, not yet approved or rejected. */
const reorderPending = () => one(`SELECT COUNT(*) AS n FROM order_reorder_requests rr JOIN orders o ON o.id = rr.source_order_id WHERE rr.status = 'pending'${division.sql('o.division_id')}`);
/** Disputes not resolved yet. */
const disputesOpen = () => one(`SELECT COUNT(*) AS n FROM disputes d JOIN orders o ON o.id = d.order_id WHERE d.status <> 'Resolved'${division.sql('o.division_id')}`);
/** Complaints nobody has acknowledged yet. */
const complaintsOpen = () => one(`SELECT COUNT(*) AS n FROM order_complaints oc JOIN orders o ON o.id = oc.order_id WHERE oc.status = 'open'${division.sql('o.division_id')}`);
/** Associates' price requests waiting for a price. */
const priceRequestsPending = () => one("SELECT COUNT(*) AS n FROM price_requests WHERE status = 'pending'");

module.exports = { reorderPending, disputesOpen, complaintsOpen, priceRequestsPending };
