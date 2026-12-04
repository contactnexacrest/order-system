'use strict';

/**
 * D-471 (owner 4 Dec 2026: "approve buyer mockups, go with recommendation"; mockups
 * docs/mockups/2026-12-04-buyer-portal 1–4): the buyer portal's "Waiting for you" list, the
 * five-step progress track, the "Next:" line and the "Latest from us" list.
 * It only reads what the buyer could already see; it never adds information (D-106, D-127,
 * D-133, D-206 decide what is shown). PHP twin: Services/ClientPortalView.php.
 */
const { stageLabel } = require('../repositories/associatePortalRepository');

const STEPS = ['Quotation', 'Order confirmed', 'In production', 'Shipping', 'Shipped'];

/** One class per step: 'd' done, 'c' current, '' not yet; [] for a cancelled order or one that did not go ahead. */
function track(order) {
  const label = stageLabel(order);
  const at = STEPS.indexOf(label);
  if (at < 0) return [];
  return STEPS.map((_, i) => (label === 'Shipped' ? 'd' : i < at ? 'd' : i === at ? 'c' : ''));
}

/** What the buyer has to do on one order, in the order they should do it. */
function waiting(order, ocAck, poFiles, advanceCleared, paymentRefusal, paymentReports, feedback) {
  const status = String(order.status || '');
  if (['cancelled', 'lost'].includes(status)) return [];
  const out = [];
  if (ocAck && ocAck.acknowledged_at == null) {
    out.push({ key: 'confirm', title: 'Confirm your order', detail: 'Check the Order Confirmation and press "Yes, this is correct — please go ahead".', button: 'Confirm', tab: 'confirm-order' });
  }
  if (!advanceCleared && poFiles === 0) {
    out.push({ key: 'po', title: 'Upload your signed purchase order', detail: 'A scan or PDF of your signed purchase order, with your PO number.', button: 'Upload', tab: 'purchase-order' });
  }
  const advanceTold = (paymentReports || []).some((r) => r.payment_type === 'advance');
  if (paymentRefusal == null && !advanceCleared && !advanceTold) {
    out.push({ key: 'payment', title: 'Tell us about your advance payment', detail: 'When you have paid the advance in the Proforma Invoice, tell us the bank reference.', button: 'Report payment', tab: 'payments' });
  }
  if (['shipped_docs_sent', 'complete'].includes(status) && !feedback) {
    out.push({ key: 'review', title: 'Tell us how we did', detail: 'Your review of this order — it takes a minute.', button: 'Leave a review', tab: 'feedback' });
  }
  return out;
}

/** The one "Next:" line at the top of an order. */
function nextLine(order, items) {
  const keys = items.map((w) => w.key);
  if (keys.includes('confirm')) return 'Please check the Order Confirmation and confirm your order.';
  if (keys.includes('po') && keys.includes('payment')) return 'Upload your signed purchase order and pay the advance. Production starts when your advance reaches us.';
  if (keys.includes('po')) return 'Upload your signed purchase order.';
  if (keys.includes('payment')) return 'Pay the advance and tell us. Production starts when your advance reaches us.';
  switch (stageLabel(order)) {
    case 'Quotation': return 'We are preparing your order. We will send you the documents here.';
    case 'Order confirmed': return 'Nothing to do for you now. We will tell you when production starts.';
    case 'In production': return 'Your goods are being made. We will tell you when they are ready to ship.';
    case 'Shipping': return 'Your goods are on the way to shipment. The shipping documents will appear under Documents.';
    case 'Shipped': return keys.includes('review') ? 'Your order has shipped. Tell us how we did.' : 'Your order has shipped. Thank you.';
    case 'Cancelled': return 'This order was cancelled.';
    default: return 'This order did not go ahead.';
  }
}

/** "Waiting for you: confirm, PO, payment" — or '' when nothing waits. */
function waitingChip(items) {
  if (!items || !items.length) return '';
  const words = { confirm: 'confirm', po: 'PO', payment: 'payment', review: 'review' };
  return `Waiting for you: ${items.map((w) => words[w.key] || w.key).join(', ')}`;
}

/** "Black Galaxy Granite Slabs, 420 SQM" (+ "and 2 more"). */
function productLine(products) {
  if (!products || !products.length) return '';
  const p = products[0];
  const n = Number(p.quantity || 0);
  const line = String(p.description || '').trim() + (n !== 0 ? `, ${qty(p.quantity)} ${String(p.unit || '').trim()}` : '');
  return line.trim() + (products.length > 1 ? ` and ${products.length - 1} more` : '');
}

/** 50.000 → "50", 1250.5 → "1,250.5". */
function qty(quantity) {
  return Number(quantity || 0).toLocaleString('en-US', { minimumFractionDigits: 0, maximumFractionDigits: 3 });
}

/** The buyer's PO number, or null when none was given ("NIL" means none). */
function poNumber(order) {
  const v = String(order.buyers_po_ref || '').trim();
  return v === '' || v.toUpperCase() === 'NIL' ? null : v;
}

function strimwidth(s, width) {
  const chars = Array.from(s);
  return chars.length <= width ? s : `${chars.slice(0, width - 1).join('')}…`;
}

/** "Latest from us": customer-facing documents (only when downloads are shown) and our messages, newest first. */
function latest(perOrder, downloadsHidden, limit = 5) {
  const items = [];
  for (const o of perOrder) {
    const ref = String(o.order.order_reference || '');
    if (!downloadsHidden) {
      for (const d of o.documents) {
        items.push({ when: String(d.generated_at), text: `${d.document_type_name} ready — ${ref}`, url: `/client/documents/${d.id}/download`, link: 'Download' });
      }
    }
    for (const c of o.comments) {
      if (c.author_type !== 'staff') continue;
      const body = String(c.body || '').trim();
      items.push({ when: String(c.created_at), text: `Message from NexaCrest on ${ref}${body ? `: "${strimwidth(body, 70)}"` : ''}`, url: `/client/orders/${o.order.id}#order-updates`, link: 'Read' });
    }
  }
  items.sort((a, b) => (a.when < b.when ? 1 : a.when > b.when ? -1 : 0));
  return items.slice(0, limit);
}

module.exports = { STEPS, track, waiting, nextLine, waitingChip, productLine, qty, poNumber, latest };
