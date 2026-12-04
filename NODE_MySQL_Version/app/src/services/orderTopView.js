'use strict';

/**
 * D-473 (owner 4 Dec 2026: "approve staff mockups, go with recommendation"; mockup
 * docs/mockups/2026-12-04-staff-order-client/staff-1-order-top.png): the "Next step" bar at the top
 * of the staff order page. It reads the step the page already works out as current (the first step
 * not done — the same one that opens on load) and links to its card; it never gates anything.
 * PHP twin: Services/OrderTopView.php.
 */
const TITLES = {
  1: 'Prepare Quotation', 2: 'Send Quotation to Client', 3: 'Client Accepts Quotation',
  4: "Buyer's PO", 5: 'Proforma Invoice & Payment', 6: 'Order Confirmation',
  7: 'Supplier PO', 8: 'Production & Estimated Shipment', 9: 'Freight Payment',
  10: 'Packing & BL Instruction', 11: 'Commercial Invoice & Balance',
  12: 'Closure — Financials, Benefits & Costs', 13: 'Closure — Documents & Settlement', 19: 'Order Complete',
};

const ANCHORS = {
  1: 'step-1-quotation-prepare', 2: 'step-2-quotation-send', 3: 'step-3-quotation-accept',
  4: 'step-group-stage-2', 5: 'step-group-stage-3', 6: 'step-group-stage-4', 7: 'step-group-stage-5',
  8: 'step-group-stage-production', 9: 'step-group-stage-6', 10: 'step-group-stage-7', 11: 'step-group-stage-8',
  12: 'order-financials', 13: 'step-group-stage-9', 19: 'step-group-stage-9',
};

/** null when the order is not active or is closed. */
function nextStep(currentStep, status, orderClosed, linesBelowLowest) {
  const n = String(currentStep || '').replace(/^s/, '');
  if (status !== 'active' || orderClosed || !TITLES[n]) return null;
  let waiting = null;
  if (['1', '2', '3', '4', '5'].includes(n) && linesBelowLowest > 0) {
    waiting = `${linesBelowLowest === 1 ? '1 line is' : `${linesBelowLowest} lines are`} below the lowest price for this order — raise the price or ask the MD to approve it.`;
  }
  return { step: n, title: TITLES[n], anchor: ANCHORS[n], waiting };
}

module.exports = { TITLES, ANCHORS, nextStep };
