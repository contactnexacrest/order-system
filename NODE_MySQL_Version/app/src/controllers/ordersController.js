'use strict';

const activeDepartmentService = require('../services/activeDepartmentService');

const departmentTaskRepository = require('../repositories/departmentTaskRepository');

const purchasingRepository = require('../repositories/purchasingRepository');

const moneyVisibility = require('../services/moneyVisibility');

const fs = require('fs');
const editFingerprintHelper = require('../helpers/editFingerprint');
const recordCheck = require('../helpers/recordCheck');
const orderStorage = require('../helpers/orderStorage');
const JSZip = require('jszip');
const db = require('../config/db');
const { parseDbDateTime } = require('../helpers/dbDateTime');
const flash = require('../helpers/flash');
const fieldValidator = require('../helpers/fieldValidator');
const remittanceInr = require('../services/remittanceInr');
const orderLineValidator = require('../helpers/orderLineValidator');
const quantityLimits = require('../services/quantityLimits');
const reasonValidator = require('../helpers/reasonValidator');
const adminOverrideRepository = require('../repositories/adminOverrideRepository');
const amendmentRepository = require('../repositories/amendmentRepository');
const auditLogRepository = require('../repositories/auditLogRepository');
const caFyLockRepository = require('../repositories/caFyLockRepository');
const caExpenseRepository = require('../repositories/caExpenseRepository');
const caExportBenefitRepository = require('../repositories/caExportBenefitRepository');
const caFyLockGuard = require('../services/caFyLockGuard');
const orderAssigneeRepository = require('../repositories/orderAssigneeRepository');
const orderAccessService = require('../services/orderAccessService');
const paymentTermsApprovalService = require('../services/paymentTermsApprovalService');
const orderAssignmentService = require('../services/orderAssignmentService');
const orderDuplicationService = require('../services/orderDuplicationService');
const orderEditGuard = require('../services/orderEditGuard');
const encryptionService = require('../services/encryptionService');
const clientPaymentReportRepository = require('../repositories/clientPaymentReportRepository');
const orderCancellationRepository = require('../repositories/orderCancellationRepository');
const makerCheckerGuard = require('../services/makerCheckerGuard');
const orderCommentRepository = require('../repositories/orderCommentRepository');
const orderComplianceTaskRepository = require('../repositories/orderComplianceTaskRepository');
const orderExportBenefitSchemeRepository = require('../repositories/orderExportBenefitSchemeRepository');
const orderInspectionFeeRepository = require('../repositories/orderInspectionFeeRepository');
const clientIntakeRepository = require('../repositories/clientIntakeRepository');
const clientRepository = require('../repositories/clientRepository');
const companySettingsRepository = require('../repositories/companySettingsRepository');
const hsCodeRepository = require('../repositories/hsCodeRepository');
const orderOcAcknowledgmentRepository = require('../repositories/orderOcAcknowledgmentRepository');
const disputeRepository = require('../repositories/disputeRepository');
const orderComplaintRepository = require('../repositories/orderComplaintRepository');
const documentCrossVerificationRepository = require('../repositories/documentCrossVerificationRepository');
const documentRepository = require('../repositories/documentRepository');
const documentReviewRepository = require('../repositories/documentReviewRepository');
const emailLogRepository = require('../repositories/emailLogRepository');
const lookupRepository = require('../repositories/lookupRepository');
const uiTemplateService = require('../services/uiTemplateService');
const orderCostEntryRepository = require('../repositories/orderCostEntryRepository');
const orderLcDetailRepository = require('../repositories/orderLcDetailRepository');
const orderTravelExpenseRepository = require('../repositories/orderTravelExpenseRepository');
const orderFeedbackRepository = require('../repositories/orderFeedbackRepository');
const testimonialSuggestionService = require('../services/testimonialSuggestionService');
const orderLedgerService = require('../services/orderLedgerService');
const orderCrateRepository = require('../repositories/orderCrateRepository');
const orderFreightRepository = require('../repositories/orderFreightRepository');
const orderPackingRepository = require('../repositories/orderPackingRepository');
const notificationRepository = require('../repositories/notificationRepository');
const permissionRepository = require('../repositories/permissionRepository');
const orderPaymentStatusRepository = require('../repositories/orderPaymentStatusRepository');
const orderProductionRepository = require('../repositories/orderProductionRepository');
const orderProductRepository = require('../repositories/orderProductRepository');
const orderRepository = require('../repositories/orderRepository');
const orderCommentService = require('../services/orderCommentService');
const orderBlEndorsementRepository = require('../repositories/orderBlEndorsementRepository');
const orderShippingRepository = require('../repositories/orderShippingRepository');
const courierChargesService = require('../services/courierCharges');
const orderDraftBlReviewRepository = require('../repositories/orderDraftBlReviewRepository');
const orderStageRepository = require('../repositories/orderStageRepository');
const orderSupplierPoRepository = require('../repositories/orderSupplierPoRepository');
const orderBuyerPoDocumentRepository = require('../repositories/orderBuyerPoDocumentRepository');
const fileStoreRepository = require('../repositories/fileStoreRepository');
const { round2 } = require('../helpers/money'); // HNT-L01: PHP round()
const orderSupplierPoDocumentRepository = require('../repositories/orderSupplierPoDocumentRepository');
const piIntakeRepository = require('../repositories/piIntakeRepository');
const supplierRepository = require('../repositories/supplierRepository');
const logisticsPartnerRepository = require('../repositories/logisticsPartnerRepository');
const vendorDetailsRepository = require('../repositories/vendorDetailsRepository');
const orderVendorBillRepository = require('../repositories/orderVendorBillRepository');
const orderExpenseRepository = require('../repositories/orderExpenseRepository');
const supplierFactoryAddressRepository = require('../repositories/supplierFactoryAddressRepository');
const benefitSettlementService = require('../services/benefitSettlementService');
const userRepository = require('../repositories/userRepository');
const env = require('../config/env');
const emailService = require('../services/emailService');
const emailTemplateRepository = require('../repositories/emailTemplateRepository');
const referenceNumberService = require('../services/referenceNumberService');
const stageGateService = require('../services/stageGateService');
const documentGenerationService = require('../services/documentGenerationService');
const orderProfitabilityService = require('../services/orderProfitabilityService');
const clientPortalService = require('../services/clientPortalService');
const fileUploadService = require('../services/fileUploadService');
const testModeService = require('../services/testModeService');
const wetSignatureGuardService = require('../services/wetSignatureGuardService');
const partPaymentService = require('../services/partPaymentService');
const moneyHelper = require('../helpers/money');
const remittanceDifference = require('../services/remittanceDifference');
const { todayIst } = require('../helpers/dbDateTime');
const dates = require('../helpers/dates');

// Port of App\Controllers\OrderController.

function todayYmd() {
  return todayIst();
}

function addDaysYmd(fromYmd, days) {
  const d = fromYmd ? new Date(`${fromYmd}T00:00:00Z`) : new Date();
  d.setUTCDate(d.getUTCDate() + days);
  return d.toISOString().slice(0, 10);
}


function str(v, fallback = '') {
  return String(v ?? fallback).trim();
}

/**
 * Card-grid list (2026-09-23 redesign) — the filter chips are plain
 * query-string links (?status=...), no JS. Counts for the chip labels
 * always come from the full unfiltered set so a chip never has to be
 * clicked to know its count.
 */
async function index(req, res) {
  const seesAllOrders = !!req.permissions.view_all_orders;
  if ((await uiTemplateService.showsBoard(req))) {
    await indexKanban(req, res, seesAllOrders);
    return;
  }

  const all = await orderRepository.allVisibleTo(req.user.id, seesAllOrders);
  // Default to the Active tab, not All — most orders in the system at
  // any time are still in play, and staff opening this screen want to
  // see what's actually moving, not a completed/lost order buried in the
  // same list. "All" is now its own explicit choice (?status=all),
  // distinct from no query param at all, so a deliberate click on "All"
  // is remembered for that pageview exactly like every other tab.
  const statusFilter = String(req.query.status || '').trim() || 'active';
  // App audit 5 Dec 2026 (mockup a03): "Find an order" — order ref, client or buyer ref; the tab counts follow the search.
  const search = String(req.query.q || '').trim().slice(0, 100);
  const found = searchOrders(all, search, req.seesClient !== false);

  const counts = statusCounts(found);
  const filtered = filterByStatus(found, statusFilter);

  // External QA report U-02: with ~200 orders this page was 17,600px tall
  // on desktop (52,000px on a phone) — one unpaginated card-grid of every
  // matching order at once, only getting worse as data grows. Paginated
  // in-JS (not pushed down into the SQL itself) since orderRepository.all()
  // already has to compute every status's own total count for the filter
  // chips above regardless of which page is showing — the one query it
  // already runs stays the single source of truth for both.
  const ORDERS_PER_PAGE = 25;
  const totalFiltered = filtered.length;
  const totalPages = Math.max(1, Math.ceil(totalFiltered / ORDERS_PER_PAGE));
  const page = Math.max(1, Math.min(totalPages, parseInt(req.query.page, 10) || 1));
  const pageSlice = filtered.slice((page - 1) * ORDERS_PER_PAGE, page * ORDERS_PER_PAGE);

  // Precomputed here (not in the template) since Nunjucks has no min/max
  // filter — how many of the 9 mini-stage-track segments render filled.
  const remindDays = await require('../services/prospectService').reminderDays(); // D-394
  const orders = pageSlice.map((o) => withProspectLine(withFilledSegments(o), remindDays));

  res.renderView('orders/index', {
    orders,
    statusFilter,
    counts,
    page,
    totalPages,
    totalFiltered,
    perPage: ORDERS_PER_PAGE,
    search,
    seesAllOrders,
    // Owner hard rule 2026-11-01: a Kanban user who switched to the list can switch back.
    kanbanUser: (await uiTemplateService.resolve(req.user.ui_template_preference_id || null)) === 'kanban',
  }, 'layout/base');
}

/**
 * App audit 5 Dec 2026 (mockup a03): the Find box on the Orders list and board — the order reference, the buyer's
 * inquiry / PO reference and (only for someone who may see the client, D-214) the client's name.
 */
function searchOrders(all, search, seesClient) {
  const needle = String(search || '').trim().toLowerCase();
  if (needle === '') return all;
  return all.filter((o) => {
    const fields = [o.order_reference, o.buyer_inquiry_ref, o.buyers_po_ref];
    if (seesClient) fields.push(o.company_legal_name);
    return fields.some((f) => f !== null && f !== undefined && f !== '' && String(f).toLowerCase().includes(needle));
  });
}

/** The count per status filter (Standard list and Kanban board alike). */
/** Owner decision D-394: an order of a prospect client that is still active (the "Prospects" chip, badge and expiry line). */
function isProspectOrder(o) {
  return Number(o.client_is_prospect || 0) === 1 && o.status === 'active';
}

/** D-394: the card's "Prospect" badge and "No reply yet · expires …" line (red within the reminder days), same on the list and the board. */
function withProspectLine(o, remindDays) {
  if (!isProspectOrder(o)) return o;
  const prospectService = require('../services/prospectService');
  return {
    ...o,
    is_prospect_order: true,
    prospect_line: prospectService.orderExpiryLine(o.client_prospect_expires_on, remindDays),
    prospect_urgent: prospectService.isUrgent(o.client_prospect_expires_on, remindDays),
  };
}

/** D-408: '2026-11-22 17:40:02' → '22 Nov 2026, 17:40' (PHP date('j M Y, H:i')). */
function dayMonthYearTime(value) {
  const m = String(value || '').match(/^(\d{4})-(\d{2})-(\d{2})[ T](\d{2}):(\d{2})/);
  if (!m) return String(value || '');
  const months = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
  return `${Number(m[3])} ${months[Number(m[2]) - 1]} ${m[1]}, ${m[4]}:${m[5]}`;
}

function statusCounts(all) {
  const counts = { all: all.length, active: 0, overdue: 0, prospects: 0, shipped_docs_sent: 0, complete: 0, lost: 0, cancellation_requested: 0, cancelled: 0 };
  for (const o of all) {
    if (o.is_overdue) counts.overdue++;
    if (Number(o.cancellation_pending)) counts.cancellation_requested++; // D-408: a cancellation waits for approval (the order is still active)
    if (isProspectOrder(o)) counts.prospects++;
    if (Object.prototype.hasOwnProperty.call(counts, o.status)) counts[o.status]++;
  }
  return counts;
}

/** The orders a status filter keeps. */
function filterByStatus(all, statusFilter) {
  if (statusFilter === 'all') return all;
  if (statusFilter === 'overdue') return all.filter((o) => !!o.is_overdue);
  if (statusFilter === 'prospects') return all.filter(isProspectOrder);
  if (statusFilter === 'cancellation_requested') return all.filter((o) => !!Number(o.cancellation_pending));
  if (['active', 'shipped_docs_sent', 'complete', 'lost', 'cancelled'].includes(statusFilter)) return all.filter((o) => o.status === statusFilter);
  return all.filter((o) => o.status === 'active');
}

// Precomputed here (not in the template) since Nunjucks has no min/max
// filter — how many of the 9 mini-stage-track segments render filled
// (lost/cancelled: the first one, as PHP).
function withFilledSegments(o) {
  // D-257: a Domestic Trade order (or an Import & Distribution local sale) shows its own 8 stages and its ₹ amount.
  if (o.dom_stage !== null && o.dom_stage !== undefined) {
    const stages = require('../services/domesticOrderService').STAGES;
    const keys = Object.keys(stages);
    const stageTotal = keys.length;
    const number = keys.indexOf(o.dom_stage) + 1;
    return {
      ...o,
      current_stage_number: number,
      current_stage_name: stages[o.dom_stage] || o.dom_stage,
      incoterm_code: null,
      stage_total: stageTotal,
      amount_text: `INR ${Number(o.dom_amount).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}${Number(o.dom_amount_with_gst) ? '' : ' + GST'}`,
      filled_segments: (o.status === 'complete' || o.status === 'shipped_docs_sent') ? stageTotal : ((o.status === 'lost' || o.status === 'cancelled') ? 1 : number),
    };
  }
  const stageTotal = 9;
  return {
    ...o,
    filled_segments: (o.status === 'complete' || o.status === 'shipped_docs_sent') ? stageTotal : ((o.status === 'lost' || o.status === 'cancelled') ? 1 : (o.current_stage_number || 0)),
  };
}

/**
 * docs/schema.sql Section BQ — the Kanban UI template's Orders list:
 * every active order as a card in its own Stage 1-9 column (the
 * pipeline staff actually work through), plus a "Docs Sent" and a
 * "Complete" column for the two closure phases. Lost/Cancelled orders
 * aren't given full board columns of their own — they're dead ends,
 * not pipeline stages — so they're rolled up into a compact summary
 * instead, same as every other real Kanban board treats a "won/lost"
 * outcome. Same status filters as the list, opening on Active like it
 * (QA Round 7, R7-N08). Not paged yet: paging the board waits for the
 * owner's answer to Q-R7-2.
 */
async function indexKanban(req, res, seesAllOrders) {
  const all = await orderRepository.allVisibleTo(req.user.id, seesAllOrders);
  // Owner hard rule 2026-11-01: the board has the same status filters (with counts) as the list.
  // QA Round 7, R7-N08: no filter = Active, exactly as the Standard list opens; Lost and Cancelled get columns when chosen.
  const statusFilter = String(req.query.status || '').trim() || 'active';
  const search = String(req.query.q || '').trim().slice(0, 100); // the same Find box as the list
  const found = searchOrders(all, search, req.seesClient !== false);
  const visible = filterByStatus(found, statusFilter);
  const remindDays = await require('../services/prospectService').reminderDays(); // D-394

  const columns = [];
  for (const st of await lookupRepository.stagesMaster()) {
    columns.push({ key: `stage${st.stage_number}`, stage: Number(st.stage_number), title: st.stage_name, orders: [] });
  }
  // D-257: Domestic Trade orders (and local sales) work through their own stages — one column each, only when there are such orders.
  const domStages = { ...require('../services/domesticOrderService').STAGES };
  delete domStages.closed; // a closed one is Complete
  if (visible.some((o) => o.dom_stage !== null && o.dom_stage !== undefined && o.status === 'active')) {
    for (const [k, label] of Object.entries(domStages)) columns.push({ key: `dom_${k}`, stage: null, title: `Domestic · ${label}`, orders: [] });
  }
  columns.push({ key: 'shipped_docs_sent', stage: null, title: 'Docs Sent — Awaiting Benefits', orders: [] });
  columns.push({ key: 'complete', stage: null, title: 'Complete', orders: [] });
  if (['all', 'lost', 'cancelled', 'overdue'].includes(statusFilter)) {
    columns.push({ key: 'lost', stage: null, title: 'Lost', orders: [] });
    columns.push({ key: 'cancelled', stage: null, title: 'Cancelled', orders: [] });
  }
  for (const o of visible) {
    let key = o.status === 'active' ? `stage${(o.current_stage_number || 1) || 1}` : String(o.status);
    if (o.dom_stage !== null && o.dom_stage !== undefined && o.status === 'active') key = `dom_${o.dom_stage}`;
    const col = columns.find((c) => c.key === key);
    if (col) col.orders.push(withProspectLine(withFilledSegments(o), remindDays));
  }
  // Owner decision 1 Nov 2026 (A-5, Q-R7-2): each column pages like the list — the latest 25 cards,
  // then "Show more" adds 25 at a time (?more_<column>=50, 75, …). The count shows the whole column.
  const PER_COLUMN = 25;
  const moreParams = Object.fromEntries(Object.entries(req.query || {}).filter(([k]) => k.startsWith('more_')));
  for (const col of columns) {
    let shown = Math.max(PER_COLUMN, parseInt(req.query[`more_${col.key}`], 10) || 0);
    shown = Math.ceil(shown / PER_COLUMN) * PER_COLUMN;
    col.total = col.orders.length;
    col.orders = col.orders.slice(0, shown);
    col.moreUrl = col.total > shown
      ? `/orders?${new URLSearchParams({ status: statusFilter, ...(search ? { q: search } : {}), ...moreParams, [`more_${col.key}`]: String(shown + PER_COLUMN) }).toString()}#col-${col.key}`
      : null;
  }

  res.renderView('orders/index_kanban', {
    columns,
    counts: statusCounts(found),
    statusFilter,
    search,
    totalActive: found.filter((o) => o.status === 'active').length,
    seesAllOrders,
  }, 'layout/base');
}

async function archivedIndex(req, res) {
  res.renderView('orders/archived', { orders: await orderRepository.allArchived(req.user.id, req.permissions) }, 'layout/base');
}

/**
 * Visibility-only, never a deletion path — see schema.sql Section W. No
 * reason is required (matches the toggle-active precedent for a
 * reversible, non-destructive state flip); the confirm() dialog on the
 * button is what stands in for a deliberate-action check here.
 */
async function archive(req, res) {
  const orderId = parseInt(req.params.id, 10);
  const order = await orderRepository.find(orderId);
  if (!order) {
    flash.set(req, 'error', 'Order not found.');
    res.redirect('/orders');
    return;
  }
  await orderRepository.archive(orderId, req.user.id);
  await auditLogRepository.log(req.user.id, 'ORDER_ARCHIVED', 'orders', orderId, 'is_archived', '0', '1');
  flash.set(req, 'success', `${order.order_reference} archived — it no longer appears in the main Orders list. Nothing was deleted; view it any time from Archived Orders.`);
  res.redirect('/orders');
}

async function unarchive(req, res) {
  const orderId = parseInt(req.params.id, 10);
  const order = await orderRepository.find(orderId);
  if (!order) {
    flash.set(req, 'error', 'Order not found.');
    res.redirect('/orders/archived');
    return;
  }
  await orderRepository.unarchive(orderId);
  await auditLogRepository.log(req.user.id, 'ORDER_UNARCHIVED', 'orders', orderId, 'is_archived', '1', '0');
  flash.set(req, 'success', `${order.order_reference} restored to the main Orders list.`);
  res.redirect(`/orders/${orderId}`);
}

/**
 * Order-Edit feature — "repeat order" for a client who's ordered before,
 * even long after the original closed. Never touches the source order
 * (no gate needed there — nothing about it changes) and the new order
 * starts fresh at Stage 1, exactly like one created by hand through
 * /orders/create.
 */
async function duplicateOrder(req, res) {
  const orderId = parseInt(req.params.id, 10);
  const order = await orderRepository.find(orderId);
  if (!order) {
    flash.set(req, 'error', 'Order not found.');
    res.redirect('/orders');
    return;
  }
  const newOrderId = await orderDuplicationService.duplicate(orderId, req.user.id);
  flash.set(req, 'success', `Duplicated ${order.order_reference} into a new order — review and adjust it below before proceeding.`);
  res.redirect(`/orders/${newOrderId}/edit`);
}

async function create(req, res) {
  // Owner decision D-257 Phase 2: someone working in Domestic Trade creates a domestic order.
  const domId = await require('../services/domesticOrderService').divisionId();
  const impId = await require('../services/domesticOrderService').divisionId('IMP'); // D-257 Phase 3: Import & Distribution sells through the same form
  const curId = require('../services/divisionService').currentId();
  if (curId !== null && (curId === domId || curId === impId)) {
    res.redirect('/domestic/orders/create');
    return;
  }
  const preselectedClientId = req.query.client_id ? (parseInt(req.query.client_id, 10) || null) : null;
  const incoterms = await lookupRepository.incoterms();

  // Batch 3 #4 — if we're showing this page again after a validation failure on submit,
  // re-populate the whole form (including product rows) instead of making the user
  // retype everything.
  const old = flash.pullOld(req);

  // 90-item backlog #41/#46: the first time staff open this form for a
  // client just converted from a Quotation-intake submission (no
  // validation-retry `old` data yet), prefill the commercial terms the
  // buyer actually asked for — otherwise Incoterm/container type
  // silently default away from what was requested.
  //
  // 90-item backlog "feedback-loop fix": the guard above only checked
  // "no validation-retry data yet", so this kept firing on EVERY later
  // New Order form for the same client too — a second, third, Nth order
  // all silently re-prefilled from that client's very first intake,
  // feeding the same stale commercial terms back in indefinitely even
  // once the buyer's actual preference had moved on. Added
  // clientHasNoOrdersYet so this only ever applies to the client's
  // genuinely first order, immediately following conversion — once they
  // have any order on record, staff type this order's own terms instead
  // of inheriting an aging intake.
  const clientHasNoOrdersYet = preselectedClientId
    ? (await orderRepository.forClient(preselectedClientId)).length === 0
    : false;
  if (Object.keys(old).length === 0 && preselectedClientId && clientHasNoOrdersYet) {
    const intake = await clientIntakeRepository.latestConvertedForClient(preselectedClientId);
    if (intake) {
      if (intake.incoterm_preference) {
        const match = incoterms.find(
          (i) => String(i.code).trim().toLowerCase() === String(intake.incoterm_preference).trim().toLowerCase()
        );
        if (match) old.incoterm_id = match.id;
      }
      if (intake.container_type_text) old.container_type = intake.container_type_text;
      if (intake.port_of_discharge_text) old.port_of_discharge_text = intake.port_of_discharge_text;
    }
  }

  // 90-item backlog "default weight/volume values": Total CBM/Gross
  // Weight/Net Weight used to start every New Order form blank, same as a
  // brand-new Package Type/Package Count did before those gained a
  // configurable default — staff typed the same typical figure on nearly
  // every order anyway. Only fills a gap; never overwrites a value
  // already in `old` (a validation retry, or the intake-prefill block
  // above, both win as-is).
  // Owner report (2026-10-26): start from the COO type the client gave us
  // (Quotation/PI details or their client record).
  if (preselectedClientId && old.coo_type === undefined) {
    const clientCoo = String(((await clientRepository.find(preselectedClientId)) || {}).coo_type || '');
    if (clientCoo !== '' && clientCoo !== 'To Be Confirmed') old.coo_type = clientCoo;
  }
  if (old.estimated_total_cbm === undefined) old.estimated_total_cbm = await companySettingsRepository.get('default_estimated_total_cbm');
  if (old.estimated_gross_weight_kg === undefined) old.estimated_gross_weight_kg = await companySettingsRepository.get('default_estimated_gross_weight_kg');
  if (old.estimated_net_weight_kg === undefined) old.estimated_net_weight_kg = await companySettingsRepository.get('default_estimated_net_weight_kg');

  const allClients = await clientRepository.all();
  res.renderView(
    'orders/create',
    {
      qtyLevels: await quantityLimits.browserLevels(), // item 10a
      qtyMessage: quantityLimits.MESSAGE,
      // Owner decision (2 Nov 2026, Q-6b): soft ECGC warning for a pre-selected buyer.
      ecgcNew: await (async () => {
        const cid = parseInt(old.client_id || preselectedClientId || 0, 10) || 0;
        return cid > 0 ? require('../services/complianceTrackingService').ecgcPosition(cid) : null;
      })(),
      clients: allClients,
      // D-257: company level, several active divisions, "All divisions" chosen — the form asks which division.
      divisionChoices: (await require('../services/divisionService').needsChoiceOnCreate()) ? await require('../services/divisionService').active() : null,
      incoterms,
      currencies: await lookupRepository.currencies(),
      loadingPorts: await lookupRepository.ports('loading'),
      dischargePorts: await lookupRepository.ports('discharge'),
      paymentPresets: await lookupRepository.paymentPresets(),
      cooTypes: await lookupRepository.dropdownOptions('coo_type'),
      containerTypes: await lookupRepository.dropdownOptions('container_type'),
      units: await lookupRepository.dropdownOptions('unit'),
      // Owner decision D-245 P2: "Pick from Products" fills the quote price of whoever sells (selling-visible people only).
      ...(await pickerViewData(req, true)),
      packageTypes: await lookupRepository.dropdownOptions('package_type'),
      surfaceFinishes: await lookupRepository.dropdownOptions('surface_finish'),
      hsCodes: await hsCodeRepository.active(),
      preselectedClientId,
      // Owner, 14 Nov 2026 (D-375): opened from a client's page, the drop-down offers only that client.
      onlyClient: preselectedClientId ? (allClients.find((c) => Number(c.id) === Number(preselectedClientId)) || null) : null,
      old,
      // D-402 (21 Nov 2026): the data-ins-* attributes the insurance calculator reads (values already HTML-escaped).
      // Only for users who may see selling prices (the calculator shows the FOB value); others get it filled on save.
      insuranceAttrs: moneyVisibility.can(req.permissions, 'selling') ? await require('../services/marineInsurance').formAttributeHtml() : '',
    },
    'layout/base'
  );
}

async function store(req, res) {
  const user = req.user;
  const body = req.body;

  const clientId = parseInt(body.client_id || 0, 10);
  const client = clientId ? await clientRepository.find(clientId) : null;
  if (!client) {
    flash.set(req, 'error', 'Please select a valid client.');
    flash.setOld(req, body);
    res.redirect('/orders/create');
    return;
  }
  // QA-5 ORD-04: the create-order dropdown only ever lists active clients
  // (clientRepository.all()), but find() here has no is_active filter — a
  // direct/forged POST, or a client deactivated in the moment between page
  // load and submit, otherwise sailed straight through to a new order for
  // a client the business has already cut off.
  if (!client.is_active) {
    flash.set(req, 'error', 'This client is not active — reactivate them before creating a new order.');
    flash.setOld(req, body);
    res.redirect('/orders/create');
    return;
  }
  // D-257: the order's division — the creator's own, or the one a company-level person chose.
  const divisionService = require('../services/divisionService');
  const chosenDivision = body.division_id !== undefined && body.division_id !== '' ? parseInt(body.division_id, 10) : null;
  if ((await divisionService.needsChoiceOnCreate()) && (chosenDivision === null || !(await divisionService.find(chosenDivision)))) {
    flash.set(req, 'error', 'Please choose the division this order belongs to.');
    flash.setOld(req, body);
    res.redirect('/orders/create');
    return;
  }
  if (!divisionService.seesAll() && !(await divisionService.allowsClient(clientId))) {
    flash.set(req, 'error', 'Please select a valid client.');
    flash.setOld(req, body);
    res.redirect('/orders/create');
    return;
  }
  const newOrderDivision = await divisionService.forNewRecord(chosenDivision);

  const incotermId = parseInt(body.incoterm_id || 0, 10);
  const currencyId = parseInt(body.currency_id || 0, 10);
  const paymentPresetId = parseInt(body.payment_preset_id || 0, 10);
  if (incotermId && paymentPresetId && !currencyId) {
    // UI-013 (13 Nov 2026): the currency starts at "Choose…" on the New Order form.
    flash.set(req, 'error', 'Choose the order currency.');
    flash.setOld(req, body);
    res.redirect(`/orders/create?client_id=${clientId}`);
    return;
  }
  if (!incotermId || !currencyId || !paymentPresetId) {
    flash.set(req, 'error', 'Incoterm, currency, and a payment preset are all required.');
    flash.setOld(req, body);
    res.redirect(`/orders/create?client_id=${clientId}`);
    return;
  }
  // Owner decision D-376 (14 Nov 2026): the container type is required.
  if (!str(body.container_type)) {
    flash.set(req, 'error', 'Choose the container type.');
    flash.setOld(req, body);
    res.redirect(`/orders/create?client_id=${clientId}`);
    return;
  }
  // Owner decision D-257 Phase 2: rupees are for Domestic Trade orders only; a domestic order has its own form.
  const inrCurrency = await db.queryOne("SELECT 1 AS x FROM currencies WHERE id = :id AND code = 'INR'", { id: currencyId });
  const domDivisionId = await require('../services/domesticOrderService').divisionId();
  const impDivisionId = await require('../services/domesticOrderService').divisionId('IMP');
  const postedDivision = parseInt(body.division_id || 0, 10);
  if (inrCurrency || (domDivisionId !== null && postedDivision === domDivisionId) || (impDivisionId !== null && postedDivision === impDivisionId)) {
    flash.set(req, 'error', 'Orders in rupees belong to Domestic Trade: use New domestic order.');
    flash.setOld(req, body);
    res.redirect(`/orders/create?client_id=${clientId}`);
    return;
  }
  // QA Round 5, R5-29: a wrong number is refused with a message, never a database error.
  const numberError = fieldValidator.orderNumbers(body);
  if (numberError) {
    flash.set(req, 'error', numberError);
    flash.setOld(req, body);
    res.redirect(`/orders/create?client_id=${clientId}`);
    return;
  }

  const descriptions = [].concat(body.product_description || []);
  const hasAtLeastOneProduct = descriptions.some((d) => str(d) !== '');
  if (!hasAtLeastOneProduct) {
    flash.set(req, 'error', 'At least one product line (with a description) is required.');
    flash.setOld(req, body);
    res.redirect(`/orders/create?client_id=${clientId}`);
    return;
  }

  // Owner decision D-385 (18 Nov 2026): each row's Sold as sets its HS code (only the MD / ED change it,
  // with a reason), the units it may use and the finishes; checked before anything is written.
  const rowSoldAs = {};
  {
    const productForms = require('../services/productForms');
    const storeCurrency = (await lookupRepository.currencies()).find((c) => Number(c.id) === currencyId);
    const canOverrideHs = productForms.canOverride(req);
    const postedSpecs = body.product_hs_spec_id !== undefined ? [].concat(body.product_hs_spec_id) : null;
    body.product_hs_code = [].concat(body.product_hs_code ?? []);
    for (let i = 0; i < descriptions.length; i++) {
      if (str(descriptions[i]) === '') continue;
      rowSoldAs[i] = await productForms.checkLine({
        line_no: i + 1,
        posted_spec: postedSpecs !== null ? String(postedSpecs[i] ?? '') : null,
        catalog_product_id: await catalogProductInput([].concat(body.product_catalog_id || [])[i]),
        line_type: 'goods',
        currency_code: storeCurrency ? String(storeCurrency.code) : '',
        hs_code: String(body.product_hs_code[i] ?? ''),
        hs_override_reason: String([].concat(body.product_hs_override_reason ?? [])[i] ?? ''),
        unit: String([].concat(body.product_unit ?? [])[i] ?? ''),
        selection: require('../services/orderLinePricing').selectionInput([].concat(body.product_spec_json || [])[i] ?? ''),
        existing: null,
        can_override: canOverrideHs,
      });
      if (rowSoldAs[i].refusal !== null) {
        flash.set(req, 'error', rowSoldAs[i].refusal);
        flash.setOld(req, body);
        res.redirect(`/orders/create?client_id=${clientId}`);
        return;
      }
      if (rowSoldAs[i].spec !== null) body.product_hs_code[i] = String(rowSoldAs[i].hs_code);
    }
  }

  // HS code must come from the master list (docs/schema.sql Section AB) —
  // never freehand — so a typo or an invalid code can never reach an
  // order. Checked here, before anything is written, so a bad code never
  // leaves a half-created order behind.
  {
    const hsCodesInput = [].concat(body.product_hs_code || []);
    for (let i = 0; i < descriptions.length; i++) {
      if (str(descriptions[i]) === '') continue;
      const hsCode = str(hsCodesInput[i]);
      if (hsCode === '' || !(await hsCodeRepository.isActiveCode(hsCode))) {
        flash.set(req, 'error', `HS code "${hsCode}" is not on the HS Code master list — add it there first (HS Codes, under Admin) before using it on an order.`);
        flash.setOld(req, body);
        res.redirect(`/orders/create?client_id=${clientId}`);
        return;
      }
    }
  }

  // D-270 (point 25): each row's piece size and its options with the typed thickness applied.
  const rowSizes = {};
  const rowSels = {};
  // QA-5 ORD-05/ORD-06: quantity/unit price used to be passed straight
  // through as raw strings all the way to a DECIMAL column bind — a
  // non-numeric value crashed with an unhandled
  // ER_TRUNCATED_WRONG_VALUE_FOR_FIELD deep in orderProductRepository.add(),
  // by which point the order/stage/payment-status rows were already
  // committed, and a negative quantity was never rejected at all. Checked
  // here, same "before anything is written" placement as the HS-code check
  // above.
  // Owner decision D-339: a new order prints the detailed product table — each row's No. of
  // pieces works out its quantity here (the browser's figure is never trusted).
  const rowPieces = {};
  for (let i = 0; i < descriptions.length; i++) {
    if (str(descriptions[i]) === '') continue;
    rowPieces[i] = piecesInput(body, i, false);
    if (rowPieces[i][2] !== null) {
      flash.set(req, 'error', `Product line ${i + 1}: ${rowPieces[i][2]}`);
      flash.setOld(req, body);
      res.redirect(`/orders/create?client_id=${clientId}`);
      return;
    }
  }
  {
    const quantitiesInput = [].concat(body.product_quantity || []);
    const unitPricesInput = [].concat(body.product_unit_price || []);
    const quantityTbcInput = body.product_quantity_tbc || {};
    const unitsInput = [].concat(body.product_unit || []);
    const confirmInput = [].concat(body[`product_${quantityLimits.TICK}`] || []);
    for (let i = 0; i < descriptions.length; i++) {
      if (str(descriptions[i]) === '') continue;
      const quantityError = orderLineValidator.checkLine(quantitiesInput[i], !!quantityTbcInput[i], unitPricesInput[i])
        // Owner decision item 10a: above about 20 containers of its unit, only with "I confirm this quantity".
        || await quantityLimits.check(str(quantitiesInput[i]), str(unitsInput[i]), !!quantityTbcInput[i], str(confirmInput[i]) === '1');
      if (quantityError) {
        flash.set(req, 'error', `Product line ${i + 1}: ${quantityError}`);
        flash.setOld(req, body);
        res.redirect(`/orders/create?client_id=${clientId}`);
        return;
      }
      const priceError = orderLineValidator.checkUnitPrice(unitPricesInput[i]);
      if (priceError) {
        flash.set(req, 'error', `Product line ${i + 1}: ${priceError}`);
        flash.setOld(req, body);
        res.redirect(`/orders/create?client_id=${clientId}`);
        return;
      }
      // Owner decision D-245 P2: on a USD order goods lines come from Products; never below the product's minimum price.
      const currency = (await lookupRepository.currencies()).find((c) => Number(c.id) === currencyId);
      const pick = await require('../services/orderLinePricing').pickRefusal(currency ? currency.code : '', await catalogProductInput([].concat(body.product_catalog_id || [])[i]), 'goods', [].concat(body.product_catalog_id || [])[i]);
      if (pick !== null) {
        flash.set(req, 'error', `Product line ${i + 1}: ${pick}`);
        flash.setOld(req, body);
        res.redirect(`/orders/create?client_id=${clientId}`);
        return;
      }
      // D-270 (point 25): the row's piece size; a typed thickness chooses the Thickness option.
      const [rowSize, sizeError] = lineSizeInput(body, i);
      const rowCatalogId = await catalogProductInput([].concat(body.product_catalog_id || [])[i]);
      const olpRow = require('../services/orderLinePricing');
      const [rowSel, syncError] = sizeError === null
        ? await olpRow.syncThickness(rowCatalogId, olpRow.selectionInput([].concat(body.product_spec_json || [])[i] ?? ''), rowSize.piece_thickness_cm)
        : [null, null];
      rowSizes[i] = rowSize;
      rowSels[i] = rowSel;
      // D-348: a line picked from Products has its Thickness and Size / format chosen.
      // D-385: with a Sold as, what is needed follows the unit instead.
      const specRefusal = sizeError === null && syncError === null
        ? ((rowSoldAs[i] || {}).spec
          ? await require('../services/productForms').unitNeedsRefusal(i + 1, str([].concat(body.product_unit || [])[i]) || null, rowSize, rowCatalogId, rowSel)
          : await olpRow.requiredSpecsRefusal(i + 1, rowCatalogId, 'goods', rowSel))
        : null;
      if (specRefusal !== null) {
        flash.set(req, 'error', specRefusal);
        flash.setOld(req, body);
        res.redirect(`/orders/create?client_id=${clientId}`);
        return;
      }
      const refusal = sizeError ?? syncError ?? await olpRow.saveRefusal(
        { client_id: clientId, currency_code: currency ? currency.code : '' },
        rowCatalogId,
        'goods', str(unitPricesInput[i]) || null, seesPriceBuildup(req),
        // D-255: the row's chosen specification options and unit.
        rowSel,
        str([].concat(body.product_unit || [])[i]) || null,
        null,
        rowSize
      );
      if (refusal !== null) {
        flash.set(req, 'error', `Product line ${i + 1}: ${refusal}`);
        flash.setOld(req, body);
        res.redirect(`/orders/create?client_id=${clientId}`);
        return;
      }
    }
  }

  const portOfDischargeId = body.port_of_discharge_id ? parseInt(body.port_of_discharge_id, 10) : null;
  const portOfDischargeText = str(body.port_of_discharge_text);
  // External QA report R-13: validated here, before the (synchronous)
  // createWithNextSequence builder callback below, since that callback
  // cannot itself await.
  const sanitizedCooType = await lookupRepository.sanitizeOption('coo_type', str(body.coo_type));

  // Owner decision 4 Nov 2026 (D1): NC/SC/ORD/{YY}/{DDMM}{NNN}, a daily counter.
  const orderReferenceNew = await divisionService.withDivision(newOrderDivision, () => referenceNumberService.generateOrderReference());
  const testModeEnabled = await testModeService.isEnabled();
  const quotationValidityDays = parseInt((await companySettingsRepository.get('quotation_validity_days')) || '30', 10);

  // QA-5 ORD-05: the order row, its stage/payment-status rows, and every
  // product line used to be inserted as separate, unwrapped statements —
  // any failure partway through (the crash this defect was originally
  // reported for, or any other insert error) left a real, visible
  // "half-created" order behind with no products or stages. The input
  // validation above now rules out the specific known trigger, but this
  // transaction is what actually guarantees the "no half-created order"
  // property in general: any failure anywhere in this block rolls back the
  // order row itself along with everything else.
  const createdLineIds = [];
  const createdLarge = [];
  const createdSpecs = [];
  const createdSizes = [];
  const createdPieces = []; // D-339
  const createdSoldAs = []; // D-385
  const { orderId, orderReference } = await divisionService.withDivision(newOrderDivision, () => db.transaction(async (trx) => {
    // QA-5 CONC-03: sequence-number reservation and the order INSERT now
    // happen atomically inside createWithNextSequence() (a single
    // transaction holding a row lock for this client) — see its docblock in
    // orderRepository.js. order_reference embeds the sequence number, so it
    // can only be built once buildFields(sequenceNo) is called with the
    // safely-reserved value.
    const result = await orderRepository.createWithNextSequence(
      clientId,
      (sequenceNo) => ({
      order_reference: orderReferenceNew,
        buyer_inquiry_ref: client.client_unique_number,
        payment_preset_id: paymentPresetId,
        incoterm_id: incotermId,
        port_of_loading_id: body.port_of_loading_id ? parseInt(body.port_of_loading_id, 10) : null,
        port_of_discharge_id: portOfDischargeId,
        port_of_discharge_text: portOfDischargeId ? null : portOfDischargeText || null,
        currency_id: currencyId,
        coo_type: sanitizedCooType || client.coo_type || 'To Be Confirmed',
        include_annexure_a: !!body.include_annexure_a,
        special_requirements: str(body.special_requirements) || null,
        container_type: str(body.container_type) || null,
        estimated_total_cbm: str(body.estimated_total_cbm),
        estimated_gross_weight_kg: str(body.estimated_gross_weight_kg),
        estimated_net_weight_kg: str(body.estimated_net_weight_kg),
        estimated_package_count: str(body.estimated_package_count) || null,
        estimated_package_type: str(body.estimated_package_type) || null,
        est_lead_time_text: str(body.est_lead_time_text) || null,
        lead_time_min_days: body.lead_time_min_days !== undefined && body.lead_time_min_days !== '' ? parseInt(body.lead_time_min_days, 10) : null,
        lead_time_max_days: body.lead_time_max_days !== undefined && body.lead_time_max_days !== '' ? parseInt(body.lead_time_max_days, 10) : null,
        sailing_lead_time_min_days: body.sailing_lead_time_min_days !== undefined && body.sailing_lead_time_min_days !== '' ? parseInt(body.sailing_lead_time_min_days, 10) : null,
        sailing_lead_time_max_days: body.sailing_lead_time_max_days !== undefined && body.sailing_lead_time_max_days !== '' ? parseInt(body.sailing_lead_time_max_days, 10) : null,
        indicative_freight_amount: str(body.indicative_freight_amount),
        indicative_insurance_amount: str(body.indicative_insurance_amount),
        buyers_po_ref: 'NIL',
        quotation_date: todayYmd(),
        quotation_valid_until: addDaysYmd(todayYmd(), quotationValidityDays),
      }),
      user.id,
      trx
    );
    const { orderId } = result;
    if (testModeEnabled) {
      await orderRepository.markTest(orderId, trx);
    }
    // D-441 (2 Dec 2026): the order's own country of destination (empty = the client's, copied above).
    const codNew = String(req.body.country_of_destination || '').trim();
    if (codNew !== '' && require('../helpers/countryList').names().includes(codNew)) {
      await trx.execute('UPDATE orders SET country_of_destination = :c WHERE id = :id', { c: codNew, id: orderId });
    }

    await orderStageRepository.initializeForOrder(orderId, trx);
    await orderPaymentStatusRepository.initializeForOrder(orderId, trx);

    const dimensions = [].concat(body.product_dimensions || []);
    const finishes = [].concat(body.product_finish || []);
    const quantities = [].concat(body.product_quantity || []);
    const quantityTbcFlags = body.product_quantity_tbc || {};
    const units = [].concat(body.product_unit || []);
    const unitPrices = [].concat(body.product_unit_price || []);
    const hsCodes = [].concat(body.product_hs_code || []);
    // Owner decision 2 Nov 2026 (D-240): the product each line was picked from.
    const catalogIds = [].concat(body.product_catalog_id || []);
    const pickedIds = [];
    for (const v of catalogIds) pickedIds.push(await catalogProductInput(v));

    let lineNo = 1;
    for (let i = 0; i < descriptions.length; i++) {
      const description = str(descriptions[i]);
      if (description === '') continue; // blank row — skip rather than insert an empty product
      const quantityIsTbc = !!(Array.isArray(quantityTbcFlags) ? quantityTbcFlags[i] : quantityTbcFlags[i]);
      const lineId = await orderProductRepository.add(
        orderId,
        lineNo++,
        description,
        str(dimensions[i]) || dimensionsFromSize(rowSizes[i] || {}),
        str(finishes[i]) || null,
        str(quantities[i]) || null,
        quantityIsTbc,
        str(units[i]) || null,
        str(unitPrices[i]) || null,
        str(hsCodes[i]),
        trx
      );
      // Owner decision 2 Nov 2026 (D-240): the product it was picked from; who set its price.
      await orderProductRepository.setCatalogProduct(lineId, pickedIds[i] || null, trx);
      if (str(unitPrices[i]) !== '') await orderProductRepository.setPriceSetBy(lineId, user.id, trx);
      createdLineIds.push(lineId);
      // Owner decision item 10a: a confirmed large quantity is audited (after the order is saved).
      if (await quantityLimits.isLarge(str(quantities[i]), str(units[i]), quantityIsTbc)) createdLarge.push([lineId, description, str(quantities[i]), str(units[i])]);
      createdSpecs.push(rowSels[i] !== undefined ? rowSels[i] : require('../services/orderLinePricing').selectionInput([].concat(body.product_spec_json || [])[i] ?? ''));
      createdSizes.push(rowSizes[i] || {});
      createdPieces.push(rowPieces[i] || [null, null, null]);
      createdSoldAs.push(rowSoldAs[i] || null);
    }

    return result;
  }));

  // External QA report L-23: order creation was never audit-logged.
  // D-402 (21 Nov 2026): a CIF order saved without an insurance figure gets the calculated one.
  await require('../services/marineInsurance').fillIfEmpty(orderId);
  await require('../services/marineInsurance').rememberBasis(orderId); // D-405
  await auditLogRepository.log(user.id, 'ORDER_CREATED', 'orders', orderId, 'order_reference', null, orderReference);
  // Owner decision D-245 P2: a line below its floor goes to the MD for approval.
  for (let k = 0; k < createdLineIds.length; k++) {
    await require('../services/orderLinePricing').saveSelection(createdLineIds[k], createdSpecs[k] ?? null, null);
    await orderProductRepository.setPieceSize(createdLineIds[k], createdSizes[k] || {});
    await orderProductRepository.setPieces(createdLineIds[k], (createdPieces[k] || [])[0] ?? null, (createdPieces[k] || [])[1] ?? null);
    // D-385: the row's Sold as; a changed HS code is audited with its reason.
    await saveLineSoldAs(createdLineIds[k], createdSoldAs[k] ?? null, user.id, k + 1);
  }
  for (const lineId of createdLineIds) await require('../services/orderLinePricing').afterSave(lineId, null, user.id);
  for (const [lineId, lineText, qty, unit] of createdLarge) await quantityLimits.audit(user.id, 'order_products', lineId, lineText, qty, unit);

  // QA Round 5, R5-03: terms needing MD/ED approval — tell the approvers.
  if (await paymentTermsApprovalService.isPending(orderId)) {
    for (const approverUserId of await permissionRepository.usersWithPermission('approve_payment_terms')) {
      await notificationRepository.create(approverUserId, null, 'payment_terms_approval_needed', orderId, `Order ${orderReference}: payment terms need your approval before the Quotation can be generated.`);
    }
  }

  flash.set(req, 'success', `Order ${orderReference} created for ${client.company_legal_name}.`);
  // Owner decision (2 Nov 2026, Q-6b): a soft warning when the buyer's open orders now exceed the ECGC limit.
  const ecgc = await require('../services/complianceTrackingService').ecgcPosition(Number(client.id));
  if (ecgc.limit !== null && ecgc.over_limit) {
    flash.set(req, 'warning', require('../services/moneyVisibility').can(req.permissions, 'selling')
      ? `ECGC: ${ecgc.warning}`
      : "ECGC: this buyer's open orders are above (or outside) the ECGC-approved credit limit — check with Finance.");
  }
  res.redirect(`/orders/${orderId}`);
}

/**
 * Order-Edit feature — the core fields set once at order creation had no
 * edit path at all until now. Deliberately excludes payment terms
 * (advance/balance %, balance trigger/days) — those change through the
 * Amendments module specifically, never here, so there's exactly one
 * place that changes payment terms. Freely editable before Order
 * Confirmation (Stage 4); gated by orderEditGuard from Stage 4 on.
 */
async function editDetails(req, res) {
  const orderId = parseInt(req.params.id, 10);
  const order = await orderRepository.find(orderId);
  if (!order) {
    res.status(404).send('Order not found.');
    return;
  }
  // QA Round 6, R6-N27: taken from the saved order, before defaults or typed values are shown in the form.
  const editFingerprint = editFingerprintHelper.of(order, orderRepository.EDIT_DETAIL_FIELDS);
  // Owner request (2026-10-25): show the configured default instead of an
  // "e.g." placeholder when this order has no estimate saved — the same
  // default the New Order form pre-fills. Only fills a gap; a saved value
  // always wins.
  for (const field of ['estimated_total_cbm', 'estimated_gross_weight_kg', 'estimated_net_weight_kg']) {
    if (order[field] === null || order[field] === undefined || order[field] === '') {
      order[field] = await companySettingsRepository.get(`default_${field}`);
    }
  }
  // QA Round 5, R5-29: after a refused save, show what was typed, not the saved values.
  for (const [field, value] of Object.entries(flash.pullOld(req) || {})) {
    if (Object.prototype.hasOwnProperty.call(order, field) && !Array.isArray(value)) {
      order[field] = value;
    }
  }
  res.renderView(
    'orders/edit_details',
    {
      order,
      editFingerprint,
      incoterms: await lookupRepository.incoterms(),
      currencies: await lookupRepository.currencies(),
      loadingPorts: await lookupRepository.ports('loading'),
      dischargePorts: await lookupRepository.ports('discharge'),
      cooTypes: await lookupRepository.dropdownOptions('coo_type'),
      containerTypes: await lookupRepository.dropdownOptions('container_type'),
      packageTypes: await lookupRepository.dropdownOptions('package_type'),
      isPostConfirmation: orderEditGuard.isPostConfirmation(order.current_stage_number),
      canOverride: orderEditGuard.canOverride(req),
      isLocked: !!order.is_locked,
      canOverrideLock: orderEditGuard.canOverrideLock(req),
      // D-402 (21 Nov 2026): the data-ins-* attributes the insurance calculator reads (values already HTML-escaped).
      // Only for users who may see selling prices (the calculator shows the FOB value); others get it filled on save.
      insuranceAttrs: moneyVisibility.can(req.permissions, 'selling') ? await require('../services/marineInsurance').formAttributeHtml(orderId) : '',
    },
    'layout/base'
  );
}

async function updateDetails(req, res) {
  const orderId = parseInt(req.params.id, 10);
  const order = await orderRepository.find(orderId);
  if (!order) {
    res.status(404).send('Order not found.');
    return;
  }
  const body = req.body;

  const incotermId = parseInt(body.incoterm_id || 0, 10);
  const currencyId = parseInt(body.currency_id || 0, 10);
  if (!incotermId || !currencyId) {
    flash.set(req, 'error', 'Incoterm and currency are both required.');
    flash.setOld(req, body);
    res.redirect(`/orders/${orderId}/edit`);
    return;
  }
  // Owner decision D-376 (14 Nov 2026): the container type is required.
  if (!str(body.container_type)) {
    flash.set(req, 'error', 'Choose the container type.');
    flash.setOld(req, body);
    res.redirect(`/orders/${orderId}/edit`);
    return;
  }
  // QA Round 5, R5-29: a wrong number is refused with a message, never a database error.
  const numberError = fieldValidator.orderNumbers(body);
  if (numberError) {
    flash.set(req, 'error', numberError);
    flash.setOld(req, body);
    res.redirect(`/orders/${orderId}/edit`);
    return;
  }

  // QA Round 6, R6-N27: someone else saved this form since it was opened.
  const conflict = await editFingerprintHelper.conflict(body, order, orderRepository.EDIT_DETAIL_FIELDS, 'orders', orderId, 'order');
  if (conflict) {
    flash.set(req, 'error', conflict);
    res.redirect(`/orders/${orderId}/edit`);
    return;
  }
  // QA batch 2 (ORD-07): the incoterm decides the freight stage (FOB skips Stage 6), which is settled once
  // Stage 6 is reached or skipped — after that an incoterm change would leave freight wrong either way.
  if (incotermId !== Number(order.incoterm_id)) {
    const freightStage = await orderStageRepository.findByOrderAndStageNumber(orderId, 6);
    if (freightStage && ['in_progress', 'gate_passed', 'skipped'].includes(freightStage.status)) {
      flash.set(req, 'error', `The incoterm can no longer change: the freight stage (Stage 6) is already ${freightStage.status === 'skipped' ? 'skipped' : 'under way'} for the current incoterm. Agree the change with the buyer through an amendment, and ask an administrator to correct the order.`);
      flash.setOld(req, body);
      res.redirect(`/orders/${orderId}/edit`);
      return;
    }
  }

  // Owner decision D-342: the approved Quotation fixed the prices in its currency — a currency change would change them.
  const lockRefusal = currencyId !== Number(order.currency_id) ? require('../services/priceLock').refusal(order) : null;
  if (lockRefusal !== null) {
    flash.set(req, 'error', `The currency can no longer change. ${lockRefusal}`);
    flash.setOld(req, body);
    res.redirect(`/orders/${orderId}/edit`);
    return;
  }

  const reason = str(body.reason);
  if (!(await orderEditGuard.allow(req, order.current_stage_number, !!order.is_locked, reason, 'orders', orderId, 'order_details'))) {
    res.redirect(`/orders/${orderId}/edit`);
    return;
  }

  const portOfDischargeId = body.port_of_discharge_id ? parseInt(body.port_of_discharge_id, 10) : null;
  const portOfDischargeText = str(body.port_of_discharge_text);

  await orderRepository.updateDetails(orderId, {
    incoterm_id: incotermId,
    currency_id: currencyId,
    port_of_loading_id: body.port_of_loading_id ? parseInt(body.port_of_loading_id, 10) : null,
    port_of_discharge_id: portOfDischargeId,
    port_of_discharge_text: portOfDischargeId ? null : portOfDischargeText || null,
    coo_type: (await lookupRepository.sanitizeOption('coo_type', str(body.coo_type))) || 'To Be Confirmed',
    container_type: str(body.container_type) || null,
    buyers_po_ref: str(body.buyers_po_ref) || 'NIL',
    special_requirements: str(body.special_requirements) || null,
    est_lead_time_text: str(body.est_lead_time_text) || null,
    lead_time_min_days: body.lead_time_min_days !== undefined && body.lead_time_min_days !== '' ? parseInt(body.lead_time_min_days, 10) : null,
    lead_time_max_days: body.lead_time_max_days !== undefined && body.lead_time_max_days !== '' ? parseInt(body.lead_time_max_days, 10) : null,
    sailing_lead_time_min_days: body.sailing_lead_time_min_days !== undefined && body.sailing_lead_time_min_days !== '' ? parseInt(body.sailing_lead_time_min_days, 10) : null,
    sailing_lead_time_max_days: body.sailing_lead_time_max_days !== undefined && body.sailing_lead_time_max_days !== '' ? parseInt(body.sailing_lead_time_max_days, 10) : null,
    estimated_total_cbm: str(body.estimated_total_cbm),
    estimated_gross_weight_kg: str(body.estimated_gross_weight_kg),
    estimated_net_weight_kg: str(body.estimated_net_weight_kg),
    estimated_package_count: str(body.estimated_package_count) || null,
    estimated_package_type: str(body.estimated_package_type) || null,
    indicative_freight_amount: str(body.indicative_freight_amount),
    indicative_insurance_amount: str(body.indicative_insurance_amount),
  });

  // D-402 (21 Nov 2026): a CIF order saved without an insurance figure gets the calculated one.
  await require('../services/marineInsurance').fillIfEmpty(orderId);
  // D-405 (22 Nov 2026): the freight (or the products since the last save) changed and staff did not change the
  // insurance in this save — the premium is recalculated. A figure changed in this save is kept.
  const ins = require('../services/marineInsurance');
  const money = (v) => (String(v ?? '').trim() === '' ? null : require('../helpers/money').phpRound(parseFloat(String(v).replace(/,/g, '')), 2).toFixed(2));
  const insChanged = money(body.indicative_insurance_amount) !== money(order.indicative_insurance_amount);
  const freightChanged = money(body.indicative_freight_amount) !== money(order.indicative_freight_amount);
  let recalc = null;
  if (insChanged) {
    await ins.rememberBasis(orderId);
  } else {
    recalc = await ins.sync(orderId, req.user ? req.user.id : null, freightChanged);
  }
  // D-441 (2 Dec 2026): the order's country of destination (chosen from the list) — it decides the destination market
  // of prices not yet fixed by an approved Quotation.
  const codNew = String(body.country_of_destination || '').trim();
  if (codNew !== '' && codNew !== String(order.country_of_destination ?? '') && require('../helpers/countryList').names().includes(codNew)) {
    await db.execute('UPDATE orders SET country_of_destination = :c WHERE id = :id', { c: codNew, id: orderId });
    await auditLogRepository.log(req.user ? req.user.id : null, 'ORDER_COUNTRY_OF_DESTINATION_CHANGED', 'orders', orderId, 'country_of_destination', order.country_of_destination ?? null, codNew);
  }
  await auditLogRepository.log(req.user ? req.user.id : null, 'ORDER_DETAILS_UPDATED', 'orders', orderId);
  flash.set(req, 'success', 'Order details updated.'
    + (recalc ? ' ' + ins.recalcMessage(recalc, String(((await orderRepository.find(orderId)) || {}).currency_code || '')) : ''));
  res.redirect(`/orders/${orderId}`);
}

/**
 * Order-Edit feature — order_products had no add/edit/delete/duplicate
 * path once the order was created; this closes that gap, gated by
 * orderEditGuard exactly like updateDetails() above once the order has
 * reached Order Confirmation.
 */
/**
 * Owner decision D-215: the line's type and its code. Goods need an HS code
 * from the master list (as before); a service needs its SAC code (6 digits
 * starting 99) and no HS code; a charge needs neither.
 */
/**
 * Owner decision D-215 (5a): the line's product category and, for a
 * category other than Natural Stone, its attribute values. A service has no
 * category; Natural Stone (or none chosen) keeps Dimensions and Finish.
 */
async function categoryInput(body, lineType, currentCategoryId = null) {
  const productCategoryRepository = require('../repositories/productCategoryRepository');
  const categoryId = parseInt(body.category_id, 10) || 0;
  if (lineType === 'service' || categoryId === 0) return { categoryId: null, values: null, error: null };
  const category = await productCategoryRepository.find(categoryId);
  if (!category || (Number(category.is_active) !== 1 && categoryId !== currentCategoryId)) {
    return { categoryId: null, values: null, error: 'Choose the product category from the list.' };
  }
  if (Number(category.is_system) === 1) return { categoryId: null, values: null, error: null };
  const raw = [].concat(body[`attr_${categoryId}`] || []);
  const values = {};
  for (let i = 0; i < category.attributes.length; i++) {
    const label = category.attributes[i];
    const value = String(raw[i] ?? '').trim();
    if ([...value].length > 100) return { categoryId: null, values: null, error: `${label}: at most 100 characters.` };
    values[label] = value;
  }
  return { categoryId, values, error: null };
}

async function lineTypeInput(body) {
  const lineType = String(body.line_type ?? 'goods');
  if (!Object.prototype.hasOwnProperty.call(orderProductRepository.LINE_TYPES, lineType)) {
    return { lineType: 'goods', hsCode: '', sacCode: null, error: 'Choose whether the line is goods, a service or a charge.' };
  }
  const hsCode = String(body.hs_code ?? '').trim();
  const sacCode = String(body.sac_code ?? '').trim();
  if (lineType === 'service') {
    return /^99\d{4}$/.test(sacCode)
      ? { lineType, hsCode: '', sacCode, error: null }
      : { lineType, hsCode: '', sacCode: null, error: 'A service line needs its SAC code: 6 digits starting 99 (e.g. 998719).' };
  }
  if (lineType === 'charge') {
    return hsCode !== '' && !(await hsCodeRepository.isActiveCode(hsCode))
      ? { lineType, hsCode: '', sacCode: null, error: `HS code "${hsCode}" is not on the HS Code master list — leave it empty for a charge, or add it there first.` }
      : { lineType, hsCode, sacCode: null, error: null };
  }
  if (hsCode === '' || !(await hsCodeRepository.isActiveCode(hsCode))) {
    return { lineType, hsCode, sacCode: null, error: `HS code "${hsCode}" is not on the HS Code master list — add it there first (HS Codes, under Admin).` };
  }
  return { lineType, hsCode, sacCode: null, error: null };
}

// Owner decision D-245 P2: whether the signed-in person sees the full price build-up (MD, ED).
function seesPriceBuildup(req) {
  return !!(req.permissions && req.permissions.view_price_buildup);
}

// Owner decision D-245 P2: "Pick from Products" — each product's quote price and floor per seller,
// only for people who may see selling prices; on the New Order form also each client's seller key.
async function pickerViewData(req, withClients = false) {
  const orderLinePricing = require('../services/orderLinePricing');
  const pickerProducts = await require('../repositories/productRepository').forPicker();
  const selling = require('../services/moneyVisibility').can(req.permissions, 'selling');
  const out = { pickerProducts, pickerPrices: selling ? await orderLinePricing.pickerPrices(pickerProducts) : {}, pickerSpecs: await orderLinePricing.pickerSpecs(pickerProducts) };
  out.pickerBlocked = await require('../repositories/productRepository').notQuotable(); // D-361
  // Owner decision D-385 (18 Nov 2026): "Sold as" — the specifications, each product's ticks, who may change the HS code.
  const productForms = require('../services/productForms');
  out.soldAsSpecs = await productForms.pickerSpecifications();
  out.pickerSoldAs = await productForms.pickerSoldAs(pickerProducts);
  out.canOverrideHs = productForms.canOverride(req);
  // D-385: each unit option's kind (data-unit-kind) — the units a Sold as allows.
  out.unitKinds = {};
  for (const u of await lookupRepository.dropdownOptions('unit')) out.unitKinds[u.option_value] = require('../services/lineUnits').canonical(String(u.option_value)) || '';
  if (withClients) {
    out.clientPriceKeys = selling ? await orderLinePricing.clientKeys(await clientRepository.all()) : {};
    // Owner decision D-245 P2: on a USD order goods lines come from Products (browser rule beside the picker).
    const usd = (await lookupRepository.currencies()).find((c) => String(c.code).toUpperCase() === 'USD');
    out.pickRequiredWhen = usd && (await require('../services/pricingService').settings()).require_product_pick ? `currency_id=${usd.id}` : '';
  }
  return out;
}

// Owner decision D-245 P2: what the order page needs for each line's price check.
async function linePricingViewData(req, orderId) {
  const linePricing = await require('../services/orderLinePricing').forOrder(orderId);
  const userRepository = require('../repositories/userRepository');
  for (const check of Object.values(linePricing.lines)) {
    if (check.approval) {
      const approver = await userRepository.findById(Number(check.approval.by));
      check.approval.approver_name = approver ? approver.name : '—';
    }
  }
  const pcLines = Object.values(linePricing.lines).filter((c) => ['below', 'below_minimum', 'no_price', 'needs_size', 'cbm_calculated', 'approved'].includes(c.status));
  // Owner decisions of 11 Nov 2026 — D-271 (point 13): each line's options as labels and the line it
  // was copied from; D-273 (point 17): the summary bar and the totals row with CBM and containers.
  const olp = require('../services/orderLinePricing');
  const lines = await orderProductRepository.forOrder(orderId);
  const lineChips = {};
  const copyOf = {};
  const pricedAt = {}; // D-374: "Priced at ₹… per USD on …" (the full record line, the short line's title)
  // Owner-approved table layout (mockup 2, 18 Nov 2026) — display only: "₹91.61 / USD · 18 Nov 2026",
  // the Qty without decimals for pieces, "0.1274 CBM each", and "Edge work: None" chips.
  const lineDisplay = require('../services/orderLineDisplay');
  const pricedAtShort = {};
  const lineQty = {};
  const cbmEach = {};
  for (const l of lines) {
    pricedAt[Number(l.id)] = olp.pricedAtText(l);
    pricedAtShort[Number(l.id)] = lineDisplay.pricedAtShort(l);
    lineQty[Number(l.id)] = lineDisplay.quantityText(l.quantity, l.unit);
    cbmEach[Number(l.id)] = lineDisplay.cbmEachText(l);
    lineChips[Number(l.id)] = (await olp.optionChips(l)).map((c) => ({ ...c, text: lineDisplay.chipText(c) }));
    copyOf[Number(l.id)] = orderProductRepository.copiedFromLineNo(l, lines);
  }
  return {
    ...(await pickerViewData(req)),
    // Owner decision D-385 (18 Nov 2026): "Sold as" in the products table.
    lineSoldAs: await require('../services/productForms').soldAsForOrderLines(orderId),
    linePricing,
    pcLines,
    lineChips,
    copyOf,
    pricedAt,
    pricedAtShort,
    lineQty,
    cbmEach,
    goodsLines: lines.filter((l) => (l.line_type || 'goods') === 'goods'),
    otherLines: lines.filter((l) => (l.line_type || 'goods') !== 'goods'),
    lineSummary: olp.summary(linePricing.lines),
    lineTotals: olp.totals(lines, linePricing.lines),
    // Owner decision D-339: an order with the detailed product table (new orders) asks for the No. of pieces;
    // each line's pieces summary ("This line: 0.1872 CBM per piece · 25 pcs = 4.680 CBM · …").
    ...(await (async () => {
      const order = await orderRepository.find(orderId);
      const detailed = !!order && (order.line_table_layout || 'classic') === 'detailed';
      const lt = require('../services/lineTable');
      const lu = require('../services/lineUnits');
      const pieceSummaries = {};
      if (detailed) {
        for (const l of lines) {
          pieceSummaries[Number(l.id)] = lt.summary(l.unit, lu.size(l.piece_length_cm), lu.size(l.piece_width_cm), lu.size(l.piece_thickness_cm),
            l.pieces_count !== null && l.pieces_count !== undefined ? Number(l.pieces_count) : null, l.unit_price !== null ? Number(l.unit_price) : null, String(order.currency_code || ''));
        }
      }
      return { detailedLines: detailed, pieceSummaries };
    })()),
    copiedLineId: parseInt((req.query || {}).copied, 10) || 0,
    containerCbm: require('../services/lineUnits').CONTAINER_CBM,
    piBlockReason: linePricing.blocking.length ? await require('../services/orderLinePricing').documentBlockReason(orderId, 'PI') : null,
    qtBlockReason: linePricing.blocking.length ? await require('../services/orderLinePricing').documentBlockReason(orderId, 'QT') : null,
    pickRequiredWhen: (await require('../services/orderLinePricing').productPickRequired((await orderRepository.find(orderId) || {}).currency_code)) ? 'line_type=goods' : '',
    canManagePricing: !!(req.permissions && req.permissions.manage_pricing),
    seesPriceBuildup: seesPriceBuildup(req),
    // D-340: the rate this order's prices were worked out at (price build-up viewers only).
    fxOrderLine: seesPriceBuildup(req) ? await require('../services/fxRateService').orderLine(await orderRepository.find(orderId) || { id: orderId }, linePricing.lines) : null,
  };
}

// Owner decision 2 Nov 2026 (D-240): a posted "Pick from Products" id — only an active Products-menu product counts.
async function catalogProductInput(value) {
  const id = parseInt(value, 10) || 0;
  if (id <= 0) return null;
  // D-361 (plan rule 4): and quotable — configured with an active supplier offer, or a product from
  // before migration 13b with no supplier yet (the same products Pick from Products offers).
  return (await require('../repositories/productRepository').isQuotable(id)) ? id : null;
}

// Owner decision D-245 P2: below the floor (or no price) — staff send the line to the MD.
async function requestLinePriceApproval(req, res) {
  const orderId = parseInt(req.params.id, 10);
  const error = await require('../services/orderLinePricing').requestApproval(orderId, parseInt(req.params.productId, 10), req.user.id);
  flash.set(req, error === null ? 'success' : 'error', error ?? 'Sent to the MD for approval — the Proforma Invoice waits for it.');
  res.redirect(`/orders/${orderId}#price-check`);
}

// Owner decision D-245 P2: the MD's approval screen for one line.
async function linePriceApproval(req, res) {
  const orderId = parseInt(req.params.id, 10);
  const view = await require('../services/orderLinePricing').approvalView(orderId, parseInt(req.params.productId, 10));
  // MTX-001: as PHP — besides the path guard (division + assignment), the user must be allowed to open orders at all.
  if (!view || !(await orderAccessService.mayOpenOrderId(orderId, req.user.id, req.permissions))) {
    res.status(404).send('Order line not found.');
    return;
  }
  const qty = view.line.quantity !== null && view.line.quantity !== undefined ? String(Number(view.line.quantity)) : null;
  res.renderView('orders/price_approval', { ...view, qtyText: qty }, 'layout/base');
}

// Owner decision D-245 P2: the MD approves (or refuses) a line price — never below the minimum price.
async function approveLinePrice(req, res) {
  const orderId = parseInt(req.params.id, 10);
  const lineId = parseInt(req.params.productId, 10);
  const orderLinePricing = require('../services/orderLinePricing');
  const refuse = (req.body.decision || 'approve') === 'refuse';
  // D-441: "Switch line N to the <market> market" instead of approving below the lowest price.
  if (!refuse && String(req.body.how || '') === 'switch') {
    const err = await orderLinePricing.switchMarket(orderId, lineId, req.user.id, String(req.body.switch_market || ''), String(req.body.reason || ''));
    if (err !== null) {
      flash.set(req, 'error', err);
      res.redirect(`/orders/${orderId}/products/${lineId}/price-approval`);
      return;
    }
    flash.set(req, 'success', 'Line priced from the cheaper destination market — it no longer keeps the Proforma Invoice back.');
    res.redirect(`/orders/${orderId}#price-check`);
    return;
  }
  const error = refuse
    ? await orderLinePricing.refuse(orderId, lineId, req.user.id, req.body.reason)
    : await orderLinePricing.approve(orderId, lineId, req.user.id, req.body.reason);
  if (error !== null) {
    flash.set(req, 'error', error);
    res.redirect(`/orders/${orderId}/products/${lineId}/price-approval`);
    return;
  }
  flash.set(req, 'success', refuse
    ? 'Price refused — whoever asked has been told; the line stays below the floor until its price is raised.'
    : 'Price approved — the line no longer keeps the Proforma Invoice back.');
  res.redirect(`/orders/${orderId}#price-check`);
}

/**
 * The refusal shown when a line cannot be saved: "Product line: …", except the D-338 (1c)
 * "Line N says "As per annexure" …" wording, which already names the line and is shown
 * exactly as it is (the same text as on the Quotation / PI gate).
 */
function lineRefusalText(refusal) {
  // D-348: "Line N: choose the Thickness …" already names its line.
  return /^Line \d+(?: says "As per annexure"|: choose the |: enter the )/.test(refusal) ? refusal : `Product line: ${refusal}`;
}

/**
 * Owner decision D-385 (18 Nov 2026): what productForms.checkLine needs from the line form
 * (the panel's fields; hs_spec_id absent = a form without the field, the saved line keeps its own).
 */
async function soldAsInput(req, order, line, lineNo) {
  const body = req.body || {};
  const has = (k) => Object.prototype.hasOwnProperty.call(body, k);
  const scalar = (v) => v !== undefined && v !== null && typeof v !== 'object';
  const olp = require('../services/orderLinePricing');
  const catalogId = has('catalog_product_id') ? await catalogProductInput(body.catalog_product_id)
    : (line && line.catalog_product_id ? Number(line.catalog_product_id) : null);
  const selection = has('spec_json') ? olp.selectionInput(body.spec_json) : olp.selectionInput(String((line || {}).spec_selection ?? ''));
  return {
    line_no: lineNo,
    posted_spec: has('hs_spec_id') && scalar(body.hs_spec_id) ? String(body.hs_spec_id) : null,
    catalog_product_id: catalogId,
    line_type: String(body.line_type ?? ((line || {}).line_type ?? 'goods')),
    currency_code: order.currency_code ?? null,
    hs_code: scalar(body.hs_code) ? String(body.hs_code) : '',
    hs_override_reason: scalar(body.hs_override_reason) ? String(body.hs_override_reason) : '',
    unit: scalar(body.unit) ? String(body.unit) : String((line || {}).unit ?? ''),
    selection,
    existing: line,
    can_override: require('../services/productForms').canOverride(req),
  };
}

/** D-385: saves a line's Sold as (null result = none) and audits an HS code changed from its specification. */
async function saveLineSoldAs(lineId, soldAs, userId, lineNo) {
  const spec = (soldAs || {}).spec || null;
  await require('../services/productForms').setLineSoldAs(lineId, spec ? Number(spec.id) : null, spec ? (soldAs.reason ?? null) : null);
  if (spec && soldAs.overridden) {
    const [from, to] = soldAs.overridden;
    const line = await orderProductRepository.find(lineId);
    const no = Number((line || {}).line_no ?? lineNo ?? 0);
    await auditLogRepository.log(userId, 'HS_CODE_OVERRIDDEN', 'order_products', lineId, 'hs_code',
      `Line ${no} (${spec.name}): ${from}`, `Line ${no} (${spec.name}): ${to}`, String(soldAs.reason ?? ''));
  }
}

// The flash after saving a line, saying when it now waits for the MD.
async function lineSavedMessage(lineId, saved) {
  const line = await orderProductRepository.find(lineId);
  if (!line || !line.price_approval_requested_at) return saved;
  const olp = require('../services/orderLinePricing');
  const check = await olp.checkLine(line, await olp.context((await orderRepository.find(Number(line.order_id))) || {}));
  if (check.status === olp.CBM_CALCULATED) {
    // D-338 (2b): the price is fine, but its CBM price was only worked out from a thinner base.
    return `${saved} Line ${Number(line.line_no)} needs MD approval: ${check.cbm_reason} — it was sent to the MD for approval; the Quotation and Proforma Invoice wait for it.`;
  }
  return `${saved} Line ${Number(line.line_no)} is below the lowest price for this order (or its product has no price) — it was sent to the MD for approval; the Proforma Invoice waits for it.`;
}

/**
 * Owner decision D-270 (point 25): a line's piece size from the form — the order page's
 * piece_*_cm fields, or row `row` of the New Order form's product_piece_*_cm[].
 * Returns [{ piece_length_cm, piece_width_cm, piece_thickness_cm }, error].
 */
function lineSizeInput(body, row = null) {
  const lineUnits = require('../services/lineUnits');
  const values = {};
  for (const f of Object.keys(lineUnits.SIZE_FIELDS)) {
    values[f] = row === null ? (body[f] ?? '') : ([].concat(body[`product_${f}`] ?? [])[row] ?? '');
  }
  const [size, error] = lineUnits.readSize(values);
  if (error !== null) return [{ piece_length_cm: null, piece_width_cm: null, piece_thickness_cm: null }, error];
  return [size, null];
}

/** D-270: "180 × 80 × 13 cm" from the piece size, or null when none was given. */
function dimensionsFromSize(size) {
  const lineUnits = require('../services/lineUnits');
  const text = lineUnits.dimensionsText(lineUnits.size(size.piece_length_cm), lineUnits.size(size.piece_width_cm), lineUnits.size(size.piece_thickness_cm));
  return text !== '' ? text : null;
}

/**
 * Owner decision D-339: a line's "No. of pieces" and "Size note" — the order page's
 * pieces_count / size_note, or row `row` of the New Order form's product_pieces_count[] /
 * product_size_note[]. With the size its unit is worked out from (CBM / SQM / SQFT with
 * Length and Width, and Thickness for CBM) the pieces are required and the quantity is
 * worked out here from them, whatever the browser sent (PCS: the quantity is the pieces).
 * body's quantity (and "Qty To Be Confirmed") are set to it. A line "As per annexure"
 * keeps D-336 (no pieces). Only on an order with the detailed product table.
 * Returns [pieces, size note, error].
 */
function piecesInput(body, row, perAnnexure) {
  const lineTable = require('../services/lineTable');
  const lineUnits = require('../services/lineUnits');
  const get = (f) => (row === null ? (body[f] ?? '') : ([].concat(body[`product_${f}`] ?? [])[row] ?? ''));
  const [pieces, error] = lineTable.readPieces(get('pieces_count'));
  const [note, noteError] = lineTable.readSizeNote(get('size_note'));
  if ((error ?? noteError) !== null) return [null, null, error ?? noteError];
  if (perAnnexure) return [null, note, null];
  const [size, sizeError] = lineSizeInput(body, row);
  if (sizeError !== null) return [pieces, note, null]; // the size's own message follows
  const unit = String(get('unit')).trim();
  const tbcFlags = body.product_quantity_tbc || {};
  const tbc = row === null ? !!body.quantity_is_tbc : !!tbcFlags[row];
  const [quantity, qtyError] = lineTable.serverQuantity(unit !== '' ? unit : null, lineUnits.size(size.piece_length_cm), lineUnits.size(size.piece_width_cm),
    lineUnits.size(size.piece_thickness_cm), pieces, false, tbc);
  if (qtyError !== null) return [pieces, note, qtyError];
  if (quantity !== null) {
    if (row === null) {
      body.quantity = quantity;
      delete body.quantity_is_tbc;
    } else {
      body.product_quantity = [].concat(body.product_quantity ?? []);
      body.product_quantity[row] = quantity;
      if (body.product_quantity_tbc && typeof body.product_quantity_tbc === 'object') delete body.product_quantity_tbc[row];
    }
  }
  return [pieces, note, null];
}

/** D-339: the order prints the detailed product table (new orders); 'classic' orders keep the line form as before. */
function detailedLines(order) {
  return (order.line_table_layout || 'classic') === 'detailed';
}

/**
 * Owner decision D-336: the line form's "As per annexure" tick box. Never together
 * with "Qty To Be Confirmed"; the quantity stays required (it is the line's
 * quantity). When ticked, the piece size and the Dimensions text are cleared in
 * body (the documents print "Dimensions: As per Annexure A/B"). A form without the
 * tick box (no as_per_annexure_field) keeps the line's current setting.
 * Returns [ticked, error].
 */
function annexureLineInput(body, current) {
  const has = (k) => Object.prototype.hasOwnProperty.call(body, k);
  const perAnnexure = has('as_per_annexure_field') || has('as_per_annexure') ? !!body.as_per_annexure : !!Number(current || 0);
  if (!perAnnexure) return [false, null];
  if (body.quantity_is_tbc) return [true, 'tick either "Qty To Be Confirmed" or "As per annexure", not both.'];
  if (String(body.quantity == null ? '' : body.quantity).trim() === '') return [true, 'a line "As per annexure" still needs its quantity — enter the Qty.'];
  for (const f of Object.keys(require('../services/lineUnits').SIZE_FIELDS)) body[f] = '';
  body.dimensions = '';
  return [true, null];
}

/**
 * Owner decision D-342 (12 Nov 2026, confirmed twice): once the order's first Quotation is
 * approved its lines change only through a "Products & prices" amendment — refused here for
 * everyone (no override, not the Super Admin). True when refused.
 */
function refuseLockedLines(req, res, order) {
  const refusal = require('../services/priceLock').refusal(order);
  if (refusal === null) return false;
  flash.set(req, 'error', refusal);
  res.redirect(`/orders/${Number(order.id)}#step-products`);
  return true;
}

async function addProduct(req, res) {
  const orderId = parseInt(req.params.id, 10);
  const order = await orderRepository.find(orderId);
  if (!order) {
    res.status(404).send('Order not found.');
    return;
  }
  if (refuseLockedLines(req, res, order)) return;
  const body = req.body;
  // Owner decision D-255 (5 Nov 2026): a line may come from an associate's price request — it then
  // takes the request's product, options, price and unit (the price can still be changed).
  let priceRequest = null;
  if (str(body.price_request_number) !== '') {
    const priceRequestService = require('../services/priceRequestService');
    const [pr, prError] = await priceRequestService.usableForOrder(String(body.price_request_number), order);
    if (prError !== null) {
      flash.set(req, 'error', `Product line: ${prError}`);
      res.redirect(`/orders/${orderId}#step-products`);
      return;
    }
    priceRequest = pr;
    const prProduct = await require('../repositories/productRepository').find(Number(pr.product_id));
    body.catalog_product_id = String(pr.product_id);
    body.spec_json = String(pr.selection);
    body.line_type = 'goods';
    if (str(body.unit_price) === '') body.unit_price = String(pr.quote);
    if (pr.unit) body.unit = String(pr.unit);
    if (str(body.description) === '' && prProduct) body.description = prProduct.name + (pr.selection_text !== 'Standard specification' ? ` — ${pr.selection_text}` : '');
    if (str(body.hs_code) === '' && prProduct) body.hs_code = String(prProduct.hs_code);
  }
  const description = str(body.description);
  if (description === '') {
    flash.set(req, 'error', 'Description is required.');
    res.redirect(`/orders/${orderId}`);
    return;
  }
  // Owner decision D-385 (18 Nov 2026): the line's Sold as sets its HS code (locked: only the MD / ED change it, with a reason).
  const soldAs = await require('../services/productForms').checkLine(await soldAsInput(req, order, null, await orderProductRepository.nextLineNo(orderId)));
  if (soldAs.refusal !== null) {
    flash.set(req, 'error', soldAs.refusal);
    res.redirect(`/orders/${orderId}#step-products`);
    return;
  }
  if (soldAs.spec !== null) body.hs_code = String(soldAs.hs_code);
  // D-257 0B: a category other than Natural Stone fills its default HS code and unit, and allows only its units.
  const unitError = await require('../repositories/productCategoryRepository').applyLineDefaults(body);
  if (unitError !== null) {
    flash.set(req, 'error', `Product line: ${unitError}`);
    res.redirect(`/orders/${orderId}#step-products`);
    return;
  }
  const { lineType, hsCode, sacCode, error: lineTypeError } = await lineTypeInput(body);
  const { categoryId, values: attributeValues, error: categoryError } = await categoryInput(body, lineType);
  if ((lineTypeError ?? categoryError) !== null) {
    flash.set(req, 'error', lineTypeError ?? categoryError);
    res.redirect(`/orders/${orderId}`);
    return;
  }

  // Owner decision D-336: "As per annexure" — never with "Qty To Be Confirmed"; the size is in the annexure.
  const [perAnnexure, annexureError] = annexureLineInput(body, null);
  if (annexureError !== null) {
    flash.set(req, 'error', `Product line: ${annexureError}`);
    res.redirect(`/orders/${orderId}#step-products`);
    return;
  }
  // Owner decision D-339: No. of pieces → the quantity is worked out on the server.
  const [pieces, sizeNote, piecesError] = detailedLines(order) ? piecesInput(body, null, perAnnexure) : [null, null, null];
  if (piecesError !== null) {
    flash.set(req, 'error', `Product line: ${piecesError}`);
    res.redirect(`/orders/${orderId}#step-products`);
    return;
  }

  // QA Round 6, R6-N14/N15: quantity, price and line value within what can be stored.
  const lineError = orderLineValidator.checkLine(str(body.quantity), !!body.quantity_is_tbc, str(body.unit_price))
    // Owner decision item 10a: above about 20 containers of its unit, only with "I confirm this quantity".
    || await quantityLimits.check(str(body.quantity), str(body.unit), !!body.quantity_is_tbc, !!body[quantityLimits.TICK]);
  if (lineError) {
    flash.set(req, 'error', `Product line: ${lineError}`);
    res.redirect(`/orders/${orderId}`);
    return;
  }

  // Owner decision D-245 P2: on a USD order goods lines come from Products; never below the product's minimum price.
  const orderLinePricing = require('../services/orderLinePricing');
  const pickedId = await catalogProductInput(body.catalog_product_id);
  // D-255: with the chosen specification options. D-270 (point 25): in any unit, converted with the piece size.
  const [lineSize, sizeError] = lineSizeInput(body);
  const [specSel, syncError] = sizeError === null
    ? await orderLinePricing.syncThickness(pickedId, orderLinePricing.selectionInput(body.spec_json ?? ''), lineSize.piece_thickness_cm)
    : [null, null];
  const refusal = sizeError ?? syncError ?? (await orderLinePricing.pickRefusal(order.currency_code, pickedId, lineType, body.catalog_product_id))
    // D-348: Thickness and Size / format chosen (a line from a price request keeps the request's options).
    // D-385: with a Sold as, what is needed follows the unit instead (a line "As per annexure" has its size there).
    ?? (priceRequest ? null : (soldAs.spec !== null
      ? (perAnnexure ? null : await require('../services/productForms').unitNeedsRefusal(await orderProductRepository.nextLineNo(orderId), str(body.unit) || null, lineSize, pickedId, specSel))
      : await orderLinePricing.requiredSpecsRefusal(await orderProductRepository.nextLineNo(orderId), pickedId, lineType, specSel)))
    ?? (await orderLinePricing.saveRefusal(order, pickedId, lineType, str(body.unit_price) || null, seesPriceBuildup(req),
      specSel, str(body.unit) || null, priceRequest, lineSize,
      // D-338 (1c): a line "As per annexure" has no size — its own wording.
      perAnnexure ? await orderProductRepository.nextLineNo(orderId) : null));
  if (refusal !== null) {
    flash.set(req, 'error', lineRefusalText(refusal));
    res.redirect(`/orders/${orderId}#step-products`);
    return;
  }

  const reason = str(body.reason);
  if (!(await orderEditGuard.allow(req, order.current_stage_number, !!order.is_locked, reason, 'order_products', orderId, 'product_added'))) {
    res.redirect(`/orders/${orderId}`);
    return;
  }

  const newLineId = await orderProductRepository.add(
    orderId,
    await orderProductRepository.nextLineNo(orderId),
    description,
    str(body.dimensions) || dimensionsFromSize(lineSize),
    str(body.finish) || null,
    str(body.quantity) || null,
    !!body.quantity_is_tbc,
    str(body.unit) || null,
    str(body.unit_price) || null,
    hsCode
  );
  await orderProductRepository.setLineType(newLineId, lineType, sacCode);
  // Owner decision item 10a: a confirmed large quantity is audited.
  if (await quantityLimits.isLarge(str(body.quantity), str(body.unit), !!body.quantity_is_tbc)) {
    await quantityLimits.audit(req.user.id, 'order_products', newLineId, description, str(body.quantity), str(body.unit));
  }
  await require('../repositories/productCategoryRepository').setLineCategory(newLineId, categoryId, attributeValues);
  // Owner decision 2 Nov 2026 (D-240): the product it was picked from; who set its price.
  await orderProductRepository.setCatalogProduct(newLineId, await catalogProductInput(body.catalog_product_id));
  if (str(body.unit_price) !== '') await orderProductRepository.setPriceSetBy(newLineId, req.user.id);
  // D-255: the options chosen, and the price request the line came from (now "became an order").
  await require('../services/orderLinePricing').saveSelection(newLineId, specSel, priceRequest ? Number(priceRequest.id) : null);
  await orderProductRepository.setPieceSize(newLineId, lineSize);
  await orderProductRepository.setAsPerAnnexure(newLineId, perAnnexure);
  if (detailedLines(order)) await orderProductRepository.setPieces(newLineId, pieces, sizeNote);
  // D-385: the line's Sold as; a changed HS code is audited with its reason.
  await saveLineSoldAs(newLineId, lineType === 'goods' ? soldAs : null, req.user.id, null);
  if (priceRequest) await require('../services/priceRequestService').markOrdered(Number(priceRequest.id), orderId);
  await saveLineMarketChoice(req, newLineId, null, req.user.id); // D-441
  // Owner decision D-245 P2: a line below its floor goes to the MD for approval.
  await require('../services/orderLinePricing').afterSave(newLineId, null, req.user.id);
  flash.set(req, 'success', await lineSavedMessage(newLineId, 'Product line added.'));
  res.redirect(`/orders/${orderId}`);
}

async function updateProduct(req, res) {
  const orderId = parseInt(req.params.id, 10);
  const productId = parseInt(req.params.productId, 10);
  const order = await orderRepository.find(orderId);
  const product = await orderProductRepository.find(productId);
  if (!order || !product || product.order_id !== orderId) {
    res.status(404).send('Product line not found.');
    return;
  }
  if (refuseLockedLines(req, res, order)) return;
  const body = req.body;
  const description = str(body.description);
  if (description === '') {
    flash.set(req, 'error', 'Description is required.');
    res.redirect(`/orders/${orderId}`);
    return;
  }
  // Owner decision D-385 (18 Nov 2026): the line's Sold as sets its HS code (a form without the field keeps the line's).
  const soldAs = await require('../services/productForms').checkLine(await soldAsInput(req, order, product, Number(product.line_no)));
  if (soldAs.refusal !== null) {
    flash.set(req, 'error', soldAs.refusal);
    res.redirect(`/orders/${orderId}#step-products`);
    return;
  }
  if (soldAs.spec !== null) body.hs_code = String(soldAs.hs_code);
  // D-257 0B: a category other than Natural Stone fills its default HS code and unit, and allows only its units.
  const unitError = await require('../repositories/productCategoryRepository').applyLineDefaults(body);
  if (unitError !== null) {
    flash.set(req, 'error', `Product line: ${unitError}`);
    res.redirect(`/orders/${orderId}#step-products`);
    return;
  }
  const { lineType, hsCode, sacCode, error: lineTypeError } = await lineTypeInput(body);
  const { categoryId, values: attributeValues, error: categoryError } = await categoryInput(body, lineType, product.category_id ? Number(product.category_id) : null);
  if ((lineTypeError ?? categoryError) !== null) {
    flash.set(req, 'error', lineTypeError ?? categoryError);
    res.redirect(`/orders/${orderId}`);
    return;
  }

  // Owner decision D-336: "As per annexure" — never with "Qty To Be Confirmed"; the size is in the annexure.
  const [perAnnexure, annexureError] = annexureLineInput(body, product.as_per_annexure);
  if (annexureError !== null) {
    flash.set(req, 'error', `Product line: ${annexureError}`);
    res.redirect(`/orders/${orderId}#step-products`);
    return;
  }
  // Owner decision D-339: No. of pieces → the quantity is worked out on the server
  // (a form without the field keeps the line's pieces and size note).
  const piecesForm = detailedLines(order) && Object.prototype.hasOwnProperty.call(body, 'pieces_count');
  const [pieces, sizeNote, piecesError] = piecesForm ? piecesInput(body, null, perAnnexure) : [null, null, null];
  if (piecesError !== null) {
    flash.set(req, 'error', `Product line: ${piecesError}`);
    res.redirect(`/orders/${orderId}#step-products`);
    return;
  }

  // QA Round 6, R6-N14/N15: quantity, price and line value within what can be stored.
  const lineError = orderLineValidator.checkLine(str(body.quantity), !!body.quantity_is_tbc, str(body.unit_price))
    // Owner decision item 10a: above about 20 containers of its unit, only with "I confirm this quantity".
    || await quantityLimits.check(str(body.quantity), str(body.unit), !!body.quantity_is_tbc, !!body[quantityLimits.TICK]);
  if (lineError) {
    flash.set(req, 'error', `Product line: ${lineError}`);
    res.redirect(`/orders/${orderId}`);
    return;
  }

  // Owner decision D-245 P2: never below the product's minimum price.
  const catalogId = Object.prototype.hasOwnProperty.call(body, 'catalog_product_id') ? await catalogProductInput(body.catalog_product_id) : (product.catalog_product_id ? Number(product.catalog_product_id) : null);
  const newPriceIn = str(body.unit_price) || null;
  const priceUnchanged = newPriceIn !== null && product.unit_price !== null && Math.abs(Number(product.unit_price) - Number(newPriceIn)) < 0.005
    && Number(product.catalog_product_id || 0) === Number(catalogId || 0);
  // D-255: the chosen options (a form without the field keeps the line's options).
  const olp = require('../services/orderLinePricing');
  let specSel = Object.prototype.hasOwnProperty.call(body, 'spec_json') ? olp.selectionInput(body.spec_json) : olp.selectionInput(String(product.spec_selection ?? ''));
  // D-270 (point 25): the piece size (a form without the fields keeps the line's size); a typed thickness chooses the option.
  const has = (k) => Object.prototype.hasOwnProperty.call(body, k);
  const [lineSize, sizeError] = has('piece_length_cm') || has('piece_width_cm') || has('piece_thickness_cm')
    ? lineSizeInput(body)
    : [{ piece_length_cm: product.piece_length_cm ?? null, piece_width_cm: product.piece_width_cm ?? null, piece_thickness_cm: product.piece_thickness_cm ?? null }, null];
  let syncError = null;
  if (sizeError === null) [specSel, syncError] = await olp.syncThickness(catalogId, specSel, lineSize.piece_thickness_cm);
  const specUnchanged = JSON.stringify(specSel) === JSON.stringify(olp.selectionInput(String(product.spec_selection ?? '')));
  const sizeUnchanged = JSON.stringify(olp.lineSize(lineSize)) === JSON.stringify(olp.lineSize(product))
    && str(body.unit).toUpperCase() === String(product.unit ?? '').trim().toUpperCase();
  {
    const orderLinePricing = require('../services/orderLinePricing');
    const refusal = sizeError ?? syncError ?? (await orderLinePricing.pickRefusal(order.currency_code, catalogId, lineType, Object.prototype.hasOwnProperty.call(body, 'catalog_product_id') ? body.catalog_product_id : null))
      // D-348: Thickness and Size / format chosen — a saved line whose product and options are unchanged keeps them.
      // D-385: with a Sold as, what is needed follows the unit instead (a line "As per annexure" has its size there).
      ?? (soldAs.spec !== null
        ? (perAnnexure || (specUnchanged && sizeUnchanged && Number(product.catalog_product_id || 0) === Number(catalogId || 0)
            && Number(product.hs_spec_id || 0) === Number(soldAs.spec.id))
          ? null : await require('../services/productForms').unitNeedsRefusal(Number(product.line_no), str(body.unit) || null, lineSize, catalogId, specSel))
        : (specUnchanged && Number(product.catalog_product_id || 0) === Number(catalogId || 0) ? null
          : await orderLinePricing.requiredSpecsRefusal(Number(product.line_no), catalogId, lineType, specSel)))
      ?? (priceUnchanged && specUnchanged && sizeUnchanged ? null : await orderLinePricing.saveRefusal(order, catalogId, lineType, newPriceIn, seesPriceBuildup(req),
        specSel, str(body.unit) || null, null, lineSize,
        // D-338 (1c): a line "As per annexure" has no size — its own wording.
        perAnnexure ? Number(product.line_no) : null));
    if (refusal !== null) {
      flash.set(req, 'error', lineRefusalText(refusal));
      res.redirect(`/orders/${orderId}#step-products`);
      return;
    }
  }

  const reason = str(body.reason);
  if (!(await orderEditGuard.allow(req, order.current_stage_number, !!order.is_locked, reason, 'order_products', productId, 'product_line'))) {
    res.redirect(`/orders/${orderId}`);
    return;
  }

  await orderProductRepository.update(
    productId,
    description,
    str(body.dimensions) || dimensionsFromSize(lineSize),
    str(body.finish) || null,
    str(body.quantity) || null,
    !!body.quantity_is_tbc,
    str(body.unit) || null,
    str(body.unit_price) || null,
    hsCode
  );
  await orderProductRepository.setLineType(productId, lineType, sacCode);
  // Owner decision item 10a: a confirmed large quantity is audited when the quantity or unit changed.
  if (await quantityLimits.isLarge(str(body.quantity), str(body.unit), !!body.quantity_is_tbc)
    && (Math.abs(Number(product.quantity || 0) - Number(str(body.quantity))) > 0.0005 || String(product.unit || '').toUpperCase() !== str(body.unit).toUpperCase() || !!product.quantity_is_tbc)) {
    await quantityLimits.audit(req.user.id, 'order_products', productId, description, str(body.quantity), str(body.unit));
  }
  await require('../repositories/productCategoryRepository').setLineCategory(productId, categoryId, attributeValues);
  // Owner decision 2 Nov 2026 (D-240): the product it was picked from; who set its price.
  if (Object.prototype.hasOwnProperty.call(body, 'catalog_product_id')) {
    await orderProductRepository.setCatalogProduct(productId, await catalogProductInput(body.catalog_product_id));
  }
  if (!specUnchanged || Number(product.catalog_product_id || 0) !== Number(catalogId || 0)) {
    // A changed product or options: the line no longer follows its price request.
    await olp.saveSelection(productId, specSel, null);
  }
  // D-357: a picked line's finish is its chosen Surface finish option (the "More › finish" box is hidden for it).
  await require('../services/surfaceFinishList').applyToLine(productId);
  await orderProductRepository.setPieceSize(productId, lineSize);
  await orderProductRepository.setAsPerAnnexure(productId, perAnnexure);
  if (piecesForm) await orderProductRepository.setPieces(productId, pieces, sizeNote);
  // D-385: the line's Sold as; a changed HS code is audited with its reason.
  await saveLineSoldAs(productId, lineType === 'goods' ? soldAs : null, req.user.id, null);
  const newPrice = str(body.unit_price);
  if (newPrice !== '' && (product.unit_price === null || Math.abs(Number(product.unit_price) - Number(newPrice)) > 0.0001)) {
    await orderProductRepository.setPriceSetBy(productId, req.user.id);
  }
  await saveLineMarketChoice(req, productId, product, req.user.id); // D-441
  // Owner decision D-245 P2: a changed price voids its approval; below the floor goes to the MD.
  await require('../services/orderLinePricing').afterSave(productId, product, req.user.id);
  flash.set(req, 'success', await lineSavedMessage(productId, 'Product line updated.'));
  res.redirect(`/orders/${orderId}`);
}

/**
 * Owner decision D-374 (14 Nov 2026): "Use today's price" — the line takes today's quote (the Price check
 * column's "Quote") and records today's pricing rate. Only while the prices are not fixed (D-342).
 * Twin of OrderController::useTodaysPrice().
 */
async function useTodaysPrice(req, res) {
  const orderId = parseInt(req.params.id, 10);
  const productId = parseInt(req.params.productId, 10);
  const order = await orderRepository.find(orderId);
  const product = await orderProductRepository.find(productId);
  if (!order || !product || Number(product.order_id) !== orderId || Number(product.is_active) !== 1) {
    res.status(404).send('Product line not found.');
    return;
  }
  if (refuseLockedLines(req, res, order)) return;
  const olp = require('../services/orderLinePricing');
  const check = await olp.checkLine(product, await olp.context(order));
  if (check.fixed || !check.figures) {
    flash.set(req, 'error', `Line ${Number(product.line_no)} has no price from Products for today — change its price in Edit.`);
    res.redirect(`/orders/${orderId}#line-${productId}`);
    return;
  }
  const reason = str(req.body.reason);
  if (!(await orderEditGuard.allow(req, order.current_stage_number, !!order.is_locked, reason, 'order_products', productId, 'product_line'))) {
    res.redirect(`/orders/${orderId}`);
    return;
  }
  const price = require('../helpers/money').round2(Number(check.figures.quote)).toFixed(2);
  await orderProductRepository.setUnitPrice(productId, price);
  await orderProductRepository.setPriceSetBy(productId, req.user.id);
  await auditLogRepository.log(req.user.id, 'ORDER_LINE_TODAYS_PRICE', 'order_products', productId, 'unit_price',
    product.unit_price !== null && product.unit_price !== undefined ? String(product.unit_price) : null, price, reason !== '' ? reason : null);
  await olp.afterSave(productId, product, req.user.id);
  const rate = await require('../services/fxRateService').rate(await require('../repositories/pricingRepository').settings());
  const fmt = (n) => Number(n).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
  flash.set(req, 'success', await lineSavedMessage(productId, `Line ${Number(product.line_no)} now uses today's price: ${order.currency_code || 'USD'} ${fmt(price)} (₹${fmt(rate)} per USD).`));
  res.redirect(`/orders/${orderId}#line-${productId}`);
}

async function deleteProduct(req, res) {
  const orderId = parseInt(req.params.id, 10);
  const productId = parseInt(req.params.productId, 10);
  const order = await orderRepository.find(orderId);
  const product = await orderProductRepository.find(productId);
  if (!order || !product || product.order_id !== orderId) {
    res.status(404).send('Product line not found.');
    return;
  }
  if (refuseLockedLines(req, res, order)) return;

  const reason = str(req.body.reason);
  if (!(await orderEditGuard.allow(req, order.current_stage_number, !!order.is_locked, reason, 'order_products', productId, 'product_removed'))) {
    res.redirect(`/orders/${orderId}`);
    return;
  }

  await orderProductRepository.softDelete(productId);
  // Owner, 14 Nov 2026 (D-373): every removal is in the Audit Log (no prices: the log is not money-gated).
  const qty = product.quantity !== null && product.quantity !== undefined ? ` — ${String(Number(product.quantity))} ${product.unit || ''}` : '';
  await auditLogRepository.log(req.user.id, 'ORDER_LINE_REMOVED', 'order_products', productId, 'line_no',
    `Line ${Number(product.line_no)}: ${product.description}${qty}`.trimEnd(), null, reason !== '' ? reason : null);
  await orderProductRepository.renumber(orderId); // owner, 14 Nov 2026: lines stay 1, 2, 3 … with no gap
  flash.set(req, 'success', 'Product line removed.');
  res.redirect(`/orders/${orderId}`);
}

/** Clones a product line — the common case is "same product, just the name or dimension changed". */
async function duplicateProduct(req, res) {
  const orderId = parseInt(req.params.id, 10);
  const productId = parseInt(req.params.productId, 10);
  const order = await orderRepository.find(orderId);
  const product = await orderProductRepository.find(productId);
  if (!order || !product || product.order_id !== orderId) {
    res.status(404).send('Product line not found.');
    return;
  }
  if (refuseLockedLines(req, res, order)) return;

  const reason = str(req.body.reason);
  if (!(await orderEditGuard.allow(req, order.current_stage_number, !!order.is_locked, reason, 'order_products', productId, 'product_duplicated'))) {
    res.redirect(`/orders/${orderId}`);
    return;
  }

  // Owner decision D-271/D-272 (points 13 and 24): an exact copy right below; its price is checked at once.
  const copyId = await orderProductRepository.duplicate(productId);
  await require('../services/orderLinePricing').afterSave(copyId, null, req.user.id);
  await auditLogRepository.log(req.user.id, 'ORDER_LINE_DUPLICATED', 'order_products', copyId, 'copied_from_id', null, String(productId));
  const copyNo = Number(product.line_no) + 1;
  flash.set(req, 'success', await lineSavedMessage(copyId, `Line ${copyNo} is an exact copy of line ${product.line_no} — change what differs (e.g. the size). The MD's price approval is not copied: the copy's price was checked again.`));
  res.redirect(`/orders/${orderId}?copied=${copyId}#line-${copyId}`);
}

/** The order's owner per department, with whom this person may choose from (a manager for their own department; MD/ED, Admin for all). */
async function departmentOwnersFor(req, orderId) {
  const owners = await departmentTaskRepository.ownersForOrder(orderId);
  const userId = req.user ? req.user.id : null;
  const scope = userId !== null && req.session ? await departmentTaskRepository.scopeFor(await activeDepartmentService.current(req, userId)) : null;
  for (const o of owners) {
    o.mayAssign = userId !== null && !!(req.permissions && req.permissions.assign_department_owner) && (scope === null || scope.includes(String(o.code)));
    o.candidates = o.mayAssign ? await departmentTaskRepository.candidates(Number(o.department_id)) : [];
  }
  return owners;
}

async function show(req, res) {
  const orderId = parseInt(req.params.id, 10);
  let order = await orderRepository.find(orderId);
  if (!order) {
    res.status(404).send('Order not found.');
    return;
  }
  // Archiving only removes an order from the default listing, and a
  // guessed/bookmarked URL must not bypass the order-assignment scoping
  // the Orders list and Kanban board apply — both checked in
  // orderAccessService, shared with the file download route. Visibility
  // only: never decides who may act on a step.
  const accessDenied = await orderAccessService.denialReason(order, req.user && req.user.id, req.permissions);
  if (accessDenied !== null) {
    res.status(403).send(accessDenied);
    return;
  }
  // Owner decision D-257 Phase 2: a Domestic Trade order has its own page and stages.
  if ((await require('../services/domesticOrderService').isDomesticOrder(order)) && (await require('../repositories/domesticOrderRepository').find(order.id))) {
    await require('./domesticOrderController').show(req, res, order);
    return;
  }
  // D-405 (22 Nov 2026): products or freight changed since the insurance was set — recalculate it now.
  const insRecalc = await require('../services/marineInsurance').sync(orderId, req.user ? req.user.id : null);
  if (insRecalc) {
    order = await orderRepository.find(orderId);
    if (moneyVisibility.can(req.permissions, 'selling')) {
      flash.set(req, 'warning', require('../services/marineInsurance').recalcMessage(insRecalc, String(order.currency_code || '')));
    }
  }
  const seesAllOrders = !!req.permissions.view_all_orders;
  const canAssignOwner = !!req.permissions.assign_order_owner;

  const stages = await orderStageRepository.forOrder(orderId);
  const stageByNumber = {};
  for (const s of stages) stageByNumber[s.stage_number] = s;

  // Owner decision (2026-10-28): CAFIN is visible only to holders of the
  // "View & download CAFIN" permission — hidden from the document list too.
  const canViewCafin = !!req.permissions.view_cafin;
  let documents = await documentRepository.forOrder(orderId);
  if (!canViewCafin) documents = documents.filter((d) => d.document_type_code !== 'CAFIN');
  // Owner request (1 Nov 2026): the "All Documents" panel also lists every file uploaded for the
  // order (client, staff, associate) — only those this person may download (same gates as
  // fileStoreController.download, so no link answers 403).
  // Owner request (2 Nov 2026): the document lists show only what this person may open —
  // a document whose money they cannot see (e.g. the Supplier PO for Sales, the BL
  // Instruction for Procurement) is left out entirely, not listed without a link.
  const visibleDocuments = documents.filter((d) => moneyVisibility.canSeeDocument(req.permissions, d.document_type_code));
  const uploadedFiles = [];
  for (const f of await require('../repositories/fileStoreRepository').uploadedForOrder(orderId)) {
    if (!(await moneyVisibility.canSeeFile(req.permissions, f.id))) continue;
    if (!req.permissions.manage_incentives && (await require('../repositories/associateRepository').isAgreementFile(f.id))) continue;
    uploadedFiles.push(f);
  }
  // QA Round 8, R8-N06: the reviewer list offers a document's own generator only when the
  // self-approval rule 'document_review' allows them (Admin → Self-approval rules, D-221).
  const selfReviewOk = {};
  for (const d of documents) {
    const gen = Number(d.generated_by || 0);
    if (gen > 0 && selfReviewOk[gen] === undefined) {
      selfReviewOk[gen] = await require('../services/selfApprovalRules').allowed('document_review', gen);
    }
    d.generator_may_self_review = gen > 0 && selfReviewOk[gen];
  }
  const reviewsByDocument = {};
  const crossVerificationsByDocument = {};
  for (const d of documents) {
    reviewsByDocument[d.id] = await documentReviewRepository.forDocument(d.id);
    crossVerificationsByDocument[d.id] = await documentCrossVerificationRepository.forDocument(d.id);
  }

  // External QA report M-08: "Regenerating an earlier-stage document
  // after later stages passed: mandatory confirmation ... App only
  // warns." Precomputed once per already-generated type (clicking its
  // Generate button would be a regeneration) so the page's own JS can
  // show a specific, named confirm() dialog before the POST even goes
  // out, instead of only warning after the fact.
  const regenerationRisk = {};
  for (const existingCode of [...new Set(documents.map((d) => d.document_type_code))]) {
    const downstream = await documentGenerationService.downstreamDocumentsAtRisk(orderId, existingCode);
    if (downstream.length) {
      regenerationRisk[existingCode] = downstream;
    }
  }

  const disputes = await disputeRepository.forOrder(orderId);
  const complaints = await orderComplaintRepository.forOrder(orderId);

  // External QA report M-09: formal cancellation workflow, distinct from
  // Mark as Lost (which only ever applies pre-money, while the order is
  // still 'active' with no BL on file). A request here never changes the
  // order's own status; only an approval does.
  const pendingCancellation = await orderCancellationRepository.findPendingForOrder(orderId);
  if (pendingCancellation) pendingCancellation.requested_at_label = dayMonthYearTime(pendingCancellation.requested_at); // D-408
  const cancellationHistory = await orderCancellationRepository.forOrder(orderId);
  const approvedCancellation = cancellationHistory.find((c) => c.status === 'approved') || cancellationHistory[0] || null;
  // Owner decision D-320 (point 26): "Log in as client" in the order page's More menu —
  // the same four checks as the button on the client page.
  const actionBarClient = (req.permissions || {}).impersonate_client ? await clientRepository.find(order.client_id) : null;
  const canLogInAsClient = !!(actionBarClient && Number(actionBarClient.allow_staff_impersonation) === 1 && Number(actionBarClient.is_active) === 1
    && (await companySettingsRepository.get('client_impersonation_enabled')) === '1');

  // Real gap this closes: emailLogRepository.forOrder() already existed
  // but nothing on this page ever called it, so the "Send to Buyer" link
  // would silently reappear after a Level-2 rejection or a cron dispatch
  // failure with no visible reason, and nothing stopped a second Level-1
  // request from being submitted while an earlier one still sat in the
  // approval queue. Grouped by document_id so each document's own send
  // history renders next to its own review/approval block below.
  const emailLogByDocument = {};
  for (const log of await emailLogRepository.forOrder(orderId)) {
    if (log.document_id !== null) {
      (emailLogByDocument[log.document_id] = emailLogByDocument[log.document_id] || []).push(log);
    }
  }

  const supplierPo = await orderSupplierPoRepository.findLatestForOrder(orderId);

  // docs/schema.sql Section BT — export process step 8a: whether this
  // order even has a 3rd-party inspection to track a fee for reuses the
  // existing Compliance Checklist's own "Pre-Shipment Inspection" row
  // rather than a second, duplicate flag — not yet marked 'skipped'
  // (not applicable) means it's still relevant.
  const complianceTasksForOrder = await orderComplianceTaskRepository.forOrder(orderId);
  const pendingInspectionTask = complianceTasksForOrder.some((t) => require('../services/shipmentGateService').isInspectionTask(t) && t.status !== 'skipped');
  const canManageOrderFinancialsForInspection = !!req.permissions.manage_order_financials;
  const exportBenefitSchemesForOrder = await orderExportBenefitSchemeRepository.forOrder(orderId);

  const duplicatedFromOrder = order.duplicated_from_order_id
    ? await orderRepository.find(order.duplicated_from_order_id)
    : null;
  const duplicatedIntoOrders = await orderRepository.findOrdersDuplicatedFrom(orderId);

  const activeUsers = await userRepository.listActive();
  const usersById = {};
  for (const u of activeUsers) usersById[u.id] = u.name;

  // Phase 6: precomputed here (not inside the .njk) since nunjucks macros
  // can't await a repository call — mirrors the PHP view's inline closures,
  // which call CaFyLockRepository::lockMessageForDate() directly.
  const paymentForLocks = await orderPaymentStatusRepository.find(orderId);
  // Batch 3 #3: each leg's exchange-rate widget reuses that SAME leg's own
  // lock message (no more combined exchangeRate key) — same per-leg FY
  // lock as its INR Actual widget.
  const caLockMessages = { advance: null, balance: null, freight: null };
  if (paymentForLocks) {
    caLockMessages.advance = await caFyLockRepository.lockMessageForDate(paymentForLocks.advance_cleared_at);
    caLockMessages.balance = await caFyLockRepository.lockMessageForDate(paymentForLocks.balance_cleared_at);
    caLockMessages.freight = await caFyLockRepository.lockMessageForDate(paymentForLocks.freight_cleared_at);
  }
  const piIntake = await piIntakeRepository.latestForOrder(orderId);
  let piFormFullLink = null;
  if (
    piIntake
    && ['awaiting_client', 'rejected'].includes(piIntake.status)
    && parseDbDateTime(piIntake.access_token_expires_at).getTime() > Date.now()
  ) {
    piFormFullLink = `${env.get('APP_URL', '').replace(/\/+$/, '')}/pi-details/${piIntake.access_token_plain}`;
  }

  // 90-item backlog #75: a public, no-login link covering both this
  // stage's OC acknowledgement and the client-portal Buyer PO upload.
  // QA-5 L-24: buyer_action_token_plain is encrypted at rest
  // (encryptionService) — decrypt it here, the one place it's ever
  // rendered back to staff.
  let buyerActionFullLink = null;
  const buyerActionTokenPlain = encryptionService.decrypt(order.buyer_action_token_plain);
  const buyerActionLinkValid = !!buyerActionTokenPlain
    && !!order.buyer_action_token_expires_at
    && parseDbDateTime(order.buyer_action_token_expires_at).getTime() > Date.now();
  if (buyerActionLinkValid) {
    buyerActionFullLink = `${env.get('APP_URL', '').replace(/\/+$/, '')}/buyer-action/${buyerActionTokenPlain}`;
  }

  // Owner request (2026-10-27): the Payment Action Link (5d / 9c / 11c),
  // decrypted the same way for staff to re-copy.
  let paymentActionFullLink = null;
  const paymentActionTokenPlain = encryptionService.decrypt(order.payment_action_token_plain);
  if (paymentActionTokenPlain && order.payment_action_token_expires_at
    && parseDbDateTime(order.payment_action_token_expires_at).getTime() > Date.now()) {
    paymentActionFullLink = `${env.get('APP_URL', '').replace(/\/+$/, '')}/payment-action/${paymentActionTokenPlain}`;
  }

  // Owner request (2026-10-26, t4): the Step 7c Supplier Action Link,
  // decrypted the same way for staff to re-copy.
  let supplierActionFullLink = null;
  const supplierActionTokenPlain = supplierPo ? encryptionService.decrypt(supplierPo.supplier_action_token_plain) : null;
  if (supplierActionTokenPlain && supplierPo.supplier_action_token_expires_at
    && parseDbDateTime(supplierPo.supplier_action_token_expires_at).getTime() > Date.now()) {
    supplierActionFullLink = `${env.get('APP_URL', '').replace(/\/+$/, '')}/supplier-action/${supplierActionTokenPlain}`;
  }

  const supplierFactoryAddressesBySupplier = await supplierFactoryAddressRepository.allGroupedBySupplier();
  // User-reported batch item 12: a flat supplierId -> [addressText] map
  // alongside the full-row one above, embedded per <option> for the
  // Delivery Location dropdown's client-side repopulation — Nunjucks has
  // no built-in way to pluck one field out of a list of objects inline.
  const supplierFactoryAddressTextsBySupplier = {};
  for (const [supplierId, addresses] of Object.entries(supplierFactoryAddressesBySupplier)) {
    supplierFactoryAddressTextsBySupplier[supplierId] = addresses.map((a) => a.address);
  }

  const assigneesForView = await orderAssigneeRepository.forOrder(orderId);

  // Owner decisions (2026-10-27): bill first, then pay — the supplier's bills
  // (7e / 10a) and the logistics partners' bills (Group C), and the order's
  // actual expenses with receipts (12a).
  const vendorBills = await orderVendorBillRepository.forOrder(orderId);
  const logisticsBanks = {};
  for (const partnerId of [...new Set(vendorBills.filter((b) => b.logistics_partner_id).map((b) => Number(b.logistics_partner_id)))]) {
    logisticsBanks[partnerId] = vendorDetailsRepository.bankDetails(await vendorDetailsRepository.find('logistics_partner', partnerId));
  }
  const canManageOrderFinancialsForBills = !!req.permissions.manage_order_financials;

  // Owner decision 2026-10-30: the team incentive box (Step 12d) — manage_incentives; D-245 P4: the ED
  // (view_price_buildup) sees it read-only, and only manage_pricing (the MD) changes or locks it.
  const canManageIncentives = !!req.permissions.manage_incentives;
  const incentiveCanEdit = !!req.permissions.manage_pricing;
  const incentiveSee = canManageIncentives || !!req.permissions.view_price_buildup;
  let incentiveView = { incentiveCanEdit };
  if (incentiveSee) {
    const incentiveService = require('../services/incentiveService');
    const incentiveRepository = require('../repositories/incentiveRepository');
    const incentiveCalc = await incentiveService.calculate(orderId);
    incentiveView = {
      incentiveCanEdit,
      incentiveRow: await incentiveRepository.forOrder(orderId),
      incentiveCalc,
      incentiveRoleList: Object.values(incentiveCalc.roles),
      incentiveReadyReason: incentiveCalc.state === 'open' ? await incentiveService.readyReason(orderId) : null,
      incentiveRuleText: incentiveService.ruleText(incentiveCalc),
      incentivePayouts: await incentiveRepository.payoutsForOrder(orderId),
      // D-259: what the company kept on the locked order (not eligible / above a cap).
      incentiveKept: await incentiveRepository.keptForOrder(orderId),
      incentiveUsers: await userRepository.listActive(),
      incentiveHistory: await incentiveRepository.history(orderId),
      // Owner 2 Nov 2026 (point 10): nothing associate-related when the client has no associate.
      incentiveHasAssociate: !!(await db.queryOne('SELECT 1 AS x FROM clients WHERE id = :c AND associate_id IS NOT NULL', { c: order.client_id })),
      // Owner request (3 Nov 2026): Step 12d only while the team incentive program is on — or, when it is
      // off, for an associate's commission; D-245 P4: also for the MD, who may set an incentive by hand.
      incentiveProgramOn: !!(await incentiveService.settings()).enabled,
    };
    // D-264: the associate's commission, fixed by itself when the buyer paid in full.
    const fixedRow = incentiveView.incentiveRow;
    if (fixedRow && fixedRow.associate_fixed_at) {
      const ac = require('../services/associateCommission');
      const ap = incentiveView.incentivePayouts.find((x) => x.payee_kind === 'associate' && (x.clawback_of_payout_id === null || x.clawback_of_payout_id === undefined)) || null;
      const claim = !!(ap && ap.due_on) && (await ac.settings()).claim_hold && await ac.claimOpen(orderId, String(ap.due_on).slice(0, 10));
      incentiveView.associateFixed = {
        currency: String(fixedRow.associate_currency), amount_fc: Number(fixedRow.associate_amount_fc), amount_inr: Number(fixedRow.associate_amount_inr),
        rate: Number(fixedRow.associate_fixed_rate), fixed_on: String(fixedRow.associate_fixed_at).slice(0, 10),
        label: ap ? require('../repositories/associatePortalRepository').payoutLabel(ap, claim, String(ap.incentive_month || '')) : null,
        override_reason: fixedRow.associate_override_fc !== null && fixedRow.associate_override_fc !== undefined ? String(fixedRow.associate_override_reason || '') : null,
        canChange: !!ap && ap.status !== 'paid',
      };
    }
  }
  const incRow = incentiveView.incentiveRow;
  const showIncentiveStep = incentiveSee && (!!incentiveView.incentiveProgramOn
    || !!incentiveView.incentiveHasAssociate || !!(incRow && incRow.associate_id) || incentiveCanEdit
    || ((incRow && incRow.incentive_mode) || 'global') !== 'global' || !!(incRow && incRow.locked_at));

  // Owner decision 2026-10-30: each stage's gating button says, before the
  // click, which of the stage's documents still need generating, approving or
  // sending (the rule stageDocumentBlockedBy() enforces), and stays disabled
  // until they are done.
  const stageGate = {};
  for (const stage of [2, 3, 4, 5, 6, 7, 8]) {
    stageGate[stage] = await documentGenerationService.stageDocumentGate(orderId, stage);
  }
  const stageGateMailOn = await require('../services/emailDispatchService').mailSendingEnabled();
  const gateEscape = (v) => String(v).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;').replace(/'/g, '&#039;');
  const stageGateDisabled = (stage) => (stageGate[stage].length ? ' disabled title="See the note above: this stage\'s document is not finished yet."' : '');
  const stageGateNotice = (stage, action) => {
    if (!stageGate[stage].length) return '';
    const items = stageGate[stage].map((d) => {
      let todo;
      if (d.todo === 'generate') todo = 'not generated yet — generate it, then get it approved' + (d.buyer_facing && stageGateMailOn ? ' and sent to the buyer' : '');
      else if (d.todo === 'approve') todo = 'waiting for approval';
      else if (d.todo === 'approve_send') todo = 'waiting for approval, then sending to the buyer';
      else todo = 'approved — waiting to be sent to the buyer';
      return '<strong>' + gateEscape(d.name) + '</strong>: ' + todo;
    });
    return '<p class="review-banner info stage-gate">&#8505; <span>Before you can ' + gateEscape(action) + ': ' + items.join('; ')
      + '. <a href="/reviews">Open Document Review &amp; Approval</a></span></p>';
  };

  // Owner decision D-310 (point 27, mockup approvals.png): a bar at the very top for whoever may approve
  // something on this order, with a button straight to it; the person who asked sees that it is waiting.
  const approvalsInbox = require('../services/approvalsInbox');
  const approvalBar = (await approvalsInbox.forOrder(req, orderId)).filter((i) => i.bar !== '');
  const approvalWaiting = await approvalsInbox.waitingOnOthers(req, orderId);

  res.renderView(
    'orders/show',
    {
      qtyLevels: await quantityLimits.browserLevels(), // item 10a
      qtyMessage: quantityLimits.MESSAGE,
      approvalBar, // D-310
      destinationCheck: await require('../services/destinationCheck').status(orderId), // D-441
      marketChoice: await (async () => { // D-441: the per-line market drop-down, only while "Offer a market choice on quotations" is on
        const dm = require('../services/destinationMarkets');
        if (!(await dm.quoteChoice())) return null;
        const all = await dm.markets();
        return { list: Object.entries(all).map(([code, m]) => ({ code, name: m.name })), names: Object.fromEntries(Object.entries(all).map(([k, m]) => [k, m.name])) };
      })(),
      myIncentiveLoss: await require('../services/incentiveService').priceLossFor(orderId, req.user.id), // D-441 point 4
      destinationMarketNames: Object.fromEntries(Object.entries(await require('../services/destinationMarkets').markets()).map(([k, m]) => [k, m.name])),
      approvalWaiting, // D-310
      ciAnnexure: await require('../services/annexureChoice').ciStep(order), // D-336
      associateLine: await require('../repositories/associateRepository').lineForClient(Number(order.client_id), req.permissions),
      // Owner decision (2 Nov 2026, gap-list Q-6): ECGC cover, incentive claim tracking, missing eBRC / FIRC.
      complianceTracking: await (async () => {
        const svc = require('../services/complianceTrackingService');
        const p = req.permissions || {};
        const ecgcEdit = !!(p.manage_export_benefit_claims || p.ca_module_manage);
        const ecgcSee = ecgcEdit || !!p.manage_order_financials;
        const claimsSee = !!(p.manage_export_benefit_claims || p.manage_order_financials);
        const claims = claimsSee ? await require('../repositories/caExportBenefitRepository').forOrder(orderId) : [];
        const views = [];
        for (const c of claims) views.push(await svc.claimView(c));
        return {
          ecgcEdit,
          ecgcSee,
          claimsSee,
          ecgc: ecgcSee ? await svc.ecgcPosition(Number(order.client_id)) : null,
          decl: ecgcSee ? await svc.declarationStatus(orderId) : null,
          claims: views,
          missingFirc: await svc.missingFircLegs(orderId),
          today: svc.todayStr(),
        };
      })(),
      stageGateDisabled,
      stageGateNotice,
      canManageIncentives,
      ...incentiveView,
      showIncentiveStep,
      vendorBills,
      // Owner decision D-214, phase 3: what the order needs from Procurement.
      purchaseRequirements: await purchasingRepository.forOrder(orderId),
      lineTypes: orderProductRepository.LINE_TYPES,
      // QA Round 7, R7-N06: which of this order's files the person may download (a link that would answer 403 shows as text).
      fileAllowed: await (async () => {
        const allowed = {};
        for (const f of await require('../repositories/fileStoreRepository').forOrder(orderId)) {
          allowed[f.id] = await moneyVisibility.canSeeFile(req.permissions, f.id);
        }
        return allowed;
      })(),
      // Owner decision D-215 (5a): product categories for the order line forms.
      productCategories: await require('../repositories/productCategoryRepository').all(),
      // Owner decision D-257 0B: the quality documents the lines' categories ask for (none for Natural Stone).
      qualityDocs: await require('../repositories/orderQualityDocumentRepository').forOrder(orderId),
      // D-257 Phase 0B: the Products card (which holds the quality documents) opens while one is still awaited.
      qualityOpen: (await require('../repositories/orderQualityDocumentRepository').forOrder(orderId)).some((qd) => qd.status !== 'approved'),
      qualityStatuses: require('../repositories/orderQualityDocumentRepository').STATUSES,
      // Owner decision D-215 (5a): the order's own payment schedule (advance, milestones, balance).
      paymentSchedule: await require('./paymentMilestoneController').scheduleView(orderId, order),
      // Gap list G-5 (owner, 1 Nov 2026): each leg's receipts, what is still owed, and an approved shortfall.
      partPayments: await partPaymentService.pageData(orderId, await require('../repositories/paymentMilestoneRepository').forOrder(orderId)),
      maxBankChargesPct: await remittanceDifference.maxBankChargesPct(),
      // D-244 (4 Nov 2026): the INR-credited box — "why is it different?" choices and the ₹1 tolerance.
      remitInrChoices: remittanceInr.CHOICES,
      remitInrTolerance: remittanceInr.TOLERANCE_INR.toFixed(2),
      // Follow-up on point 18 (2 Nov 2026): the admin-managed "Why is it different?" reasons.
      remittanceReasons: await remittanceDifference.reasons(),
      canApproveShort: !!(req.permissions && req.permissions.approve_short_payment),
      // Owner decision D-214, phase 4: one owner per department; a department's manager picks theirs.
      departmentOwners: await departmentOwnersFor(req, orderId),
      purchaseStatuses: purchasingRepository.STATUSES,
      todayDate: todayIst(),
      logisticsBanks,
      logisticsPaymentBlocked: await require('./vendorBillController').logisticsPaymentBlockedReason(order),
      orderExpenses: canManageOrderFinancialsForBills ? await orderExpenseRepository.forOrder(orderId) : [],
      expenseSummary: canManageOrderFinancialsForBills ? await orderExpenseRepository.summary(orderId) : null,
      vendorBillLegs: orderVendorBillRepository.SUPPLIER_LEGS,
      logisticsServices: orderVendorBillRepository.LOGISTICS_SERVICES,
      paymentModes: orderVendorBillRepository.PAYMENT_MODES,
      expenseCategories: orderExpenseRepository.CATEGORIES,
      expensePaidBy: orderExpenseRepository.PAID_BY,
      expenseBankRefRequired: orderExpenseRepository.BANK_REFERENCE_REQUIRED, // QA ZOH-005
      moneyBankRef: require('../services/zohoBooksService').moneyBankRef, // QA ZOH-005: "UTR …" / "transaction ref …"
      order,
      canAssignOwner,
      seesAllOrders,
      assignees: assigneesForView,
      assignedUserIds: assigneesForView.map((a) => a.user_id),
      leadTimeDisplayUnit: (await companySettingsRepository.get('lead_time_display_unit')) || 'days',
      // Owner decision: with email sending off there is no "Send to Buyer"
      // action — a document counts as sent once approved
      // (emailDispatchService.markSentIfMailDisabled()).
      mailSendingEnabled: await require('../services/emailDispatchService').mailSendingEnabled(), // D-280: buyer document e-mails on
      messageMailOn: await require('../services/emailPolicy').allows('buyer_messages', 'buyer'), // D-280: order messages have their own switch
      buyerPoCopyRequired: (await companySettingsRepository.get('wet_signature_required_buyer_po')) === '1',
      supplierPoCopyRequired: (await companySettingsRepository.get('wet_signature_required_supplier_po')) === '1',
      products: await orderProductRepository.forOrder(orderId),
      // Owner decision D-215 (5a-2): the Export Service Invoice is offered when the order has service lines.
      serviceLineCount: (await orderProductRepository.forOrder(orderId)).filter((p) => (p.line_type || 'goods') === 'service').length,
      hsCodes: await hsCodeRepository.active(),
      isPostConfirmationOrder: orderEditGuard.isPostConfirmation(order.current_stage_number),
      canOverrideOrderEdit: orderEditGuard.canOverride(req),
      // 90-item backlog Phase 6 Item 4 — the stricter lock check sits in front of the post-confirmation one.
      isLockedOrder: !!order.is_locked,
      canOverrideLockEdit: orderEditGuard.canOverrideLock(req),
      canManageOrders: !!req.permissions.manage_orders,
      // 90-item backlog #57 / Phase 6 Item 3: now a real server-side hard
      // gate too (see documentGenerationService.closureBlockedBy() and
      // closeOrder() below), not just a display-only hint.
      closeBlockedBy: await documentGenerationService.closureBlockedBy(orderId),
      stages,
      stageByNumber,
      payment: await orderPaymentStatusRepository.find(orderId),
      documents,
      uploadedFiles,
      visibleDocuments,
      regenerationRisk,
      pendingCancellation,
      // Owner decision D-337: the order's buyer details compared with the client's current details.
      buyerDetails: await require('../services/buyerDetailsRefreshService').viewFor(order, req),
      canLogInAsClient, // D-320
      approvedCancellation,
      reviewsByDocument,
      crossVerificationsByDocument,
      emailLogByDocument,
      activeUsers,
      fobTotal: await orderProductRepository.totalFobValue(orderId),
      // Owner decision D-245 P2: "Pick from Products" fills the quote price; each line's price check and the MD's approval.
      ...(await linePricingViewData(req, orderId)),
      suppliers: await supplierRepository.all(),
      // D-361 (decision 2, mockups p8 / decision_d2): every supplier's offer for the order's product lines, for the Supplier PO terms form.
      spoOffers: await require('../services/supplierOffers').forOrderPo(orderId),
      logisticsPartners: await logisticsPartnerRepository.all(),
      logisticsServiceTypes: logisticsPartnerRepository.SERVICE_TYPES,
      supplierPo,
      // D-387: what the Supplier PO form's "Product Form" starts with (the order lines' Sold as forms).
      supplierPoDefaultForm: await orderSupplierPoRepository.defaultProductForm(orderId),
      // Owner request (2026-10-27): who to pay in 7e / 10a.
      supplierBank: supplierPo && supplierPo.supplier_id ? vendorDetailsRepository.bankDetails(await vendorDetailsRepository.find('supplier', supplierPo.supplier_id)) : null,
      buyerPoDocuments: await orderBuyerPoDocumentRepository.forOrder(orderId),
      supplierPoDocuments: supplierPo ? await orderSupplierPoDocumentRepository.forSupplierPo(supplierPo.id) : [],
      freight: await orderFreightRepository.find(orderId),
      packing: await orderPackingRepository.find(orderId),
      orderedQuantitySummary: await orderProductRepository.orderedQuantitySummary(orderId),
      // D-262: the tolerance frozen with the order once its PI is approved, else today's setting.
      shortfallTolerance: order.quantity_tolerance_pct !== null && order.quantity_tolerance_pct !== undefined
        ? String(Number(order.quantity_tolerance_pct))
        : ((await companySettingsRepository.get('quantity_shortfall_tolerance_pct')) ?? '5'),
      // D-262: since the PI was approved the order keeps its own copy of the T&C, tolerance and company details.
      frozenSnapshot: order.frozen_at ? ((await require('../services/orderSnapshotService').snapshot(orderId)) || {}) : null,
      frozenTolerance: order.quantity_tolerance_pct !== null && order.quantity_tolerance_pct !== undefined ? String(Number(order.quantity_tolerance_pct)) : '',
      viewerIsMd: await require('../services/incentiveService').isMd(req.user),
      crates: await orderCrateRepository.forOrder(orderId),
      shipping: await orderShippingRepository.find(orderId),
      draftBlReviews: await orderDraftBlReviewRepository.forOrder(orderId),
      production: await orderProductionRepository.find(orderId),
      units: await lookupRepository.dropdownOptions('unit'),
      surfaceFinishes: await lookupRepository.dropdownOptions('surface_finish'),
      // D-357: lines picked from Products whose finish is their Surface finish option (the "More › finish" box is hidden).
      finishFromOption: await (async () => {
        const sfl = require('../services/surfaceFinishList');
        const olp = require('../services/orderLinePricing');
        const out = {};
        for (const p of await orderProductRepository.forOrder(orderId)) {
          if ((await sfl.finishForSelection(p.catalog_product_id ? Number(p.catalog_product_id) : null, olp.lineSelection(p))) !== null) out[p.id] = true;
        }
        return out;
      })(),
      gstRates: await lookupRepository.dropdownOptions('gst_rate'),
      dimensionalTolerances: await lookupRepository.dropdownOptions('dimensional_tolerance'),
      supplierFactoryAddressesBySupplier,
      supplierFactoryAddressTextsBySupplier,
      amendmentCount: (await amendmentRepository.forOrder(orderId)).length,
      // Owner decision D-342: prices and products fixed by the approved Quotation (D-370: or, failing that, the approved PI); the re-issue checklist.
      pricesFixed: require('../services/priceLock').isFixed(order),
      priceLockMessage: require('../services/priceLock').isFixed(order) ? require('../services/priceLock').message(order) : null,
      reissue: req.permissions && req.permissions.manage_orders ? await require('../services/productsAmendmentService').checklist(order) : null,
      complianceTasks: complianceTasksForOrder,
      complianceStatuses: orderComplianceTaskRepository.STATUSES,
      complianceNaReason: orderComplianceTaskRepository.NOT_APPLICABLE_REASON,
      schemeNotEligibleReason: orderExportBenefitSchemeRepository.NOT_ELIGIBLE_REASON,
      pendingInspectionTask,
      // Gap list G-1 / G-3 (owner, 1 Nov 2026): what the Bill of Lading waits for, and who may release it.
      ...(await (async () => {
        const sg = require('../services/shipmentGateService');
        const blockers = await sg.blockers(orderId);
        return {
          shipmentGateBlockers: Object.values(blockers),
          shipmentGateOverrides: (await sg.overrides(orderId)).map((o) => ({ ...o, gates_label: sg.gatesLabel(o.gates) })),
          canOverrideShipmentGates: !!req.permissions.override_shipment_gates,
          inspection: await sg.inspection(orderId),
          inspectionApplies: await sg.inspectionApplies(orderId),
          preShipmentBalance: sg.isPreShipmentBalance(order),
          balanceOpenEarly: await sg.balanceOpenEarly(orderId),
        };
      })()),
      exportBenefitEligibility: exportBenefitSchemesForOrder,
      benefitSettlement: await benefitSettlementService.state(orderId),
      exportBenefitEligibilityStatuses: orderExportBenefitSchemeRepository.STATUSES,
      orderInspectionFee: canManageOrderFinancialsForInspection ? await orderInspectionFeeRepository.find(orderId) : null,
      openDisputeCount: disputes.filter((d) => d.status !== 'Resolved').length,
      openComplaintCount: complaints.filter((c) => c.status !== 'resolved').length,
      piIntake,
      piFormFullLink,
      buyerActionLinkValid,
      buyerActionFullLink,
      paymentActionFullLink,
      supplierActionFullLink,
      clientPaymentReports: await clientPaymentReportRepository.forOrder(orderId),
      ocAcknowledgment: await orderOcAcknowledgmentRepository.find(orderId),
      ocDocGenerated: documents.some((d) => d.document_type_code === 'OC'),
      // 90-item backlog #52/#53: confirmSupplierSigned()/recordBalancePayment()
      // now require their commercial document to actually exist — these
      // drive the matching UI hints (closest existing precedent: ocDocGenerated above).
      suppoDocGenerated: documents.some((d) => d.document_type_code === 'SUPPO'),
      ciDocGenerated: documents.some((d) => d.document_type_code === 'CI'),
      comments: await orderCommentRepository.forOrder(orderId),
      canViewInrActual: !!req.permissions.inr_actual_view,
      canEditInrActual: !!req.permissions.inr_actual_edit,
      canDeleteInrActual: !!req.permissions.inr_actual_delete,
      canOverrideFyLock: caFyLockGuard.canOverride(req),
      caLockMessages,
      usersById,
      // Point 2 follow-up — a RODTEP/export-benefit claim or an expense
      // (ECGC insurance, third-party inspection, ...) can be linked to
      // the specific order it relates to; this surfaces both here so the
      // order page shows every financial detail tied to it at a glance,
      // not just in the separate CA module list screens.
      canViewCaLinks: !!req.permissions.ca_module_view,
      // Owner decision 2026-10-29: the per-order "App vs Zoho" check, for whoever runs the Zoho sync.
      canCheckZoho: !!req.permissions.ca_module_manage,
      // Owner decision 2 Nov 2026 (D-233): "Waiting for Zoho: N" for whoever may see Zoho status.
      zohoWaiting: (req.permissions.ca_module_manage || req.permissions.ca_module_view) ? await require('../services/zohoPendingService').counts(Number(orderId)) : null,
      zohoWaitingSummary: require('../services/zohoPendingService').summary,
      // Owner decision 2 Nov 2026 (D-239): the badge says so when the day's Zoho allowance is used.
      zohoPausedText: (req.permissions.ca_module_manage || req.permissions.ca_module_view) ? await require('../services/zohoPendingService').pausedText() : null,
      linkedExportBenefits: req.permissions.ca_module_view ? await caExportBenefitRepository.forOrder(orderId) : [],
      // Owner request (2026-10-26): Step 12c lists this order's claims for manage_order_financials holders.
      orderBenefitClaims: req.permissions.manage_order_financials ? await caExportBenefitRepository.forOrder(orderId) : [],
      linkedCaExpenses: req.permissions.ca_module_view ? await caExpenseRepository.forOrderCounted(orderId) : [],
      canManageCaInternalDoc: !!req.permissions.ca_internal_doc_manage,
      canViewCafin,
      paymentTermsApproval: await paymentTermsApprovalService.state(orderId),
      canApprovePaymentTerms: !!req.permissions.approve_payment_terms,
      // D-269: who can approve, named from the permission, not "MD/ED".
      paymentTermsApprovers: await paymentTermsApprovalService.whoCanApprove(),
      caInternalDoc: canViewCafin ? await documentRepository.findLatestForOrderAndTypeCode(orderId, 'CAFIN') : null,
      // Reorder-to-supplier linking + Order Profitability Sheet (docs/schema.sql
      // Section AP) — gated on the new, deliberately stricter
      // manage_order_financials permission rather than ca_module_view, per
      // the user's own ask that this specific section stay
      // Super-Admin-plus-explicitly-granted-roles only.
      canManageOrderFinancials: !!req.permissions.manage_order_financials,
      // Owner decision (2026-10-26): the full ledger only for manage_order_financials holders.
      ledger: await orderLedgerService.forOrder(orderId, order.currency_code || '', !!req.permissions.manage_order_financials),
      orderCostEntries: req.permissions.manage_order_financials ? await orderCostEntryRepository.forOrder(orderId) : [],
      costEntryCategories: orderCostEntryRepository.CATEGORIES,
      costEntryPaidFrom: orderCostEntryRepository.PAID_FROM,
      costEntryBankRefRequired: orderCostEntryRepository.BANK_REFERENCE_REQUIRED, // QA ZOH-005
      costEntryNotInZoho: orderCostEntryRepository.NOT_IN_ZOHO,
      // Not gated on manage_order_financials like the cost-entry fields
      // above — Step 5d/5e (LC payment leg) needs this for anyone viewing
      // the order page, not just Order Financials staff.
      orderLcDetails: await orderLcDetailRepository.find(orderId),
      // Gap list G-4 (owner, 1 Nov 2026): the LC's amendments, the date warnings; G-2: after-BL balance wording.
      orderLcAmendments: await require('../repositories/orderLcAmendmentRepository').forOrder(orderId),
      lcWarnings: orderLcDetailRepository.dateWarnings(await orderLcDetailRepository.find(orderId)),
      balanceDueAfterBl: require('../services/balanceDueService').dueAfterBl(order),
      orderTravelExpenses: req.permissions.manage_order_financials ? await orderTravelExpenseRepository.find(orderId) : null,
      profitability: req.permissions.manage_order_financials ? await orderProfitabilityService.computeForOrder(orderId) : null,
      // Owner decision 2026-10-31 (GST under LUT): shown for information only — the cost keeps its GST.
      orderPurchaseGst: req.permissions.manage_order_financials ? await require('../repositories/gstRefundRepository').gstOnOrderBills(orderId) : null,
      exportBenefitSchemes: await lookupRepository.dropdownOptions('export_benefit_scheme'),
      duplicatedFromOrder,
      duplicatedIntoOrders,
      additionalDocuments: await fileStoreRepository.additionalDocumentsForOrder(orderId),
      blEndorsement: await orderBlEndorsementRepository.find(orderId),
      blEndorsementDoc: await documentRepository.findLatestForOrderAndTypeCode(orderId, 'BLE'),
      containerTypes: await lookupRepository.dropdownOptions('container_type'),
      // docs/schema.sql Section BV — rating/comments aren't financial
      // data, so this isn't gated behind manage_order_financials.
      orderFeedback: await orderFeedbackRepository.find(orderId),
      testimonialSuggestion: await testimonialSuggestionService.forOrder(orderId),
    },
    'layout/base'
  );
}

/**
 * Order ownership / assignment visibility — adds a staff member to an
 * order's assignee list. Route-gated to assign_order_owner (Admin/MD/ED
 * only); this function doesn't re-check it. Visibility-only: never
 * touches stage-gate or action-permission checks elsewhere on this
 * order.
 */
async function addAssignee(req, res) {
  const orderId = parseInt(req.params.id, 10);
  const order = await orderRepository.find(orderId);
  if (!order) {
    flash.set(req, 'error', 'Order not found.');
    res.redirect('/orders');
    return;
  }

  const userId = parseInt(req.body.user_id, 10) || 0;
  const user = userId > 0 ? await userRepository.findById(userId) : null;
  if (!user || !user.is_active) {
    flash.set(req, 'error', 'Select a valid, active user to assign this order to.');
    res.redirect(`/orders/${orderId}`);
    return;
  }

  try {
    await orderAssignmentService.addAssignee(orderId, userId, req.user.id);
    flash.set(req, 'success', `${user.name} added as an assignee on this order.`);
  } catch (e) {
    flash.setErrorFromException(req, e);
  }
  res.redirect(`/orders/${orderId}`);
}

/**
 * Order ownership / assignment visibility — removes a staff member from
 * an order's assignee list. Route-gated to assign_order_owner (Admin/MD/
 * ED only); this function doesn't re-check it.
 */
async function removeAssignee(req, res) {
  const orderId = parseInt(req.params.id, 10);
  const userId = parseInt(req.params.userId, 10);
  const order = await orderRepository.find(orderId);
  if (!order) {
    flash.set(req, 'error', 'Order not found.');
    res.redirect('/orders');
    return;
  }

  try {
    await orderAssignmentService.removeAssignee(orderId, userId, req.user.id);
    flash.set(req, 'success', 'Assignee removed from this order.');
  } catch (e) {
    flash.setErrorFromException(req, e);
  }
  res.redirect(`/orders/${orderId}`);
}

/**
 * Staff-initiated: generates (or regenerates) a per-order PI-stage
 * intake link and emails it to the client's on-file address — mirroring
 * clientPortalService's set-password email pattern. The link is also
 * flashed back once, same as a freshly created user's temp password, so
 * staff always have a way to hand it over even when no SMTP is
 * configured yet (emailService degrades to a log line in that case,
 * never a thrown error).
 */
/**
 * Owner decision (2026-10-26): Step 5c (Generate PI) stays locked until the
 * client's PI-stage form is applied (5b) — so when a client won't use the
 * form, staff record that here (reason required, audit-logged), which
 * completes 5a/5b and unlocks 5c.
 */
async function skipPiForm(req, res) {
  const orderId = parseInt(req.params.id, 10);
  if (!(await orderRepository.find(orderId))) {
    res.status(404).send('Order not found.');
    return;
  }
  const reason = str(req.body.skip_reason);
  const error = reasonValidator.check(reason);
  if (error) {
    flash.set(req, 'error', error);
    res.redirect(`/orders/${orderId}#step-5b-pi-intake-apply`);
    return;
  }
  await orderRepository.markPiFormSkipped(orderId, req.user.id, reason);
  await auditLogRepository.log(req.user.id, 'PI_FORM_SKIPPED', 'orders', orderId, 'pi_form_skipped_at', null, require('../helpers/dbDateTime').formatForDb(new Date()) /* QA batch 4, PAR-1: IST, as PHP date() */, reason);
  flash.set(req, 'success', 'PI-stage form skipped — Step 5c (Generate Proforma Invoice) is now open.');
  res.redirect(`/orders/${orderId}`);
}

/**
 * Owner request (3 Nov 2026): after any link is generated the page returns to that
 * card, opened, with the new link focused. ?open= forces a fresh page load (a bare
 * #hash on the same URL would not reload); the hash opens and scrolls to the card.
 */
function linkReturnUrl(orderId, anchor) {
  return `/orders/${orderId}?open=${encodeURIComponent(anchor)}#${anchor}`;
}

/** The card a link form came from (its return_to), or the given default. */
function linkReturnAnchor(req, fallback) {
  const returnTo = String((req.body && req.body.return_to) || '');
  return /^step-[a-z0-9-]+$/.test(returnTo) ? returnTo : fallback;
}

async function generatePiFormLink(req, res) {
  const orderId = parseInt(req.params.id, 10);
  const order = await orderRepository.find(orderId);
  if (!order) {
    res.status(404).send('Order not found.');
    return;
  }

  const user = req.user;
  const rawToken = await piIntakeRepository.createLink(orderId, user.id);
  const link = `${env.get('APP_URL', '').replace(/\/+$/, '')}/pi-details/${rawToken}`;

  // QA batch 3 MAIL-4: fall back to the client record's e-mail; MAIL-2: report what really happened.
  const clientEmail = await require('../services/emailDispatchService').clientEmailFor(order);
  let sent = false;
  if (clientEmail !== null) {
    // 90-item backlog #37: admin-editable (Admin > Settings > Email
    // Templates) — this exact original wording is the fallback.
    const rendered = await emailTemplateRepository.renderOrDefault(
      'pi_form_link',
      { '{order_reference}': order.order_reference, '{pi_form_link}': link },
      'NexaCrest — please confirm your details for the proforma invoice',
      'Hello,\n\n'
        + 'Thank you for accepting our Quotation for order {order_reference}.\n\n'
        + 'Before we can send your proforma invoice, please confirm your shipping details and who receives the goods:\n{pi_form_link}\n\n'
        + 'This link works for 30 days.\n\n'
        + 'NexaCrest International Private Limited'
    );
    sent = await emailService.sendPlainText(clientEmail, rendered.subject, rendered.body, { kind: 'buyer_links', audience: 'buyer' });
  }

  await auditLogRepository.log(user.id, 'PI_INTAKE_LINK_GENERATED', 'orders', orderId, null, null, null, 'PI-stage intake link generated' + (sent ? ' and emailed to client' : (clientEmail !== null ? ' — the e-mail was not sent, hand this link over directly' : ' — no client email on file, hand this link over directly')));
  flash.set(req, 'success', await require('../services/emailDispatchService').linkMailOutcome('PI-stage form link', clientEmail, sent, link), link);
  res.redirect(linkReturnUrl(orderId, 'step-5a-pi-form-link'));
}

/**
 * Port of App\Controllers\OrderController::generateBuyerActionLink.
 * 90-item backlog #75: generates (or regenerates) the public, no-login
 * Buyer Action link — lets the buyer acknowledge their Order Confirmation
 * and upload their signed Buyer PO copy without logging into the client
 * portal. Same staff-initiated, flash-back-the-link pattern as
 * generatePiFormLink() above; see docs/schema.sql Section BG and
 * buyerActionController's docblock.
 */
async function generateBuyerActionLink(req, res) {
  const orderId = parseInt(req.params.id, 10);
  const order = await orderRepository.find(orderId);
  if (!order) {
    res.status(404).send('Order not found.');
    return;
  }

  const user = req.user;
  const rawToken = await orderRepository.generateBuyerActionToken(orderId);
  const returnAnchor = linkReturnAnchor(req, 'step-4b-buyer-po-link');
  // Owner request (3 Nov 2026): the OC confirmation link is made only by the Step 6b button.
  if (returnAnchor === 'step-6b-buyer-action-link') {
    await orderRepository.markOcLinkGenerated(orderId);
  }
  const link = `${env.get('APP_URL', '').replace(/\/+$/, '')}/buyer-action/${rawToken}`;

  // QA batch 3 MAIL-4: fall back to the client record's e-mail; MAIL-2: report what really happened.
  const clientEmail = await require('../services/emailDispatchService').clientEmailFor(order);
  let sent = false;
  if (clientEmail !== null) {
    // 90-item backlog #37: admin-editable (Admin > Settings > Email
    // Templates) — this exact original wording is the fallback.
    const rendered = await emailTemplateRepository.renderOrDefault(
      'buyer_action_link',
      { '{order_reference}': order.order_reference, '{buyer_action_link}': link },
      'NexaCrest — sign your purchase order and confirm your order',
      'Hello,\n\n'
        + 'For order {order_reference}, please use this link to:\n1. download your purchase order,\n2. upload the signed copy with your PO number,\n3. confirm your order when you receive our order confirmation.\n\n{buyer_action_link}\n\n'
        + 'This link works for 90 days.\n\n'
        + 'NexaCrest International Private Limited'
    );
    sent = await emailService.sendPlainText(clientEmail, rendered.subject, rendered.body, { kind: 'buyer_links', audience: 'buyer' });
  }

  await auditLogRepository.log(user.id, 'BUYER_ACTION_LINK_GENERATED', 'orders', orderId, null, null, null, 'Buyer Action link generated' + (sent ? ' and emailed to client' : (clientEmail !== null ? ' — the e-mail was not sent, hand this link over directly' : ' — no client email on file, hand this link over directly')));
  flash.set(req, 'success', await require('../services/emailDispatchService').linkMailOutcome('Buyer Action link', clientEmail, sent, link), link);
  // Owner request (2026-10-26): sent from Step 4b or 6b — return to that card (3 Nov: opened, link focused).
  res.redirect(linkReturnUrl(orderId, returnAnchor));
}

/**
 * Owner request (2026-10-27): the Payment Action Link — the client sends
 * their payment details (advance / freight / balance) there. Generated from
 * 5d, 9c or 11c like the Buyer Action Link from 4b; the same link also goes
 * out automatically inside the PI, Debit Note and CI emails.
 */
async function generatePaymentActionLink(req, res) {
  const orderId = parseInt(req.params.id, 10);
  const order = await orderRepository.find(orderId);
  if (!order) {
    res.status(404).send('Order not found.');
    return;
  }

  const user = req.user;
  const link = `${env.get('APP_URL', '').replace(/\/+$/, '')}/payment-action/${await orderRepository.generatePaymentActionToken(orderId)}`;
  const clientEmail = await require('../services/emailDispatchService').clientEmailFor(order);
  let sent = false;
  if (clientEmail !== null) {
    const rendered = await emailTemplateRepository.renderOrDefault(
      'payment_action_link',
      { '{order_reference}': order.order_reference, '{payment_action_link}': link },
      'NexaCrest — send us your payment details for order {order_reference}',
      'Hello,\n\n'
        + 'For order {order_reference}: once you have made the payment, please send us a screenshot of the payment and its details (bank reference number, amount and date) on this secure link. You do not need to sign in:\n{payment_action_link}\n\n'
        + 'Our team will check them against our bank statement and confirm. The same link works for every payment on this order.\n\n'
        + 'NexaCrest International Private Limited'
    );
    sent = await emailService.sendPlainText(clientEmail, rendered.subject, rendered.body, { kind: 'buyer_links', audience: 'buyer' });
  }

  await auditLogRepository.log(user.id, 'PAYMENT_ACTION_LINK_GENERATED', 'orders', orderId, null, null, null, 'Payment Action link generated' + (sent ? ' and emailed to client' : (clientEmail !== null ? ' — the e-mail was not sent, hand this link over directly' : ' — no client email on file, hand this link over directly')));
  flash.set(req, 'success', await require('../services/emailDispatchService').linkMailOutcome('Payment Action link', clientEmail, sent, link), link);
  res.redirect(linkReturnUrl(orderId, linkReturnAnchor(req, 'step-5d-payment-record')));
}

/**
 * Real gap this closes: no way existed to hand over (or archive)
 * everything on file for one order in a single action — every generated
 * document and every received/uploaded file (dispute evidence, buyer PO
 * copy, supplier PO acknowledgment, ...) had to be downloaded one at a
 * time. file_store.order_id is already set for both origins
 * (insertGenerated() and insertReceived()), so
 * fileStoreRepository.forOrderExcludingInternalCaDocs() (forOrder() minus
 * the internal-only CA Financial Annexure, see that method's docblock —
 * this route is gated only on manage_orders, far broader than the
 * ca_module_view that document's data needs everywhere else) is
 * everything the dossier needs — no separate joins through
 * documents/dispute_documents/orderBuyerPoDocuments/etc.
 */
async function downloadDossier(req, res) {
  const orderId = parseInt(req.params.id, 10);
  const order = await orderRepository.find(orderId);
  if (!order) {
    res.status(404).send('Order not found.');
    return;
  }

  // Owner decision D-214, phase 2: only the files whose money this person may see.
  const files = [];
  for (const f of await fileStoreRepository.forOrderExcludingInternalCaDocs(orderId)) {
    if (await moneyVisibility.canSeeFile(req.permissions, f.id)) {
      files.push(f);
    }
  }
  if (files.length === 0) {
    flash.set(req, 'error', 'No files are on record for this order yet.');
    res.redirect(`/orders/${orderId}`);
    return;
  }

  const zip = new JSZip();
  const usedNames = new Set();
  for (const file of files) {
    if (!fs.existsSync(file.server_path)) {
      continue; // skip a row whose file went missing rather than fail the whole dossier
    }
    const folder = String(file.file_origin).startsWith('GENERATED') ? 'Generated Documents' : 'Received Documents';
    let name = file.original_filename;
    const key = `${folder}/${name}`;
    if (usedNames.has(key)) {
      // Same filename twice in the same folder (e.g. two QT revisions both
      // named "QT ... Rev.0.pdf" before a numbering scheme changed) —
      // disambiguate with the file_store id rather than silently letting
      // one overwrite the other inside the ZIP.
      const dot = name.lastIndexOf('.');
      name = dot > 0 ? `${name.slice(0, dot)} (#${file.id})${name.slice(dot)}` : `${name} (#${file.id})`;
    }
    usedNames.add(key);
    zip.file(`${folder}/${name}`, fs.readFileSync(file.server_path));
  }

  const buffer = await zip.generateAsync({ type: 'nodebuffer' });
  const safeOrderRef = String(order.order_reference).replace(/[^A-Za-z0-9_-]+/g, '-');
  const downloadName = `NexaCrest Dossier - ${safeOrderRef}.zip`;

  res.setHeader('Content-Type', 'application/zip');
  res.setHeader('Content-Disposition', `attachment; filename="${downloadName}"`);
  res.setHeader('Content-Length', String(buffer.length));
  res.send(buffer);
}

/**
 * Owner decision 2026-10-30: corrects the date the buyer's PO was received
 * after Step 4d (it is Day 1 of an associate's 10 days), with a reason,
 * audit-logged. An incentive already fixed keeps its figures until it is
 * worked out again on the order's incentive card.
 */
async function correctBuyerPoReceivedDate(req, res) {
  const orderId = parseInt(req.params.id, 10);
  const order = await orderRepository.find(orderId);
  if (!order || String(order.buyers_po_ref || '') === '' || order.buyers_po_ref === 'NIL') {
    flash.set(req, 'error', "Confirm the buyer's PO received (Step 4d) first.");
    res.redirect(`/orders/${orderId}`);
    return;
  }
  const receivedOn = str(req.body.buyer_po_received_on);
  const orderDate = String(order.created_at || '').slice(0, 10);
  const m = /^(\d{4})-(\d{2})-(\d{2})$/.exec(receivedOn);
  const realDate = m && (() => {
    const d = new Date(Date.UTC(Number(m[1]), Number(m[2]) - 1, Number(m[3])));
    return d.getUTCFullYear() === Number(m[1]) && d.getUTCMonth() === Number(m[2]) - 1 && d.getUTCDate() === Number(m[3]);
  })();
  if (!realDate || receivedOn > todayIst() || receivedOn < orderDate) {
    flash.set(req, 'error', `Enter the date the buyer's PO was received: not in the future and not before the order was created (${orderDate}).`);
    res.redirect(`/orders/${orderId}`);
    return;
  }
  const reason = str(req.body.reason);
  const reasonError = reasonValidator.check(reason);
  if (reasonError !== null) {
    flash.set(req, 'error', reasonError);
    res.redirect(`/orders/${orderId}`);
    return;
  }
  const old = order.buyer_po_received_on ? String(order.buyer_po_received_on).slice(0, 10) : null;
  if (old === receivedOn) {
    flash.set(req, 'success', 'No change: that is already the date on file.');
    res.redirect(`/orders/${orderId}`);
    return;
  }
  await orderRepository.setBuyerPoReceivedOn(orderId, receivedOn);
  await auditLogRepository.log(req.user.id, 'BUYER_PO_RECEIVED_DATE_CORRECTED', 'orders', orderId, 'buyer_po_received_on', old, receivedOn, reason);
  const incentive = await require('../repositories/incentiveRepository').forOrder(orderId);
  flash.set(req, 'success', `Date the buyer's PO was received corrected to ${dates.short(receivedOn)}.`
    + (incentive && incentive.locked_at ? ' This order\'s incentive is already locked; unlock it (with a reason) on its incentive card for the new date to count.' : ''));
  res.redirect(`/orders/${orderId}`);
}

/** Stage 1->2 manual gate: buyer's signed PO received. */
async function recordBuyerPo(req, res) {
  const orderId = parseInt(req.params.id, 10);
  const user = req.user;
  if (!(await stageGateService.isUnlocked(orderId, 2))) {
    flash.set(req, 'error', 'Stage 2 has not been unlocked for this order yet — complete Stage 1 first.');
    res.redirect(`/orders/${orderId}`);
    return;
  }
  // Owner decision (2026-10-25): this stage completes only once its
  // document is approved (email off) / sent (email on).
  const stageDocsBlockedBy = await documentGenerationService.stageDocumentBlockedBy(orderId, 2);
  if (stageDocsBlockedBy.length) {
    flash.set(req, 'error', await documentGenerationService.stageDocumentBlockedMessage(stageDocsBlockedBy));
    res.redirect(`/orders/${orderId}`);
    return;
  }
  const ref = str(req.body.buyers_po_ref);
  if (ref === '') {
    flash.set(req, 'error', "Buyer's PO / reference number is required to confirm this gate.");
    res.redirect(`/orders/${orderId}`);
    return;
  }
  // Owner decision 2026-10-30: the day the PO arrived is the associate
  // agreement's Day 1, so it is recorded here (not the click date).
  const receivedOn = str(req.body.buyer_po_received_on);
  const orderDate = String((await orderRepository.find(orderId))?.created_at || '').slice(0, 10);
  const m = /^(\d{4})-(\d{2})-(\d{2})$/.exec(receivedOn);
  const realDate = m && (() => {
    const d = new Date(Date.UTC(Number(m[1]), Number(m[2]) - 1, Number(m[3])));
    return d.getUTCFullYear() === Number(m[1]) && d.getUTCMonth() === Number(m[2]) - 1 && d.getUTCDate() === Number(m[3]);
  })();
  if (!realDate || receivedOn > todayIst() || receivedOn < orderDate) {
    flash.set(req, 'error', `Enter the date the buyer's PO was received: not in the future and not before the order was created (${orderDate}).`);
    res.redirect(`/orders/${orderId}`);
    return;
  }
  if (await wetSignatureGuardService.buyerPoBlocked(orderId)) {
    flash.set(req, 'error', 'Wet-signature required: upload the buyer\'s signed PO copy ("Attach Buyer PO copy") before confirming this gate.');
    res.redirect(`/orders/${orderId}`);
    return;
  }
  await orderRepository.setBuyersPoRef(orderId, ref, receivedOn);
  await stageGateService.passAndUnlockNext(orderId, 2, user.id);
  flash.set(req, 'success', `Buyer PO recorded (${ref}, received ${dates.short(receivedOn)}). Stage 3 (PI / Production) unlocked.`);
  res.redirect(`/orders/${orderId}`);
}

/**
 * Real gap this closes: recordBuyerPo() above only ever captured a
 * reference number typed by staff — the buyer's actual signed PO was
 * never kept on file anywhere, unlike every other counterparty-evidence
 * flow in this app (amendment_signed_copy, dispute_document,
 * buyer_approval). A separate upload endpoint (not folded into the
 * gate-confirmation form) so attaching a copy is never blocked by, or
 * required for, passing the gate — and a second/corrected upload adds a
 * new file_store row rather than replacing one, giving real version
 * history for free (schema.sql SECTION S).
 */
async function uploadBuyerPoDocument(req, res) {
  const orderId = parseInt(req.params.id, 10);
  const order = await orderRepository.find(orderId);
  if (!order) {
    res.status(404).send('Order not found.');
    return;
  }

  try {
    const fileId = await fileUploadService.handleUpload(
      req,
      'document',
      'buyer_po_copy',
      orderStorage.forReceived(order, 'buyer_po'),
      null,
      orderId,
      req.user.id,
      null,
      'buyer',
      'Buyer PO copy'
    );
    const documentId = await orderBuyerPoDocumentRepository.attach(orderId, fileId);
    // External QA report N-08: this action never reached the audit log,
    // so it never notified anyone either.
    await auditLogRepository.log(req.user.id, 'ORDER_BUYER_PO_DOCUMENT_UPLOADED', 'order_buyer_po_documents', documentId, null, null, null);
    flash.set(req, 'success', 'Buyer PO copy attached.');
  } catch (e) {
    flash.setErrorFromException(req, e);
  }
  res.redirect(`/orders/${orderId}`);
}

/**
 * Batch 3 #13b — a free-form extra document attached to this order
 * that doesn't fit any fixed document type and isn't part of the
 * order progress chat (that's for back-and-forth discussion; this is
 * for a standalone file, e.g. a buyer-supplied certificate template).
 * Reuses file_store/fileUploadService rather than a new table — see
 * schema.sql Section AZ.
 */
async function uploadAdditionalDocument(req, res) {
  const orderId = parseInt(req.params.id, 10);
  const order = await orderRepository.find(orderId);
  if (!order) {
    res.status(404).send('Order not found.');
    return;
  }

  const title = String(req.body.title || '').trim();
  if (title === '') {
    flash.set(req, 'error', 'A title is required for the document.');
    res.redirect(`/orders/${orderId}`);
    return;
  }
  const notes = String(req.body.notes || '').trim() || null;

  try {
    const fileId = await fileUploadService.handleUpload(
      req,
      'document',
      'order_additional_document',
      orderStorage.folder(order, 'additional_documents'),
      null,
      orderId,
      req.user.id,
      null,
      String(req.body.received_from || '').trim() || null,
      title
    );
    await fileStoreRepository.markAsAdditionalDocument(fileId, notes);
    await auditLogRepository.log(req.user.id, 'ORDER_ADDITIONAL_DOCUMENT_ADDED', 'file_store', fileId, 'document_type_label', null, title);
    flash.set(req, 'success', `"${title}" attached to this order.`);
  } catch (e) {
    flash.setErrorFromException(req, e);
  }
  res.redirect(`/orders/${orderId}`);
}

/**
 * Soft delete only — the row is deactivated, the file on disk is never
 * touched.
 *
 * External QA report L-18: "deleteAdditionalDocument (order + client)
 * still takes no reason; no 'show removed' view." Now requires a reason
 * (reasonValidator.MIN_LENGTH, same standing instruction as every other
 * reason field in this app), logged on the audit entry — see
 * showRemovedAdditionalDocuments() for the "show removed" half.
 */
async function deleteAdditionalDocument(req, res) {
  const orderId = parseInt(req.params.id, 10);
  const fileId = parseInt(req.params.fileId, 10);
  const file = await fileStoreRepository.find(fileId);
  if (!file || file.order_id !== orderId || !file.is_additional_document) {
    flash.set(req, 'error', 'Document not found.');
    res.redirect(`/orders/${orderId}`);
    return;
  }

  const reason = str(req.body.reason);
  const reasonError = reasonValidator.check(reason);
  if (reasonError) {
    flash.set(req, 'error', reasonError);
    res.redirect(`/orders/${orderId}`);
    return;
  }

  await fileStoreRepository.deactivate(fileId);
  await auditLogRepository.log(req.user.id, 'ORDER_ADDITIONAL_DOCUMENT_REMOVED', 'file_store', fileId, 'document_type_label', file.document_type_label, null, reason);
  flash.set(req, 'success', `"${file.document_type_label}" removed. The file itself is never deleted from disk.`);
  res.redirect(`/orders/${orderId}`);
}

/** External QA report L-18: "no screen to see removed files" — a read-only list of this order's deactivated additional documents, newest first. */
async function showRemovedAdditionalDocuments(req, res) {
  const orderId = parseInt(req.params.id, 10);
  const order = await orderRepository.find(orderId);
  if (!order) {
    res.status(404).send('Order not found.');
    return;
  }
  res.renderView('orders/removed_additional_documents', {
    order,
    removedDocuments: await fileStoreRepository.removedAdditionalDocumentsForOrder(orderId),
  });
}

/** D-244: the rupees the bank credited and the rate worked out from them (or the typed rate, as an estimate). */
async function remittanceStatement(orderId, amount, rate, inr = null) {
  const order = await orderRepository.find(orderId);
  return remittanceInr.statement((order && order.currency_code) || '', amount, inr, rate);
}

async function recordAdvancePayment(req, res) {
  const orderId = parseInt(req.params.id, 10);
  const amount = parseFloat(req.body.advance_amount || 0);
  const receivedAt = str(req.body.advance_received_at) || todayYmd();
  if (((await orderPaymentStatusRepository.find(orderId)) || {}).advance_cleared_at) {
    flash.set(req, 'error', partPaymentService.clearedMessage('advance'));
    res.redirect(`/orders/${orderId}`);
    return;
  }
  if (!(amount > 0)) {
    flash.set(req, 'error', 'Enter the advance amount actually received.');
    res.redirect(`/orders/${orderId}`);
    return;
  }
  // Owner decision D-244 (4 Nov 2026): the INR the bank credited is entered and the rate is worked
  // out from it; the bank's rate on the advice, when given, checks it (₹1 tolerance).
  const inr = remittanceInr.fromPost(req.body, 'advance_', amount, ((await orderRepository.find(orderId)) || {}).currency_code || '');
  if (inr.error) {
    flash.set(req, 'error', inr.error);
    res.redirect(`/orders/${orderId}`);
    return;
  }
  const rate = Number(inr.rate);
  const bankRef = str(req.body.advance_bank_reference);
  const boundsError = fieldValidator.moneyAmount(amount, 'The advance amount') || fieldValidator.exchangeRate(rate) || fieldValidator.bankReference(bankRef);
  if (boundsError) {
    flash.set(req, 'error', boundsError);
    res.redirect(`/orders/${orderId}`);
    return;
  }

  // Owner report (2026-10-27, blocker): a mistyped advance flowed straight
  // into the Order Confirmation. An advance can never exceed the whole
  // order, and an amount that differs from the advance due must be
  // confirmed on purpose.
  const orderForAdvance = await orderRepository.find(orderId);
  const fobTotal = parseFloat(await orderProductRepository.totalFobValue(orderId)) || 0;
  const advancePctNum = parseFloat((orderForAdvance && orderForAdvance.advance_pct) || 0);
  const advanceDue = require('../helpers/money').phpRound(fobTotal * advancePctNum / 100, 2); // HNT-009: PHP round(), as the PI
  const currency = (orderForAdvance && orderForAdvance.currency_code) || '';
  const money = (n) => Number(n).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
  const advanceSoFar = await partPaymentService.receivedTotal(orderId, 'advance');
  if (fobTotal > 0 && advanceSoFar + amount > fobTotal + 0.005) {
    flash.set(req, 'error', `${currency} ${money(amount)} is more than the whole order value (${currency} ${money(fobTotal)}). Check the amount the bank received.`);
    res.redirect(`/orders/${orderId}`);
    return;
  }
  if (await partPaymentService.receiptExists(orderId, 'advance', amount, receivedAt, rate, inr.inr, bankRef)) {
    flash.set(req, 'warning', 'Advance remittance already recorded with these details — nothing changed.');
    res.redirect(`/orders/${orderId}`);
    return;
  }
  // Owner 2 Nov 2026 ("18 yes"): an amount that differs from what is still due says why —
  // bank charges deducted, the buyer paid less, or the buyer paid more.
  const diffEval = await remittanceDifference.evaluatePosted(req.body, 'Advance', currency, advanceDue, advanceSoFar, amount);
  if (diffEval.error) {
    flash.set(req, 'error', diffEval.error);
    res.redirect(`/orders/${orderId}`);
    return;
  }
  // QA Round 6, R6-N22: saved together or not at all.
  // QA Round 6, R6-N17: a second click with the same details records and logs nothing more.
  const advanceReceiptId = await orderPaymentStatusRepository.recordLegReceivedWithRate(orderId, 'advance', amount, receivedAt, rate, req.user ? req.user.id : null, bankRef, diffEval.reason, diffEval.charges, inr);
  if (!advanceReceiptId) {
    flash.set(req, 'warning', 'Advance remittance already recorded with these details — nothing changed.');
    res.redirect(`/orders/${orderId}`);
    return;
  }
  await remittanceDifference.afterReceipt(orderId, 'advance', null, Number(advanceReceiptId), diffEval, amount, rate, receivedAt, bankRef, req.user ? req.user.id : null);
  await auditLogRepository.log(req.user ? req.user.id : null, 'CA_EXCHANGE_RATE_RECORDED', 'order_payment_status', orderId, 'advance_exchange_rate', null, String(rate));
  // External QA report L-23: advance payment recording was never audit-logged.
  await auditLogRepository.log(req.user ? req.user.id : null, 'ADVANCE_PAYMENT_RECORDED', 'order_payment_status', orderId, 'advance_amount', null, String(amount));

  // docs/schema.sql Section AC — fallback lock trigger. The PI-details
  // form (client's own consent) is the primary trigger; if a client never
  // completes that, real money moving is the latest point client data can
  // still be safely editable. A no-op if the PI-details consent already
  // locked this client first.
  {
    const order = await orderRepository.find(orderId);
    if (order) {
      await clientRepository.lockData(order.client_id, 'Auto-locked: advance remittance recorded before client PI-details consent');
    }
  }

  flash.set(req, 'success', `${`${await remittanceStatement(orderId, amount, rate, inr)} ${remittanceDifference.outcome('advance', 'Advance', currency, diffEval, amount, rate)}`.trim()} ${'Advance remittance recorded. Mark it cleared once your bank confirms receipt.'}`);
  res.redirect(`/orders/${orderId}`);
}

/**
 * Acknowledges a client's self-reported payment (docs/schema.sql Section
 * AD) as seen — purely a bookkeeping marker for staff, never a substitute
 * for actually verifying the bank statement and recording the payment via
 * recordAdvancePayment()/recordBalancePayment()/recordFreightPayment() as
 * before.
 */
async function markPaymentReportReviewed(req, res) {
  const orderId = parseInt(req.params.id, 10);
  const reportId = parseInt(req.params.reportId, 10) || 0;
  const report = await clientPaymentReportRepository.find(reportId);
  if (!report || report.order_id !== orderId) {
    flash.set(req, 'error', 'Payment report not found.');
    res.redirect(`/orders/${orderId}`);
    return;
  }
  const user = req.user;
  await clientPaymentReportRepository.markReviewed(reportId, user.id);
  // External QA report N-08: this action never reached the audit log,
  // so it never notified anyone either.
  await auditLogRepository.log(user.id, 'CLIENT_PAYMENT_REPORT_REVIEWED', 'client_payment_reports', reportId, null, null, null);
  flash.set(req, 'success', 'Payment report marked reviewed.');
  res.redirect(`/orders/${orderId}`);
}

/** Stage 2->3 gate: advance payment marked cleared in NexaCrest's bank account. */
async function clearAdvancePayment(req, res) {
  const orderId = parseInt(req.params.id, 10);
  const user = req.user;
  if (!(await stageGateService.isUnlocked(orderId, 3))) {
    flash.set(req, 'error', 'Stage 3 has not been unlocked for this order yet — complete Stage 2 first.');
    res.redirect(`/orders/${orderId}`);
    return;
  }
  // Owner decision (2026-10-25): this stage completes only once its
  // document is approved (email off) / sent (email on).
  const stageDocsBlockedBy = await documentGenerationService.stageDocumentBlockedBy(orderId, 3);
  if (stageDocsBlockedBy.length) {
    flash.set(req, 'error', await documentGenerationService.stageDocumentBlockedMessage(stageDocsBlockedBy));
    res.redirect(`/orders/${orderId}`);
    return;
  }
  // QA-5 (GATE-05/GATE-10): the stage-unlock check above only proves Stage
  // 2 was passed — it says nothing about whether an advance amount was
  // ever actually recorded via recordAdvancePayment(), and doesn't catch
  // a nonexistent order id either (which used to reach order.balance_pct
  // below and throw a TypeError / 500). Without the amount check, clearing
  // a never-recorded (NULL) advance would still unlock Stage 4 and
  // provision client portal access with zero money having been received.
  const existingPayment = await orderPaymentStatusRepository.find(orderId);
  if (!existingPayment || existingPayment.advance_amount === null) {
    flash.set(req, 'error', 'Record the advance remittance before marking it cleared.');
    res.redirect(`/orders/${orderId}`);
    return;
  }
  // Gap list G-5 (owner, 1 Nov 2026): not cleared while money is still owed, unless a manager approves it with a reason.
  const partCheck = await partPaymentService.clearCheck(orderId, 'advance', null, !!(req.permissions && req.permissions.approve_short_payment), (req.body || {}).short_reason, req.user.id, (req.body || {}).short_kind);
  if (partCheck.error) {
    flash.set(req, 'error', partCheck.error);
    res.redirect(`/orders/${orderId}`);
    return;
  }
  const clearedAt = str(req.body.advance_cleared_at) || todayYmd();

  const fobTotal = await orderProductRepository.totalFobValue(orderId);
  const order = await orderRepository.find(orderId);
  // D-215 (5a, owner confirmed twice): the balance leg leaves out the order's payment milestones.
  const balanceAmount = orderPaymentStatusRepository.balanceDue(fobTotal, order.advance_pct, existingPayment, await require('../repositories/paymentMilestoneRepository').balanceDeduction(orderId, fobTotal, true)); // QA batch 4, ORD-09
  // Gap list G-2 (owner, 1 Nov 2026): before shipment, the balance is due on shipment readiness (no fixed date);
  // against the BL, it gets its due date only when the scanned BL is sent to the buyer (recordScannedBlSent()).
  const balanceDueDate = null;

  await orderPaymentStatusRepository.markAdvanceCleared(orderId, clearedAt, user.id);
  const shortNote = partCheck.short ? ` ${await partPaymentService.recordShortfall(orderId, 'advance', null, partCheck.short, user)}` : '';
  await require('../services/associatePayoutService').afterPaymentChange(orderId, user.id); // D-264: fixed by itself once the buyer has paid in full
  await orderPaymentStatusRepository.setBalanceAmount(orderId, balanceAmount, balanceDueDate);
  // External QA report L-23: advance payment clearing was never audit-logged.
  await auditLogRepository.log(user.id, 'ADVANCE_PAYMENT_CLEARED', 'order_payment_status', orderId, 'advance_cleared_at', null, clearedAt);
  await stageGateService.passAndUnlockNext(orderId, 3, user.id);

  // Client portal access is provisioned here, and only here — see
  // clientPortalService's docblock. No-op if this client already has a
  // login from an earlier order.
  const provisionOut = {}; // D-280: the invite link, shown to copy
  const provisionStatus = await clientPortalService.provisionIfNeeded(order.client_id, orderId, provisionOut);

  const baseMessage = `Advance payment cleared. Stage 4 unlocked — you can now generate the Order Confirmation.${shortNote}`;
  if (provisionStatus === 'provisioned') {
    flash.set(req, 'success', baseMessage + clientPortalService.inviteOutcome(provisionOut.invite), provisionOut.invite ? provisionOut.invite.link : null); // D-280
  } else if (provisionStatus === 'no_email_on_file') {
    flash.set(req, 'warning', `${baseMessage} WARNING: this client has no email on file, so portal login could NOT be provisioned — add an email to their record and provision access manually, otherwise they will never be able to log in.`);
  } else {
    flash.set(req, 'success', `${baseMessage} The client already has portal access from an earlier order.`);
  }
  res.redirect(`/orders/${orderId}`);
}

/**
 * Step 5 LC leg (order.payment_method = 'LC'): records the LC that
 * replaces the cash advance entirely — issuing bank, LC number, LC
 * amount, charges billed to the client, and (optionally) the final LC
 * document. This leg's equivalent of recordAdvancePayment() — purely
 * an informational entry, no stage gate of its own; confirmLcUsable()
 * below is the real gate.
 */
async function recordLcDetails(req, res) {
  const orderId = parseInt(req.params.id, 10);
  const order = await orderRepository.find(orderId);
  if (!order) {
    res.status(404).send('Order not found.');
    return;
  }
  const user = req.user;
  // QA batch 2 (ORD-10): the LC route exists only on an LC order — never a side door past the cash advance.
  if (order.payment_method !== 'LC') {
    flash.set(req, 'error', 'This order is not paid by Letter of Credit.');
    res.redirect(`/orders/${orderId}`);
    return;
  }

  const lcAmount = parseFloat(req.body.lc_amount || 0);
  if (!(lcAmount > 0)) {
    flash.set(req, 'error', 'Enter the LC amount.');
    res.redirect(`/orders/${orderId}`);
    return;
  }
  const lcChargesRaw = str(req.body.lc_charges_amount);
  if (lcChargesRaw !== '' && (Number.isNaN(parseFloat(lcChargesRaw)) || parseFloat(lcChargesRaw) < 0)) {
    flash.set(req, 'error', 'Enter a valid LC charges amount (or leave it blank).');
    res.redirect(`/orders/${orderId}`);
    return;
  }
  const lcNumber = str(req.body.lc_number) || null;
  const lcBankName = str(req.body.lc_bank_name) || null;
  const lcCharges = lcChargesRaw !== '' ? parseFloat(lcChargesRaw) : null;

  const existing = await orderLcDetailRepository.find(orderId);
  let lcFileId = existing ? existing.lc_file_id : null;
  if (req.file && req.file.buffer) {
    try {
      lcFileId = await fileUploadService.handleUpload(
        req,
        'lc_file',
        'order_lc_copy',
        orderStorage.folder(order, 'lc'),
        null,
        orderId,
        user.id,
        null,
        null,
        'Letter of Credit'
      );
    } catch (e) {
      flash.set(req, 'error', `LC details were not saved — the LC file upload failed: ${flash.describeException(e, 'upload failed — check the server error log.')}`);
      res.redirect(`/orders/${orderId}`);
      return;
    }
  }

  await orderLcDetailRepository.recordLegDetails(orderId, lcNumber, lcBankName, lcAmount, lcCharges, lcFileId, user.id);
  await auditLogRepository.log(user.id, 'LC_DETAILS_RECORDED', 'order_lc_details', orderId, 'lc_amount', null, String(lcAmount));

  // Same real-money-moving trigger as recordAdvancePayment() — see
  // docs/schema.sql Section AC.
  await clientRepository.lockData(order.client_id, 'Auto-locked: LC details recorded before client PI-details consent');

  flash.set(req, 'success', 'LC details recorded. Confirm it usable once the advising bank confirms.');
  res.redirect(`/orders/${orderId}`);
}

/**
 * Gap list G-4 (owner, 1 Nov 2026): the Letter of Credit's dates — issue,
 * expiry, last shipment and the deadline to present the documents. The bank
 * can refuse to pay if one is missed, so each is reminded 7 days before
 * (jobs/checkAlerts.js).
 */
async function saveLcDates(req, res) {
  const orderId = parseInt(req.params.id, 10);
  const order = await orderRepository.find(orderId);
  if (!order) {
    res.status(404).send('Order not found.');
    return;
  }
  const back = `/orders/${orderId}#step-5-lc-bank-loan`;
  if (order.payment_method !== 'LC') {
    flash.set(req, 'error', 'This order is not paid by Letter of Credit.');
    res.redirect(back);
    return;
  }
  const isDate = (v) => {
    const m = /^(\d{4})-(\d{2})-(\d{2})$/.exec(v);
    if (!m) return false;
    const d = new Date(Date.UTC(+m[1], +m[2] - 1, +m[3]));
    return d.getUTCFullYear() === +m[1] && d.getUTCMonth() === +m[2] - 1 && d.getUTCDate() === +m[3];
  };
  const fields = ['lc_issue_date', 'lc_expiry_date', 'lc_last_shipment_date', 'lc_presentation_deadline'];
  const dts = {};
  for (const f of fields) {
    const v = str(req.body[f]);
    if (v !== '' && !isDate(v)) {
      flash.set(req, 'error', 'Enter each LC date as a date, or leave it empty.');
      res.redirect(back);
      return;
    }
    dts[f] = v !== '' ? v : null;
  }
  let error = null;
  if (dts.lc_issue_date !== null && dts.lc_issue_date > todayYmd()) {
    error = 'The LC issue date cannot be in the future.';
  } else if (dts.lc_expiry_date !== null && dts.lc_last_shipment_date !== null && dts.lc_last_shipment_date > dts.lc_expiry_date) {
    error = 'The last shipment date cannot be after the LC expiry date.';
  } else if (dts.lc_expiry_date !== null && dts.lc_presentation_deadline !== null && dts.lc_presentation_deadline > dts.lc_expiry_date) {
    error = 'The deadline to present documents cannot be after the LC expiry date.';
  } else if (dts.lc_issue_date !== null && [dts.lc_expiry_date, dts.lc_last_shipment_date, dts.lc_presentation_deadline].some((d) => d !== null && d <= dts.lc_issue_date)) {
    error = `The expiry, last shipment and presentation dates must be after the LC issue date (${dates.short(dts.lc_issue_date)}).`;
  }
  if (error !== null) {
    flash.set(req, 'error', error);
    res.redirect(back);
    return;
  }
  const before = (await orderLcDetailRepository.find(orderId)) || {};
  await orderLcDetailRepository.saveDates(orderId, dts.lc_issue_date, dts.lc_expiry_date, dts.lc_last_shipment_date, dts.lc_presentation_deadline, req.user.id);
  for (const f of fields) {
    const old = before[f] ? String(before[f]).slice(0, 10) : null;
    if (old !== dts[f]) {
      await auditLogRepository.log(req.user.id, 'LC_DATE_SAVED', 'order_lc_details', orderId, f, old, dts[f]);
    }
  }
  flash.set(req, 'success', 'LC dates saved. Reminders go out 7 days before the last shipment date, the deadline to present documents and the expiry.');
  res.redirect(back);
}

/** Gap list G-4 (owner, 1 Nov 2026): an amendment to the order's Letter of Credit, with an optional copy. */
async function addLcAmendment(req, res) {
  const orderId = parseInt(req.params.id, 10);
  const order = await orderRepository.find(orderId);
  if (!order) {
    res.status(404).send('Order not found.');
    return;
  }
  const back = `/orders/${orderId}#step-5-lc-bank-loan`;
  const date = str(req.body.amended_on);
  const reference = str(req.body.reference);
  const change = str(req.body.change_text);
  const m = /^(\d{4})-(\d{2})-(\d{2})$/.exec(date);
  const validDate = m && (() => { const d = new Date(Date.UTC(+m[1], +m[2] - 1, +m[3])); return d.getUTCFullYear() === +m[1] && d.getUTCMonth() === +m[2] - 1 && d.getUTCDate() === +m[3]; })();
  let error = null;
  if (order.payment_method !== 'LC') {
    error = 'This order is not paid by Letter of Credit.';
  } else if (!validDate || date > todayYmd()) {
    error = 'Enter the date of the amendment (today or earlier).';
  } else if (reference === '' || [...reference].length > 100) {
    error = 'Enter the amendment number or reference (up to 100 characters).';
  } else if ([...change].length < 5 || [...change].length > 500) {
    error = 'Say what the amendment changed (5 to 500 characters).';
  }
  if (error !== null) {
    flash.set(req, 'error', error);
    res.redirect(back);
    return;
  }
  let fileId = null;
  if (req.file && req.file.buffer) {
    try {
      fileId = await fileUploadService.handleUpload(req, 'amendment_file', 'order_lc_amendment', orderStorage.folder(order, 'lc'), null, orderId, req.user.id, null, null, `LC amendment ${reference}`);
    } catch (e) {
      flash.set(req, 'error', `The amendment was not saved — the copy could not be uploaded: ${flash.describeException(e, 'upload failed — check the server error log.')}`);
      res.redirect(back);
      return;
    }
  }
  const id = await require('../repositories/orderLcAmendmentRepository').add(orderId, date, reference, change, fileId, req.user.id);
  await auditLogRepository.log(req.user.id, 'LC_AMENDMENT_RECORDED', 'order_lc_amendments', id, 'reference', null, reference, change);
  flash.set(req, 'success', `LC amendment ${reference} recorded. If it changed a date, update the LC dates too.`);
  res.redirect(back);
}

/**
 * Step 5 LC leg's equivalent of clearAdvancePayment() — the real Stage
 * 2->3 gate when this order's payment_method is LC. Mirrors
 * clearAdvancePayment() exactly (same stage check, same balance
 * computation, same client-portal provisioning), just reading the LC
 * leg's own confirmation instead of the cash advance's.
 */
async function confirmLcUsable(req, res) {
  const orderId = parseInt(req.params.id, 10);
  const user = req.user;
  // QA batch 2 (ORD-10): the LC route exists only on an LC order — never a side door past the cash advance.
  const lcOrder = await orderRepository.find(orderId);
  if (!lcOrder || lcOrder.payment_method !== 'LC') {
    flash.set(req, 'error', 'This order is not paid by Letter of Credit.');
    res.redirect(`/orders/${orderId}`);
    return;
  }
  if (!(await stageGateService.isUnlocked(orderId, 3))) {
    flash.set(req, 'error', 'Stage 3 has not been unlocked for this order yet — complete Stage 2 first.');
    res.redirect(`/orders/${orderId}`);
    return;
  }
  // Owner decision (2026-10-25): this stage completes only once its
  // document is approved (email off) / sent (email on).
  const stageDocsBlockedBy = await documentGenerationService.stageDocumentBlockedBy(orderId, 3);
  if (stageDocsBlockedBy.length) {
    flash.set(req, 'error', await documentGenerationService.stageDocumentBlockedMessage(stageDocsBlockedBy));
    res.redirect(`/orders/${orderId}`);
    return;
  }
  const existingLc = await orderLcDetailRepository.find(orderId);
  if (!existingLc || existingLc.lc_amount === null) {
    flash.set(req, 'error', 'Record the LC details before confirming it usable.');
    res.redirect(`/orders/${orderId}`);
    return;
  }

  const fobTotal = await orderProductRepository.totalFobValue(orderId);
  const order = await orderRepository.find(orderId);
  const balanceAmount = round2(fobTotal * parseFloat(order.balance_pct) / 100); // HNT-L01: PHP round()
  // Gap list G-2 (owner, 1 Nov 2026): an LC balance gets its due date when the scanned BL is sent to the buyer.
  const balanceDueDate = null;

  await orderLcDetailRepository.confirmUsable(orderId, user.id);
  await orderPaymentStatusRepository.setBalanceAmount(orderId, balanceAmount, balanceDueDate);
  await auditLogRepository.log(user.id, 'LC_CONFIRMED_USABLE', 'order_lc_details', orderId, 'lc_confirmed_at', null, require('../helpers/dbDateTime').formatForDb(new Date()) /* QA batch 4, PAR-1: IST, as PHP date() */);
  await stageGateService.passAndUnlockNext(orderId, 3, user.id);

  const provisionOut = {}; // D-280: the invite link, shown to copy
  const provisionStatus = await clientPortalService.provisionIfNeeded(order.client_id, orderId, provisionOut);

  const baseMessage = 'LC confirmed usable. Stage 4 unlocked — you can now generate the Order Confirmation.';
  if (provisionStatus === 'provisioned') {
    flash.set(req, 'success', baseMessage + clientPortalService.inviteOutcome(provisionOut.invite), provisionOut.invite ? provisionOut.invite.link : null); // D-280
  } else if (provisionStatus === 'no_email_on_file') {
    flash.set(req, 'warning', `${baseMessage} WARNING: this client has no email on file, so portal login could NOT be provisioned — add an email to their record and provision access manually, otherwise they will never be able to log in.`);
  } else {
    flash.set(req, 'success', `${baseMessage} The client already has portal access from an earlier order.`);
  }
  res.redirect(`/orders/${orderId}`);
}

async function updateProductionStatus(req, res) {
  const orderId = parseInt(req.params.id, 10);
  const user = req.user;
  const before = await orderRepository.find(orderId);
  // QA Round 6, R6-N06: a missing order is "not found", not a crash.
  if (!before) {
    res.status(404).send('Order not found.');
    return;
  }
  // QA Round 5, R5-01: on a locked (fully settled) order this is a
  // locked-order edit like any other — "Override locked data", a reason,
  // and an ORDER_EDITED_WHILE_LOCKED audit row.
  if (before.is_locked && !(await orderEditGuard.allow(req, null, true, str(req.body.reason).trim(), 'orders', orderId, 'production_status'))) {
    res.redirect(`/orders/${orderId}#step-production`);
    return;
  }
  const text = str(req.body.production_status_text);
  if (text !== '' && text !== (before.production_status_text || '')) {
    await orderRepository.setProductionStatus(orderId, text);
    await auditLogRepository.log(user.id, 'PRODUCTION_STATUS_UPDATED', 'orders', orderId, 'production_status_text', before.production_status_text || null, text);
  }

  const shipmentTextInput = str(req.body.est_shipment_date_text);
  const shipmentDateInput = str(req.body.est_shipment_date);
  const resolvedDate = shipmentDateInput !== '' && /^\d{4}-\d{2}-\d{2}$/.test(shipmentDateInput)
    ? shipmentDateInput
    : (before.est_shipment_date || null);
  const resolvedText = shipmentTextInput !== '' ? shipmentTextInput : (before.est_shipment_date_text || '');
  const textChanged = resolvedText !== '' && resolvedText !== (before.est_shipment_date_text || '');
  const dateChanged = (resolvedDate || null) !== (before.est_shipment_date || null);
  if (textChanged || dateChanged) {
    await orderRepository.setEstShipmentDate(orderId, resolvedText, resolvedDate);
    await auditLogRepository.log(user.id, 'EST_SHIPMENT_DATE_UPDATED', 'orders', orderId, 'est_shipment_date_text', before.est_shipment_date_text || null, resolvedText);

    // Export process step 8: "client gets notified - he can able to see
    // this in his portal" — reuses the existing order-comment-to-client
    // channel (orderCommentService.postAsStaff()), which already shows
    // in the client's portal thread AND emails them when an address is
    // on file, rather than building a second, parallel notification
    // mechanism for this one field.
    const dateDisplay = resolvedDate
      ? new Date(resolvedDate + 'T00:00:00').toLocaleDateString('en-GB', { day: '2-digit', month: 'short', year: 'numeric' })
      : resolvedText;
    try {
      await orderCommentService.postAsStaff(orderId, user.id, `The estimated shipment date for your order has been updated to: ${dateDisplay}.`, []);
    } catch (e) {
      // Never block the actual production/shipment-date update over a notification failure.
    }
  }

  flash.set(req, 'success', 'Production status updated.');
  res.redirect(`/orders/${orderId}`);
}

/** Stage 4->5 gate: buyer acknowledges the Order Confirmation. */
/**
 * Stage 4->5 gate: staff records a buyer's Order Confirmation
 * acknowledgment that arrived by reply-to-the-email rather than through
 * the client portal button (docs/schema.sql Section AE). Replaces the
 * old staff-only "Confirm Buyer Acknowledged Order" button, which never
 * required any evidence the buyer had actually agreed to anything — a
 * mandatory note (the reply itself, quoted, is normal practice here) is
 * this feature's substitute for that missing evidence.
 */
/**
 * Gap list G-6 (owner, 1 Nov 2026): with e-mail sending off, staff send the
 * Order Confirmation themselves — the buyer's 48 hours start when staff mark
 * it as sent, not when it is approved.
 */
async function markOcSentToBuyer(req, res) {
  const orderId = parseInt(req.params.id, 10);
  const user = req.user;
  if (!(await stageGateService.isUnlocked(orderId, 4))) {
    flash.set(req, 'error', 'Stage 4 has not been unlocked for this order yet — complete Stage 3 first.');
    res.redirect(`/orders/${orderId}`);
    return;
  }
  const emailDispatchService = require('../services/emailDispatchService');
  if (await emailDispatchService.mailSendingEnabled()) {
    flash.set(req, 'error', 'Document e-mails to the buyer are on: the buyer\'s 48 hours start when the Order Confirmation is e-mailed.');
    res.redirect(`/orders/${orderId}`);
    return;
  }
  const stageDocsBlockedBy = await documentGenerationService.stageDocumentBlockedBy(orderId, 4);
  if (stageDocsBlockedBy.length) {
    flash.set(req, 'error', await documentGenerationService.stageDocumentBlockedMessage(stageDocsBlockedBy));
    res.redirect(`/orders/${orderId}`);
    return;
  }
  const oc = await documentRepository.findLatestForOrderAndTypeCode(orderId, 'OC');
  let ack = await orderOcAcknowledgmentRepository.find(orderId);
  if (!oc) {
    flash.set(req, 'error', 'Generate the Order Confirmation for this order first.');
  } else if (ack && ack.acknowledged_at !== null) {
    flash.set(req, 'error', 'This order\'s Order Confirmation has already been acknowledged.');
  } else if (ack && Number(ack.document_id) === Number(oc.id)) {
    flash.set(req, 'error', 'This Order Confirmation is already marked as sent to the buyer.');
  } else {
    await emailDispatchService.startOcAcknowledgmentClock((await documentRepository.find(oc.id)) || oc);
    ack = await orderOcAcknowledgmentRepository.find(orderId);
    await auditLogRepository.log(user.id, 'OC_MARKED_SENT_TO_BUYER', 'orders', orderId, 'oc_sent_at', null, String(ack.sent_at));
    flash.set(req, 'success', `Order Confirmation marked as sent to the buyer. If the buyer does not respond by ${dates.human(String(ack.due_at))}, it auto-confirms and Step 7 (Supplier PO) unlocks.`);
  }
  res.redirect(`/orders/${orderId}`);
}

async function recordOcAcknowledgment(req, res) {
  const orderId = parseInt(req.params.id, 10);
  if (!(await stageGateService.isUnlocked(orderId, 4))) {
    flash.set(req, 'error', 'Stage 4 has not been unlocked for this order yet — complete Stage 3 first.');
    res.redirect(`/orders/${orderId}`);
    return;
  }
  // Owner decision (2026-10-25): this stage completes only once its
  // document is approved (email off) / sent (email on).
  const stageDocsBlockedBy = await documentGenerationService.stageDocumentBlockedBy(orderId, 4);
  if (stageDocsBlockedBy.length) {
    flash.set(req, 'error', await documentGenerationService.stageDocumentBlockedMessage(stageDocsBlockedBy));
    res.redirect(`/orders/${orderId}`);
    return;
  }

  // docs/schema.sql Section AU: off by default (today's behaviour) —
  // manage_orders alone, already required to reach this route, is enough.
  // When an admin turns this on, a second, narrower permission is also
  // required, so the override can be restricted to specific roles without
  // touching code.
  if ((await companySettingsRepository.get('oc_ack_override_restricted')) === '1') {
    if (!(req.permissions && req.permissions.override_buyer_acknowledgment)) {
      flash.set(req, 'error', 'Recording a buyer acknowledgment manually has been restricted — you do not hold the required permission.');
      res.redirect(`/orders/${orderId}`);
      return;
    }
  }

  const ack = await orderOcAcknowledgmentRepository.find(orderId);
  if (ack && ack.acknowledged_at !== null) {
    flash.set(req, 'error', "This order's Order Confirmation has already been acknowledged.");
    res.redirect(`/orders/${orderId}`);
    return;
  }
  if (!ack) {
    // No OC send has ever completed for this order (e.g. mail sending is
    // misconfigured, or a send is still stuck awaiting Level-2 approval) —
    // there is nothing yet for recordSent() to have created. The OC must
    // at least have been generated so there's a real document to point
    // this record at.
    const ocDoc = await documentRepository.findLatestForOrderAndTypeCode(orderId, 'OC');
    if (!ocDoc) {
      flash.set(req, 'error', 'Generate the Order Confirmation for this order first.');
      res.redirect(`/orders/${orderId}`);
      return;
    }
    await orderOcAcknowledgmentRepository.ensureRowExists(orderId, ocDoc.id);
  }

  const note = String(req.body.acknowledged_note || '').trim();
  const reasonError = reasonValidator.check(note);
  if (reasonError) {
    flash.set(req, 'error', `Describe the evidence (e.g. quote the buyer's email reply): ${reasonError}`);
    res.redirect(`/orders/${orderId}`);
    return;
  }

  const user = req.user;
  if (!(await orderOcAcknowledgmentRepository.markAcknowledged(orderId, 'staff_recorded_email', note, user.id))) {
    // QA-5 EML-06: lost the race to another acknowledgment path (client
    // portal, or the 48h auto-confirm job) between this action's own
    // pre-check above and this write.
    flash.set(req, 'error', 'This order was already acknowledged by another path a moment ago.');
    res.redirect(`/orders/${orderId}`);
    return;
  }
  await stageGateService.passAndUnlockNext(orderId, 4, user.id);
  await auditLogRepository.log(user.id, 'OC_ACKNOWLEDGED_VIA_EMAIL', 'orders', orderId, null, null, null, note);
  flash.set(req, 'success', 'Buyer acknowledgement recorded. Stage 5 (Supplier PO) unlocked.');
  res.redirect(`/orders/${orderId}`);
}

/**
 * Step 16 (Order Feedback) for a non-technical client who tells their
 * NexaCrest contact how the order went over the phone or in person
 * rather than using the portal — there was no way for staff to record
 * that before this. Same gate and the same
 * orderFeedbackRepository.upsert() the client's own
 * clientPortalController.submitFeedback() uses; logged under its own
 * action type so the audit trail still shows it was staff-entered, not
 * a genuine client-portal submission.
 */
async function recordFeedback(req, res) {
  const orderId = parseInt(req.params.id, 10);
  const order = await orderRepository.find(orderId);
  if (!order) {
    res.status(404).send('Order not found.');
    return;
  }
  if (!['shipped_docs_sent', 'complete'].includes(order.status)) {
    flash.set(req, 'error', "Feedback can be recorded once this order's documents have been sent to the client.");
    res.redirect(`/orders/${orderId}`);
    return;
  }

  const rating = parseInt(req.body.rating, 10);
  if (!(rating >= 1 && rating <= 5)) {
    flash.set(req, 'error', 'Choose a rating between 1 and 5 stars.');
    res.redirect(`/orders/${orderId}`);
    return;
  }
  const comments = String(req.body.comments || '').trim() || null;

  await orderFeedbackRepository.upsert(orderId, order.client_id, rating, comments);

  const user = req.user;
  await auditLogRepository.log(user.id, 'ORDER_FEEDBACK_RECORDED_BY_STAFF', 'orders', orderId, null, null, String(rating), "Feedback recorded by staff on the client's behalf (not submitted via the client portal).");

  flash.set(req, 'success', 'Feedback recorded for this order.');
  res.redirect(`/orders/${orderId}`);
}

/** docs/schema.sql Section AF — per-order, staff-controlled, default off. */
/**
 * QA Round 5, R5-03 (owner decision 2026-10-28, Option A): MD/ED approve
 * the payment terms of an order on a "Requires MD approval" preset — the
 * Quotation can't be generated or sent until they do.
 */
/**
 * D-262: the MD replaces this order's frozen company details (bank, LUT, IEC, address …) with
 * today's, for a real change such as a new bank account. A reason is required and logged.
 */
async function refreshCompanyDetails(req, res) {
  const orderId = parseInt(req.params.id, 10);
  if (!(await require('../services/incentiveService').isMd(req.user))) {
    res.status(403).send('Only the Managing Director can refresh the company details on an order.');
    return;
  }
  const error = await require('../services/orderSnapshotService').refreshCompany(orderId, req.user.id, String((req.body && req.body.reason) || ''));
  if (error !== null) flash.set(req, 'error', error);
  else flash.set(req, 'success', "This order now uses today's company details (bank, LUT, IEC, address). Documents already issued are unchanged; the next ones print the new details.");
  res.redirect(`/orders/${orderId}#company-details-snapshot`);
}

async function approvePaymentTerms(req, res) {
  const orderId = parseInt(req.params.id, 10);
  const order = await orderRepository.find(orderId);
  if (!order) {
    res.status(404).send('Order not found.');
    return;
  }
  // QA Round 6, R6-N13: nothing to approve on an order that is cancelled or lost.
  if (['cancelled', 'lost'].includes(order.status)) {
    flash.set(req, 'error', `This order is ${order.status} — its payment terms cannot be approved.`);
    res.redirect(`/orders/${orderId}#step-1-quotation-prepare`);
    return;
  }
  // Owner decision 1 Nov 2026 (A-1, Q-R6-1; replaces D-117): a second person approves the
  // terms of an order; only the MD or ED may approve their own, and that is noted in the audit log.
  const ownOrder = Number(order.created_by || 0) === Number(req.user.id);
  if (ownOrder && !(await makerCheckerGuard.paymentTermsSelfApprovalAllowed(req.user.id))) {
    flash.set(req, 'error', 'You created this order, so its payment terms must be approved by someone else.');
    res.redirect(`/orders/${orderId}#step-1-quotation-prepare`);
    return;
  }
  if (!(await paymentTermsApprovalService.isPending(orderId))
    || !(await paymentTermsApprovalService.approve(orderId, req.user.id))) {
    flash.set(req, 'warning', 'These payment terms do not need approval, or are already approved.');
  } else {
    if (ownOrder) {
      await auditLogRepository.log(req.user.id, 'PAYMENT_TERMS_SELF_APPROVED', 'orders', orderId, 'payment_terms', null, "approved by the order's own creator",
        'Self-approval by MD/ED (owner decision 1 Nov 2026, A-1)');
    }
    flash.set(req, 'success', 'Payment terms approved — the Quotation can now be generated.');
  }
  res.redirect(`/orders/${orderId}#step-1-quotation-prepare`);
}

async function setDisputeButtonVisible(req, res) {
  const orderId = parseInt(req.params.id, 10);
  const visible = !!req.body.dispute_button_visible_to_client;
  await orderRepository.setDisputeButtonVisible(orderId, visible);
  const user = req.user;
  await auditLogRepository.log(user.id, 'DISPUTE_BUTTON_VISIBILITY_CHANGED', 'orders', orderId, 'dispute_button_visible_to_client', null, visible ? '1' : '0');
  flash.set(req, 'success', visible ? 'The client can now raise a dispute on this order from their portal.' : 'The "Ask to cancel this order" (dispute) button is now hidden from the client for this order.');
  res.redirect(`/orders/${orderId}`);
}

/** Stage 5: fill the Supplier PO's material/commercial terms — creates order_supplier_po ahead of generating the SUPPO document. */
async function saveSupplierPo(req, res) {
  const orderId = parseInt(req.params.id, 10);
  // QA-4 P0.5: confirmSupplierSigned() (below) already gates on Stage 5
  // being unlocked, but this function — which actually creates the
  // order_supplier_po row and mints its reference number ahead of
  // generating the SUPPO document — never did, so holding manage_orders
  // alone was enough to save/generate a Supplier PO for an order still at
  // Stage 1, before a Buyer PO, PI or OC even existed.
  if (!(await stageGateService.isUnlocked(orderId, 5))) {
    flash.set(req, 'error', 'Stage 5 has not been unlocked for this order yet — complete Stage 4 first.');
    res.redirect(`/orders/${orderId}`);
    return;
  }
  const supplierId = parseInt(req.body.supplier_id || 0, 10);
  const supplier = supplierId ? await supplierRepository.find(supplierId) : null;
  if (!supplier || !Number(supplier.is_active)) {
    flash.set(req, 'error', 'Select an active supplier from the Suppliers directory first.');
    res.redirect(`/orders/${orderId}`);
    return;
  }
  // A supplier can hold several types; the Supplier PO records the ONE
  // that applies to this order (picked automatically when it has one).
  let supplierType = str(req.body.supplier_type);
  if (supplier.types.length === 1) {
    supplierType = supplier.types[0];
  } else if (supplier.types.length > 0 && !supplier.types.includes(supplierType)) {
    flash.set(req, 'error', `Choose which of ${supplier.supplier_legal_name}'s supplier types applies to this order.`);
    res.redirect(`/orders/${orderId}`);
    return;
  }

  const docTypeId = await documentGenerationService.documentTypeIdFor('SUPPO');
  const supplierPoReference = docTypeId ? await referenceNumberService.generateDocumentRef(docTypeId) : null;
  if (!supplierPoReference) {
    flash.set(req, 'error', 'Could not generate a Supplier PO reference — check document_types.ref_format for SUPPO.');
    res.redirect(`/orders/${orderId}`);
    return;
  }

  const body = req.body;
  // D-361 (decision 2): the supplier offer chosen in the table and its quoted price; an agreed price
  // different from the quote needs a reason, kept with the PO and in the Audit Log.
  const offerId = parseInt(body.supplier_offer_id || 0, 10) || 0;
  let offer = offerId > 0 ? await require('../repositories/productSupplierRepository').find(offerId) : null;
  if (offer && Number(offer.supplier_id || 0) !== supplierId) offer = null; // a different supplier was chosen after the table row
  const quotedRaw = String(body.quoted_unit_price_inr || '').replace(/,/g, '').trim();
  const quoted = offer && quotedRaw !== '' && !Number.isNaN(Number(quotedRaw)) ? round2(Number(quotedRaw)) : null;
  const agreedRaw = String(body.unit_price_inr || '').replace(/,/g, '').trim();
  const overrideReason = str(body.price_override_reason);
  const overridden = quoted !== null && agreedRaw !== '' && !Number.isNaN(Number(agreedRaw)) && Math.abs(Number(agreedRaw) - quoted) > 0.004;
  if (overridden) {
    const reasonError = require('../helpers/reasonValidator').check(overrideReason);
    if (reasonError) {
      const f2 = (v) => Number(v).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
      flash.set(req, 'error', `Unit price ₹${require('../helpers/moneyFormat').regroup(f2(agreedRaw))} is not the quoted ₹${require('../helpers/moneyFormat').regroup(f2(quoted))} — give the reason: ${reasonError}`);
      res.redirect(`/orders/${orderId}#supplier-po-form`);
      return;
    }
  }
  const spoId = await orderSupplierPoRepository.create(orderId, supplierId, supplierPoReference, {
    supplier_type: supplierType || null,
    material_stone_type: str(body.material_stone_type) || null,
    // D-387: the Product Form row (prefilled from the order lines' Sold as; editable; empty = not printed).
    ...(Object.prototype.hasOwnProperty.call(body, 'product_form') ? { product_form: String(body.product_form ?? '') } : {}),
    grade: str(body.grade) || 'Grade A',
    surface_finish: str(body.surface_finish) || null,
    dimensions: str(body.dimensions) || null,
    dimensional_tolerance: str(body.dimensional_tolerance) || null,
    quantity: str(body.quantity) || null,
    unit: str(body.unit) || null,
    colour_reference: str(body.colour_reference) || null,
    special_requirements: str(body.special_requirements) || null,
    unit_price_inr: str(body.unit_price_inr) || null,
    basic_value_inr: str(body.basic_value_inr) || null,
    gst_rate_pct: str(body.gst_rate_pct) || null,
    gst_amount_inr: str(body.gst_amount_inr) || null,
    total_payable_inr: str(body.total_payable_inr) || null,
    // Owner decision (2026-10-27): 0% advance is saved as 0, not left blank.
    advance_pct: str(body.advance_pct) !== '' ? str(body.advance_pct) : null,
    advance_amount_inr: str(body.advance_amount_inr) !== '' ? str(body.advance_amount_inr) : null,
    balance_amount_inr: str(body.balance_amount_inr) || null,
    delivery_location: str(body.delivery_location) || null,
    required_delivery_date: str(body.required_delivery_date) || null,
    packing_requirement: str(body.packing_requirement) || null,
  });
  // External QA report L-23: saving Supplier PO terms was never audit-logged.
  await auditLogRepository.log(req.user ? req.user.id : null, 'SUPPLIER_PO_SAVED', 'orders', orderId, 'supplier_po_reference', null, supplierPoReference);
  if (offer) {
    await orderSupplierPoRepository.setOfferChoice(Number(spoId), offerId, quoted, overridden ? [...overrideReason].slice(0, 500).join('') : null);
    if (overridden) {
      const f2 = (v) => Number(v).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
      await auditLogRepository.log(req.user ? req.user.id : null, 'SUPPLIER_PO_PRICE_OVERRIDE', 'order_supplier_po', Number(spoId), 'unit_price_inr',
        `₹${f2(quoted)} quoted by ${supplier.supplier_legal_name}`, `₹${f2(agreedRaw)} agreed`, overrideReason);
    }
  }

  flash.set(req, 'success', `Supplier PO terms saved (${supplierPoReference}). Generate the Supplier PO document below.`);
  res.redirect(`/orders/${orderId}`);
}

/** Stage 5->6 gate: supplier signs, stamps and returns the Supplier PO. Auto-skips Stage 6 for FOB orders. */
async function confirmSupplierSigned(req, res) {
  const orderId = parseInt(req.params.id, 10);
  const user = req.user;
  if (!(await stageGateService.isUnlocked(orderId, 5))) {
    flash.set(req, 'error', 'Stage 5 has not been unlocked for this order yet — complete Stage 4 first.');
    res.redirect(`/orders/${orderId}`);
    return;
  }
  const supplierPo = await orderSupplierPoRepository.findLatestForOrder(orderId);
  if (!supplierPo) {
    flash.set(req, 'error', 'Save the Supplier PO terms and generate the document before confirming signature.');
    res.redirect(`/orders/${orderId}`);
    return;
  }
  // 90-item backlog #52: the supplier can't have signed and returned a
  // document that was never actually generated — require the SUPPO
  // document to exist (same "generated" bar as the OC check above), not
  // just the internal order_supplier_po terms row.
  if (!(await documentRepository.findLatestForOrderAndTypeCode(orderId, 'SUPPO'))) {
    flash.set(req, 'error', 'Generate the Supplier PO document for this order before confirming signature.');
    res.redirect(`/orders/${orderId}`);
    return;
  }
  // Owner decision (2026-10-25): ...and approved (email off) / sent (email
  // on) — after the more specific "generate it first" checks.
  const stageDocsBlockedBy = await documentGenerationService.stageDocumentBlockedBy(orderId, 5);
  if (stageDocsBlockedBy.length) {
    flash.set(req, 'error', await documentGenerationService.stageDocumentBlockedMessage(stageDocsBlockedBy));
    res.redirect(`/orders/${orderId}`);
    return;
  }
  if (await wetSignatureGuardService.supplierPoBlocked(supplierPo.id)) {
    flash.set(req, 'error', 'Wet-signature required: upload the supplier\'s signed acknowledgment copy before confirming this gate.');
    res.redirect(`/orders/${orderId}`);
    return;
  }
  await orderSupplierPoRepository.markSigned(supplierPo.id);
  // External QA report L-23: supplier PO signature confirmation was never audit-logged.
  await auditLogRepository.log(user.id, 'SUPPLIER_PO_SIGNED', 'order_supplier_po', supplierPo.id, 'supplier_po_reference', null, supplierPo.supplier_po_reference || null);
  await stageGateService.passAndUnlockNext(orderId, 5, user.id);
  await stageGateService.maybeAutoSkipFreightStage(orderId, user.id);
  flash.set(req, 'success', 'Supplier PO signature confirmed.');
  res.redirect(`/orders/${orderId}`);
}

/**
 * External QA report R-11 (SPO-PAY-01): validates the paid date is a
 * real calendar date, not more than today, and resolves the amount
 * actually paid (required, must be positive) — before this, neither
 * was checked at all: 2026-02-30 crashed, a date in 2099 was silently
 * accepted, and no amount was ever captured.
 *
 * @returns {{date: string, amount: number}|null} null after already
 *   setting an error flash + redirecting.
 */
function validateSupplierPoPayment(req, res, orderId) {
  let date = str(req.body.paid_date);
  if (date === '') {
    date = todayYmd();
  } else {
    const m = date.match(/^(\d{4})-(\d{2})-(\d{2})$/);
    const isRealDate = m && new Date(`${date}T00:00:00Z`).getUTCFullYear() === Number(m[1])
      && new Date(`${date}T00:00:00Z`).getUTCMonth() + 1 === Number(m[2])
      && new Date(`${date}T00:00:00Z`).getUTCDate() === Number(m[3]);
    if (!isRealDate) {
      flash.set(req, 'error', 'Enter a valid paid date.');
      res.redirect(`/orders/${orderId}`);
      return null;
    }
    if (date > todayYmd()) {
      flash.set(req, 'error', 'The paid date cannot be in the future.');
      res.redirect(`/orders/${orderId}`);
      return null;
    }
  }

  const amountRaw = str(req.body.amount_paid_inr);
  const amount = Number(amountRaw);
  if (amountRaw === '' || Number.isNaN(amount) || amount <= 0) {
    flash.set(req, 'error', 'Enter the amount actually paid.');
    res.redirect(`/orders/${orderId}`);
    return null;
  }

  return { date, amount };
}

/**
 * Order-page polish round: this action only ever checked that a
 * Supplier PO row existed — never that Stage 5 was actually unlocked,
 * the same isUnlocked(5) gate confirmSupplierSigned() already requires.
 * A direct POST on an order still at Stage 1 could mark the supplier's
 * advance as paid before Stage 4 even passed.
 */
async function markSupplierAdvancePaid(req, res) {
  const orderId = parseInt(req.params.id, 10);
  if (!(await stageGateService.isReachedOrPassed(orderId, 5))) {
    flash.set(req, 'error', 'Stage 5 has not been unlocked for this order yet — complete Stage 4 first.');
    res.redirect(`/orders/${orderId}`);
    return;
  }
  const supplierPo = await orderSupplierPoRepository.findLatestForOrder(orderId);
  if (!supplierPo) {
    flash.set(req, 'error', 'No Supplier PO found for this order.');
    res.redirect(`/orders/${orderId}`);
    return;
  }
  const validated = validateSupplierPoPayment(req, res, orderId);
  if (!validated) {
    return;
  }
  const { date, amount } = validated;
  await orderSupplierPoRepository.markAdvancePaid(supplierPo.id, date, req.user.id, amount);
  // External QA report N-08: this action never reached the audit log,
  // so it never notified anyone either.
  await auditLogRepository.log(req.user.id, 'SUPPLIER_ADVANCE_PAID', 'order_supplier_po', supplierPo.id, 'advance_paid_date', null, date);
  flash.set(req, 'success', 'Supplier advance payment recorded.');
  res.redirect(`/orders/${orderId}`);
}

/** Order-page polish round: same missing isUnlocked(5) gate as markSupplierAdvancePaid() above — see its docblock. */
async function markSupplierBalancePaid(req, res) {
  const orderId = parseInt(req.params.id, 10);
  if (!(await stageGateService.isReachedOrPassed(orderId, 5))) {
    flash.set(req, 'error', 'Stage 5 has not been unlocked for this order yet — complete Stage 4 first.');
    res.redirect(`/orders/${orderId}`);
    return;
  }
  const supplierPo = await orderSupplierPoRepository.findLatestForOrder(orderId);
  if (!supplierPo) {
    flash.set(req, 'error', 'No Supplier PO found for this order.');
    res.redirect(`/orders/${orderId}`);
    return;
  }
  // Owner report (2026-10-27): the supplier advance was never recorded —
  // the balance waits for it whenever the terms plan an advance.
  if (parseFloat(supplierPo.advance_amount_inr || 0) > 0 && !supplierPo.advance_paid_at) {
    flash.set(req, 'error', `Record the supplier advance (Step 7e) first — the Supplier PO terms plan an advance of ₹${require('../helpers/moneyFormat').regroup(Number(supplierPo.advance_amount_inr).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 }))}.`);
    res.redirect(`/orders/${orderId}#step-7e-supplier-advance-paid`);
    return;
  }
  const validated = validateSupplierPoPayment(req, res, orderId);
  if (!validated) {
    return;
  }
  const { date, amount } = validated;
  await orderSupplierPoRepository.markBalancePaid(supplierPo.id, date, req.user.id, amount);
  // External QA report N-08: this action never reached the audit log,
  // so it never notified anyone either.
  await auditLogRepository.log(req.user.id, 'SUPPLIER_BALANCE_PAID', 'order_supplier_po', supplierPo.id, 'balance_paid_date', null, date);
  flash.set(req, 'success', 'Supplier balance payment recorded.');
  res.redirect(`/orders/${orderId}`);
}

/**
 * Real gap this closes: confirmSupplierSigned() above only ever flipped
 * order_supplier_po.status on a button click — the supplier's actual
 * signed acknowledgment was never kept on file anywhere. A separate
 * upload endpoint, keyed to the specific order_supplier_po row (not the
 * order) since an order can have more than one Supplier PO version and
 * the acknowledgment belongs to the version it was signed against; a
 * second/corrected upload adds a new file_store row rather than
 * replacing one (schema.sql SECTION S).
 */
/**
 * Owner request (2026-10-26, t4): Step 7c — generate (or regenerate) the
 * no-login Supplier Action Link so the supplier can upload their signed PO
 * / acknowledgment themselves; emailed to the supplier when the PO has
 * their email. Staff can still upload it themselves.
 */
async function generateSupplierActionLink(req, res) {
  const orderId = parseInt(req.params.id, 10);
  const order = await orderRepository.find(orderId);
  const supplierPo = await orderSupplierPoRepository.findLatestForOrder(orderId);
  if (!order || !supplierPo) {
    flash.set(req, 'error', 'Save the Supplier PO terms before generating a Supplier Action Link.');
    res.redirect(`/orders/${orderId}`);
    return;
  }
  const rawToken = await orderSupplierPoRepository.generateActionToken(supplierPo.id);
  const link = `${env.get('APP_URL', '').replace(/\/+$/, '')}/supplier-action/${rawToken}`;
  const email = String(supplierPo.supplier_email || '').trim();
  let sent = false;
  if (email !== '') {
    const rendered = await emailTemplateRepository.renderOrDefault(
      'supplier_action_link',
      { '{supplier_po_reference}': String(supplierPo.supplier_po_reference), '{supplier_action_link}': link },
      'NexaCrest — please upload your signed PO {supplier_po_reference}',
      'Hello,\n\n'
        + 'Please sign and stamp purchase order {supplier_po_reference} and upload it here. You can also upload a written note that you accept it:\n{supplier_action_link}\n\n'
        + 'This link works for 60 days.\n\n'
        + 'NexaCrest International Private Limited'
    );
    sent = await emailService.sendPlainText(email, rendered.subject, rendered.body, { kind: 'supplier_links', audience: 'supplier' });
  }
  await auditLogRepository.log(req.user.id, 'SUPPLIER_ACTION_LINK_GENERATED', 'order_supplier_po', supplierPo.id, null, null, null, 'Supplier Action link generated' + (sent ? ' and emailed to the supplier' : (email !== '' ? ' — the e-mail was not sent, hand this link over directly' : ' — no supplier email on the PO, hand this link over directly')));
  // QA batch 3 MAIL-2: "emailed" only when the e-mail really went out.
  flash.set(req, 'success', await require('../services/emailDispatchService').linkMailOutcome('Supplier Action link', email !== '' ? email : null, sent, link, 'supplier_links', 'supplier'), link);
  res.redirect(linkReturnUrl(orderId, 'step-7c-supplier-po-attach'));
}

/** Owner request (2026-10-26, t4): Step 7c — the supplier did not acknowledge the PO; reason required, audit-logged. */
async function skipSupplierPoAck(req, res) {
  const orderId = parseInt(req.params.id, 10);
  const supplierPo = await orderSupplierPoRepository.findLatestForOrder(orderId);
  if (!supplierPo) {
    flash.set(req, 'error', 'Save the Supplier PO terms first.');
    res.redirect(`/orders/${orderId}`);
    return;
  }
  const reason = str(req.body.skip_reason);
  const error = reasonValidator.check(reason);
  if (error) {
    flash.set(req, 'error', error);
    res.redirect(`/orders/${orderId}#step-7c-supplier-po-attach`);
    return;
  }
  await orderSupplierPoRepository.markAckSkipped(supplierPo.id, req.user.id, reason);
  await auditLogRepository.log(req.user.id, 'SUPPLIER_PO_ACK_SKIPPED', 'order_supplier_po', supplierPo.id, 'ack_skipped_at', null, require('../helpers/dbDateTime').formatForDb(new Date()) /* QA batch 4, PAR-1: IST, as PHP date() */, reason);
  flash.set(req, 'success', 'Recorded that the supplier did not acknowledge — Step 7d (confirm the PO) is now open.');
  res.redirect(`/orders/${orderId}#step-7d-supplier-po-signed`);
}

async function uploadSupplierPoDocument(req, res) {
  const orderId = parseInt(req.params.id, 10);
  const order = await orderRepository.find(orderId);
  const supplierPo = await orderSupplierPoRepository.findLatestForOrder(orderId);
  if (!order || !supplierPo) {
    flash.set(req, 'error', 'Save the Supplier PO terms before attaching an acknowledgment copy.');
    res.redirect(`/orders/${orderId}`);
    return;
  }

  try {
    const fileId = await fileUploadService.handleUpload(
      req,
      'document',
      'supplier_po_ack',
      orderStorage.forReceived(order, 'supplier_po'),
      null,
      orderId,
      req.user.id,
      null,
      'supplier',
      'Supplier PO acknowledgment'
    );
    const documentId = await orderSupplierPoDocumentRepository.attach(supplierPo.id, fileId);
    // External QA report N-08: this action never reached the audit
    // log, so it never notified anyone either.
    await auditLogRepository.log(req.user.id, 'SUPPLIER_PO_DOCUMENT_UPLOADED', 'order_supplier_po_documents', documentId, null, null, null);
    flash.set(req, 'success', 'Supplier PO acknowledgment attached.');
  } catch (e) {
    flash.setErrorFromException(req, e);
  }
  res.redirect(`/orders/${orderId}`);
}

/**
 * Stage 6 (CFR/CIF only): record NexaCrest's agreed freight/insurance
 * terms before generating the FDN. Order-page polish round: this
 * action had no stage check at all — on an order still at Stage 1, a
 * direct POST with just manage_shipping could save freight terms
 * before Stage 5 ever passed. Mirrors the same isUnlocked(6) guard
 * recordFreightPayment() already uses below.
 */
async function saveFreightTerms(req, res) {
  const orderId = parseInt(req.params.id, 10);
  if (!(await stageGateService.isUnlocked(orderId, 6))) {
    flash.set(req, 'error', 'Stage 6 has not been unlocked for this order yet — complete Stage 5 first.');
    res.redirect(`/orders/${orderId}`);
    return;
  }
  const body = req.body;
  // Owner request (2026-10-27): the forwarder is picked from the Logistics
  // Partners directory (like the supplier in 7a from the Suppliers
  // directory); its name and contact are copied onto this order.
  // QA Round 5, R5-29: a wrong number is refused with a message, never a database error.
  const numberError = fieldValidator.decimal(str(body.confirmed_freight_rate), 'Confirmed freight rate')
    || fieldValidator.decimal(str(body.insurance_amount), 'Insurance amount');
  if (numberError) {
    flash.set(req, 'error', numberError);
    res.redirect(`/orders/${orderId}#step-9a-freight-terms`);
    return;
  }
  // QA Round 11, R11-N03 (D-402, D-405): on a CIF order the insurance is billed to the buyer by the Debit Note, so it
  // may not be left empty (0 is allowed when typed).
  const isCif = String(((await orderRepository.find(orderId)) || {}).incoterm_code || '').toUpperCase() === 'CIF';
  if (isCif && str(body.insurance_amount) === '') {
    flash.set(req, 'error', 'Enter the insurance amount for this CIF order (0 if there is no insurance) — the Freight Debit Note bills it to the buyer (D-402).');
    res.redirect(`/orders/${orderId}#step-9a-freight-terms`);
    return;
  }
  const partner = await logisticsPartnerRepository.find(parseInt(body.freight_forwarder_partner_id, 10) || 0);
  if (!partner || !Number(partner.is_active)) {
    flash.set(req, 'error', 'Choose the freight forwarder from the Logistics Partners directory.');
    res.redirect(`/orders/${orderId}#step-9a-freight-terms`);
    return;
  }
  const contact = [partner.contact_person_name, partner.contact_person_phone || partner.phone, partner.email].filter(Boolean).join(' · ');
  await orderFreightRepository.upsert(orderId, {
    confirmed_freight_rate: str(body.confirmed_freight_rate) || null,
    // Q-R5-2: only a CIF seller insures — nothing is stored for FOB/CFR.
    insurance_amount: isCif ? (str(body.insurance_amount) || null) : null,
    freight_forwarder_name: partner.partner_name,
    freight_forwarder_contact: contact || null,
    freight_forwarder_partner_id: partner.id,
  });
  // External QA report N-08: this action never reached the audit log,
  // so it never notified anyone either.
  await auditLogRepository.log(req.user.id, 'ORDER_FREIGHT_TERMS_SAVED', 'order_freight', orderId, null, null, null);
  flash.set(req, 'success', 'Freight & insurance terms saved. Generate the Debit Note below.');
  res.redirect(`/orders/${orderId}`);
}

/**
 * External QA report L-35 (OOS-01): on an order still at Stage 1, this
 * would accept a freight payment with no stage check at all — freight
 * is a Stage 6 ("Freight Payment") activity, so Stage 6 must actually be
 * unlocked first (Stage 5 — Supplier PO — passed).
 */
async function recordFreightPayment(req, res) {
  const orderId = parseInt(req.params.id, 10);
  if (!(await stageGateService.isUnlocked(orderId, 6))) {
    flash.set(req, 'error', 'Stage 6 has not been unlocked for this order yet — complete Stage 5 first.');
    res.redirect(`/orders/${orderId}`);
    return;
  }
  const amount = parseFloat(req.body.freight_amount || 0);
  const receivedAt = str(req.body.freight_received_at) || todayYmd();
  if (((await orderPaymentStatusRepository.find(orderId)) || {}).freight_cleared_at) {
    flash.set(req, 'error', partPaymentService.clearedMessage('freight'));
    res.redirect(`/orders/${orderId}`);
    return;
  }
  if (!(amount > 0)) {
    flash.set(req, 'error', 'Enter the freight & insurance amount actually received.');
    res.redirect(`/orders/${orderId}`);
    return;
  }
  // Owner decision D-244 (4 Nov 2026): the INR the bank credited is entered and the rate is worked
  // out from it; the bank's rate on the advice, when given, checks it (₹1 tolerance).
  const inr = remittanceInr.fromPost(req.body, 'freight_', amount, ((await orderRepository.find(orderId)) || {}).currency_code || '');
  if (inr.error) {
    flash.set(req, 'error', inr.error);
    res.redirect(`/orders/${orderId}`);
    return;
  }
  const rate = Number(inr.rate);
  const bankRef = str(req.body.freight_bank_reference);
  const boundsError = fieldValidator.moneyAmount(amount, 'The freight amount') || fieldValidator.exchangeRate(rate) || fieldValidator.bankReference(bankRef);
  if (boundsError) {
    flash.set(req, 'error', boundsError);
    res.redirect(`/orders/${orderId}`);
    return;
  }

  if (await partPaymentService.receiptExists(orderId, 'freight', amount, receivedAt, rate, inr.inr, bankRef)) {
    flash.set(req, 'warning', 'Freight remittance already recorded with these details — nothing changed.');
    res.redirect(`/orders/${orderId}`);
    return;
  }
  // Owner 2 Nov 2026 ("18 yes"): an amount that differs from what is still due says why.
  const freightCurrency = ((await orderRepository.find(orderId)) || {}).currency_code || '';
  const freightDiff = await remittanceDifference.evaluatePosted(req.body, 'Freight', freightCurrency, Number((await partPaymentService.expected(orderId, 'freight')) || 0),
    await partPaymentService.receivedTotal(orderId, 'freight'), amount);
  if (freightDiff.error) {
    flash.set(req, 'error', freightDiff.error);
    res.redirect(`/orders/${orderId}`);
    return;
  }
  // QA Round 6, R6-N22: saved together or not at all.
  // QA Round 6, R6-N17: a second click with the same details records and logs nothing more.
  const freightReceiptId = await orderPaymentStatusRepository.recordLegReceivedWithRate(orderId, 'freight', amount, receivedAt, rate, req.user ? req.user.id : null, bankRef, freightDiff.reason, freightDiff.charges, inr);
  if (!freightReceiptId) {
    flash.set(req, 'warning', 'Freight remittance already recorded with these details — nothing changed.');
    res.redirect(`/orders/${orderId}`);
    return;
  }
  await remittanceDifference.afterReceipt(orderId, 'freight', null, Number(freightReceiptId), freightDiff, amount, rate, receivedAt, bankRef, req.user ? req.user.id : null);
  await auditLogRepository.log(req.user ? req.user.id : null, 'CA_EXCHANGE_RATE_RECORDED', 'order_payment_status', orderId, 'freight_exchange_rate', null, String(rate));
  // External QA report N-08: this action never reached the audit log,
  // so it never notified anyone either.
  await auditLogRepository.log(req.user.id, 'FREIGHT_PAYMENT_RECORDED', 'order_payment_status', orderId, 'freight_amount', null, String(amount));
  flash.set(req, 'success', `${`${await remittanceStatement(orderId, amount, rate, inr)} ${remittanceDifference.outcome('freight', 'Freight', freightCurrency, freightDiff, amount, rate)}`.trim()} ${'Freight remittance recorded. Mark it cleared once your bank confirms receipt.'}`);
  res.redirect(`/orders/${orderId}`);
}

/** Stage 6->7 gate: freight & insurance payment cleared in NexaCrest's bank account. */
async function clearFreightPayment(req, res) {
  const orderId = parseInt(req.params.id, 10);
  const user = req.user;
  if (!(await stageGateService.isUnlocked(orderId, 6))) {
    flash.set(req, 'error', 'Stage 6 has not been unlocked for this order yet — complete Stage 5 first.');
    res.redirect(`/orders/${orderId}`);
    return;
  }
  // Owner decision (2026-10-25): this stage completes only once its
  // document is approved (email off) / sent (email on).
  const stageDocsBlockedBy = await documentGenerationService.stageDocumentBlockedBy(orderId, 6);
  if (stageDocsBlockedBy.length) {
    flash.set(req, 'error', await documentGenerationService.stageDocumentBlockedMessage(stageDocsBlockedBy));
    res.redirect(`/orders/${orderId}`);
    return;
  }
  // Gap list G-5 (owner, 1 Nov 2026): not cleared while money is still owed, unless a manager approves it with a reason.
  const partCheck = await partPaymentService.clearCheck(orderId, 'freight', null, !!(req.permissions && req.permissions.approve_short_payment), (req.body || {}).short_reason, req.user.id, (req.body || {}).short_kind);
  if (partCheck.error) {
    flash.set(req, 'error', partCheck.error);
    res.redirect(`/orders/${orderId}`);
    return;
  }
  const clearedAt = str(req.body.freight_cleared_at) || todayYmd();
  await orderPaymentStatusRepository.markFreightCleared(orderId, clearedAt, user.id);
  const shortNote = partCheck.short ? ` ${await partPaymentService.recordShortfall(orderId, 'freight', null, partCheck.short, user)}` : '';
  await require('../services/associatePayoutService').afterPaymentChange(orderId, user.id); // D-264: fixed by itself once the buyer has paid in full
  await stageGateService.passAndUnlockNext(orderId, 6, user.id);
  flash.set(req, 'success', `Freight payment cleared. Stage 7 (Packing & BL Instruction) unlocked.${shortNote}`);
  res.redirect(`/orders/${orderId}`);
}

/** Stage 7: record actual packing figures + crate-level breakdown, ahead of generating the Packing List. */
/**
 * Stage 7: record actual packing figures + crate-level breakdown, ahead
 * of generating the Packing List.
 *
 * Quantity-tolerance hard rule: when the ordered quantity can be
 * unambiguously compared (single unit, not TBC), the shortfall is
 * computed HERE, server-side, never trusted from the client — and a
 * shortfall exceeding company_settings.quantity_shortfall_tolerance_pct
 * blocks the save entirely until the buyer's written approval is
 * uploaded in the same request (order_packing.buyer_approval_file_id — a
 * column the original delivery reserved but never wired to anything).
 * When the order can't be unambiguously compared (mixed units, or an
 * unconfirmed TBC quantity), this falls back to the pre-existing manual
 * shortfall_pct entry rather than blocking a save the system has no
 * sound basis to validate.
 */
async function savePacking(req, res) {
  const orderId = parseInt(req.params.id, 10);
  // External QA report L-35 (OOS-01): had no stage check at all —
  // packing is a Stage 7 activity (see this function's own docblock), so
  // Stage 7 must actually be unlocked first (Stage 6 — freight payment
  // cleared — passed).
  if (!(await stageGateService.isUnlocked(orderId, 7))) {
    flash.set(req, 'error', 'Stage 7 has not been unlocked for this order yet — complete Stage 6 first.');
    res.redirect(`/orders/${orderId}`);
    return;
  }
  const body = req.body;
  const actualQtyRaw = str(body.actual_quantity_packed);
  const actualQty = actualQtyRaw !== '' ? parseFloat(actualQtyRaw) : null;

  const summary = await orderProductRepository.orderedQuantitySummary(orderId);
  // D-262: the tolerance frozen with the order once its PI is approved (what the buyer agreed to), else today's setting.
  const tolerance = await require('../services/orderSnapshotService').tolerancePct(await orderRepository.find(orderId));
  let shortfallPct = null;

  if (summary.comparable && actualQty !== null && summary.total > 0) {
    shortfallPct = Math.max(0, Math.round((((summary.total - actualQty) / summary.total) * 100) * 100) / 100);
  }

  const existingPacking = await orderPackingRepository.find(orderId);
  const hasExistingApproval = existingPacking && existingPacking.buyer_approval_file_id;
  const uploadingApprovalNow = !!(req.file && req.file.buffer);

  if (shortfallPct !== null && shortfallPct > tolerance && !hasExistingApproval && !uploadingApprovalNow) {
    const totalDisplay = String(summary.total).replace(/(\.\d*?)0+$/, '$1').replace(/\.$/, '');
    flash.set(req, 'error', `Actual quantity packed (${actualQtyRaw} ${summary.unit}) is ${shortfallPct.toFixed(2)}% short of the ordered quantity (${totalDisplay} ${summary.unit}) — this exceeds the ${tolerance.toFixed(2)}% tolerance in Company Settings. Nothing was saved. Upload the buyer's written approval of this shortfall below to proceed.`);
    res.redirect(`/orders/${orderId}`);
    return;
  }

  await orderPackingRepository.upsert(orderId, {
    actual_quantity_packed: actualQtyRaw || null,
    actual_quantity_unit: str(body.actual_quantity_unit) || (summary.comparable ? summary.unit : null),
    crate_count: str(body.crate_count) || null,
    total_net_weight_kg: str(body.total_net_weight_kg) || null,
    total_gross_weight_kg: str(body.total_gross_weight_kg) || null,
    total_cbm: str(body.total_cbm) || null,
    packing_date: str(body.packing_date) || null,
    // Auto-computed whenever comparable; otherwise the pre-existing
    // manual field is the only source of truth we have.
    shortfall_pct: shortfallPct !== null ? String(shortfallPct) : (str(body.shortfall_pct) || null),
  });

  if (uploadingApprovalNow) {
    const order = await orderRepository.find(orderId);
    try {
      const fileId = await fileUploadService.handleUpload(
        req,
        'buyer_approval',
        'buyer_approval',
        orderStorage.forReceived(order, 'packing_bl'),
        null,
        orderId,
        req.user.id,
        null,
        'Buyer',
        'Quantity shortfall approval'
      );
      await orderPackingRepository.attachBuyerApproval(orderId, fileId);
    } catch (e) {
      flash.set(req, 'error', `Packing figures saved, but the approval upload failed: ${flash.describeException(e, 'upload failed — check the server error log.')}`);
      res.redirect(`/orders/${orderId}`);
      return;
    }
  }

  const crateNos = [].concat(body.crate_no || []);
  const marks = [].concat(body.crate_marks_numbers || []);
  const descs = [].concat(body.crate_product_description || []);
  const dims = [].concat(body.crate_dimensions || []);
  const pcs = [].concat(body.crate_pcs || []);
  const netW = [].concat(body.crate_net_weight_kg || []);
  const grossW = [].concat(body.crate_gross_weight_kg || []);
  const cbms = [].concat(body.crate_cbm || []);
  const orderProducts = await orderProductRepository.forOrder(orderId);

  const crates = [];
  for (let i = 0; i < crateNos.length; i++) {
    const crateNo = str(crateNos[i]);
    if (crateNo === '') continue;
    crates.push({
      crate_no: crateNo,
      marks_numbers: str(marks[i]) || null,
      product_description: str(descs[i]) || null,
      dimensions_lwh_cm: str(dims[i]) || null,
      pcs: str(pcs[i]) || null,
      net_weight_kg: str(netW[i]) || null,
      gross_weight_kg: str(grossW[i]) || null,
      cbm: str(cbms[i]) || null,
      // Taken from the crate's product, never from the form (t4).
      hs_code: orderCrateRepository.hsCodeFor(orderProducts, str(descs[i]) || null),
    });
  }
  await orderCrateRepository.replaceForOrder(orderId, crates);

  // External QA report N-08: this action never reached the audit log,
  // so it never notified anyone either.
  await auditLogRepository.log(req.user.id, 'ORDER_PACKING_SAVED', 'order_packing', orderId, null, null, null);
  flash.set(req, 'success', 'Packing figures and crate breakdown saved. Generate the Packing List below.');
  res.redirect(`/orders/${orderId}`);
}

/**
 * Stage 7: record shipping/vessel details, ahead of generating the BL
 * Instruction Sheet.
 *
 * External QA report L-35 (OOS-01): had no stage check at all — an
 * order still at Stage 1 could have vessel/container details stored
 * here. Stage 7 must actually be unlocked first (Stage 6 — freight
 * payment cleared — passed).
 */
async function saveShipping(req, res) {
  const orderId = parseInt(req.params.id, 10);
  if (!(await stageGateService.isUnlocked(orderId, 7))) {
    flash.set(req, 'error', 'Stage 7 has not been unlocked for this order yet — complete Stage 6 first.');
    res.redirect(`/orders/${orderId}`);
    return;
  }
  const body = req.body;
  // QA Round 5, R5-28: the server applies the form's own "1 or more" rule.
  const countError = fieldValidator.wholeNumber(str(body.container_count), 'Number of containers', 1);
  if (countError) {
    flash.set(req, 'error', countError);
    res.redirect(`/orders/${orderId}`);
    return;
  }
  await orderShippingRepository.upsert(orderId, {
    shipping_line: str(body.shipping_line) || null,
    vessel_name: str(body.vessel_name) || null,
    voyage_number: str(body.voyage_number) || null,
    etd: str(body.etd) || null,
    eta: str(body.eta) || null,
    container_type: str(body.ship_container_type) || null,
    container_count: str(body.container_count) || null,
    container_no: str(body.container_no) || null,
    seal_no: str(body.seal_no) || null,
  });
  // External QA report N-08: this action never reached the audit log,
  // so it never notified anyone either.
  await auditLogRepository.log(req.user.id, 'ORDER_SHIPPING_DETAILS_SAVED', 'order_shipping', orderId, null, null, null);
  flash.set(req, 'success', 'Shipping details saved. Generate the BL Instruction Sheet below.');
  res.redirect(`/orders/${orderId}`);
}

/**
 * Export process steps 9h-9j: the BL Instruction Sheet + packing list
 * have been sent to the CHA — this logs the draft BL the CHA sent
 * back, as the next review round for this order. Refuses a new upload
 * while the current round is still 'pending' — the existing draft must
 * be approved or sent back for revision first, so at most one round is
 * ever awaiting a decision at a time.
 */
async function uploadDraftBl(req, res) {
  const orderId = parseInt(req.params.id, 10);
  const order = await orderRepository.find(orderId);
  if (!order) {
    res.status(404).send('Order not found.');
    return;
  }
  const user = req.user;

  const latest = await orderDraftBlReviewRepository.latestForOrder(orderId);
  if (latest && latest.status === 'pending') {
    flash.set(req, 'error', `Round ${latest.round_number}'s draft is still awaiting your review — approve it or request a revision before logging another.`);
    res.redirect(`/orders/${orderId}`);
    return;
  }

  if (!req.file || !req.file.buffer) {
    flash.set(req, 'error', 'Attach the draft BL the CHA sent before logging this round.');
    res.redirect(`/orders/${orderId}`);
    return;
  }

  let fileId;
  try {
    fileId = await fileUploadService.handleUpload(
      req,
      'draft_bl',
      'draft_bl',
      orderStorage.forReceived(order, 'packing_bl'),
      null,
      orderId,
      user.id,
      null,
      'CHA',
      'Draft Bill of Lading'
    );
  } catch (e) {
    flash.set(req, 'error', `Draft BL upload failed: ${flash.describeException(e, 'upload failed — check the server error log.')}`);
    res.redirect(`/orders/${orderId}`);
    return;
  }

  const roundId = await orderDraftBlReviewRepository.createRound(orderId, fileId, user.id);
  await orderShippingRepository.attachDraftBl(orderId, fileId);
  await auditLogRepository.log(user.id, 'DRAFT_BL_UPLOADED', 'order_draft_bl_reviews', roundId, null, null, String(orderId));
  flash.set(req, 'success', 'Draft BL logged for review.');
  res.redirect(`/orders/${orderId}`);
}

/** Export process step 9j: staff's decision on a CHA draft BL round — approve it, or send it back with notes for a revision. */
async function reviewDraftBl(req, res) {
  const orderId = parseInt(req.params.id, 10);
  const roundId = parseInt(req.params.roundId, 10);
  const round = await orderDraftBlReviewRepository.find(roundId);
  if (!round || Number(round.order_id) !== orderId) {
    res.status(404).send('Draft BL round not found for this order.');
    return;
  }
  if (round.status !== 'pending') {
    flash.set(req, 'error', 'This round has already been reviewed.');
    res.redirect(`/orders/${orderId}`);
    return;
  }

  const decision = str(req.body.decision);
  if (!['approved', 'revision_requested'].includes(decision)) {
    flash.set(req, 'error', 'Select a decision.');
    res.redirect(`/orders/${orderId}`);
    return;
  }
  const notes = str(req.body.notes) || null;
  if (decision === 'revision_requested' && notes === null) {
    flash.set(req, 'error', "Explain what needs to change before sending this draft back for revision.");
    res.redirect(`/orders/${orderId}`);
    return;
  }

  const user = req.user;
  await orderDraftBlReviewRepository.review(roundId, decision, notes, user.id);
  if (decision === 'approved') {
    await orderShippingRepository.approveDraftBl(orderId, user.id);
  }
  await auditLogRepository.log(user.id, 'DRAFT_BL_REVIEWED', 'order_draft_bl_reviews', roundId, 'status', 'pending', decision);
  flash.set(req, 'success', decision === 'approved' ? `Round ${round.round_number} draft BL approved.` : `Revision requested on round ${round.round_number} — upload the CHA's corrected draft once received.`);
  res.redirect(`/orders/${orderId}`);
}

/** Stage 7->8 gate: BL issued (vessel departs) — also the date CI must match. */
async function recordBlIssued(req, res) {
  const orderId = parseInt(req.params.id, 10);
  const user = req.user;
  if (!(await stageGateService.isUnlocked(orderId, 7))) {
    flash.set(req, 'error', 'Stage 7 has not been unlocked for this order yet — complete Stage 6 first.');
    res.redirect(`/orders/${orderId}`);
    return;
  }
  // Owner decision (2026-10-25): this stage completes only once its
  // document is approved (email off) / sent (email on).
  const stageDocsBlockedBy = await documentGenerationService.stageDocumentBlockedBy(orderId, 7);
  if (stageDocsBlockedBy.length) {
    flash.set(req, 'error', await documentGenerationService.stageDocumentBlockedMessage(stageDocsBlockedBy));
    res.redirect(`/orders/${orderId}`);
    return;
  }
  const blNumber = str(req.body.bl_number);
  const blDate = str(req.body.bl_date) || todayYmd();
  if (blNumber === '') {
    flash.set(req, 'error', 'BL number is required to confirm this gate.');
    res.redirect(`/orders/${orderId}`);
    return;
  }
  // Gap list G-1 / G-3 (owner, 1 Nov 2026): a "before shipment" balance and a pre-shipment
  // inspection come first; a manager can release the step with a written reason.
  const shipmentGateService = require('../services/shipmentGateService');
  const gateBlockers = await shipmentGateService.blockers(orderId);
  let gateRelease = null;
  if (Object.keys(gateBlockers).length) {
    const reason = str(req.body.gate_override_reason);
    const canOverride = !!(req.permissions && req.permissions.override_shipment_gates);
    if (reason === '') {
      flash.set(req, 'error', Object.values(gateBlockers).join(' ') + (canOverride ? ' Or release the step with a written reason.' : ' A manager can release the step with a written reason.'));
      res.redirect(`/orders/${orderId}`);
      return;
    }
    if (!canOverride) {
      flash.set(req, 'error', 'Only a manager with "Override shipment gates" can release the Bill of Lading step.');
      res.redirect(`/orders/${orderId}`);
      return;
    }
    if ([...reason].length < 10 || [...reason].length > 500) {
      flash.set(req, 'error', 'Give the reason for releasing the Bill of Lading step (10 to 500 characters).');
      res.redirect(`/orders/${orderId}`);
      return;
    }
    gateRelease = [Object.keys(gateBlockers), reason];
  }
  if (gateRelease) {
    await shipmentGateService.recordOverride(orderId, gateRelease[0], gateRelease[1], user.id);
    await auditLogRepository.log(user.id, 'SHIPMENT_GATE_OVERRIDDEN', 'orders', orderId, 'gates', null, gateRelease[0].join(','), gateRelease[1]);
  }
  await orderShippingRepository.recordBl(orderId, blNumber, blDate);
  // External QA report L-23: BL issuance was never audit-logged.
  await auditLogRepository.log(user.id, 'BL_ISSUED', 'orders', orderId, 'bl_number', null, blNumber);
  // D-441 (2 Dec 2026): the destination on the Bill of Lading, checked against the quoted country — a warning only,
  // the order always goes on; the MD / ED are told when it differs.
  const blWarning = await require('../services/destinationCheck').recordFromBl(orderId, String(req.body.bl_discharge_country || ''),
    String(req.body.bl_discharge_port || ''), String(req.body.bl_consignee_country || ''), user.id);

  if (req.file && req.file.buffer) {
    const order = await orderRepository.find(orderId);
    try {
      const fileId = await fileUploadService.handleUpload(
        req,
        'bl_copy',
        'bl_copy',
        orderStorage.forReceived(order, 'packing_bl'),
        null,
        orderId,
        user.id,
        null,
        'Shipping Line',
        'Scanned Bill of Lading'
      );
      await orderShippingRepository.attachBlCopy(orderId, fileId);
    } catch (e) {
      flash.set(req, 'error', `Bill of Lading recorded (${blNumber}), but the copy upload failed: ${flash.describeException(e, 'upload failed — check the server error log.')}`);
      res.redirect(`/orders/${orderId}`);
      return;
    }
  }

  await stageGateService.passAndUnlockNext(orderId, 7, user.id);
  flash.set(req, 'success', `Bill of Lading recorded (${blNumber}). Stage 8 (Commercial Invoice) unlocked.${blWarning !== null ? ` ${blWarning}` : ''}`);
  res.redirect(`/orders/${orderId}`);
}

/**
 * D-441 (2 Dec 2026): a line's own destination market, chosen on the line form while "Offer a market choice on
 * quotations" is on (empty = from the order's country). Ignored when the setting is off or the field is not posted.
 */
async function saveLineMarketChoice(req, lineId, before, userId) {
  const dm = require('../services/destinationMarkets');
  if (!(await dm.quoteChoice()) || !Object.prototype.hasOwnProperty.call(req.body || {}, 'market_choice')) return;
  let m = String(req.body.market_choice ?? '').trim();
  m = m !== '' && (await dm.markets())[m] ? m : null;
  const old = before && before.market_choice ? String(before.market_choice) : null;
  if (m === old) return;
  await db.execute('UPDATE order_products SET market_choice = :m WHERE id = :id', { m, id: Number(lineId) });
  await auditLogRepository.log(userId, 'LINE_MARKET_CHOSEN', 'order_products', Number(lineId), 'market_choice', old, m);
}

/** D-441: the MD / ED keep the quoted price although the Bill of Lading shows another destination (optional; nothing waits). */
async function keepQuotedDestination(req, res) {
  const orderId = parseInt(req.params.id, 10);
  const error = await require('../services/destinationCheck').keep(orderId, req.user.id, String(req.body.note || ''));
  flash.set(req, error === null ? 'success' : 'error', error ?? 'Recorded: the quoted price stays for this order.');
  res.redirect(`/orders/${orderId}#step-10f-bl-issued`);
}

/**
 * Gap list G-3 (owner, 1 Nov 2026): the third-party pre-shipment
 * inspection's result — Passed or Failed, with its date, agency and report.
 */
async function recordInspectionResult(req, res) {
  const orderId = parseInt(req.params.id, 10);
  const user = req.user;
  const shipmentGateService = require('../services/shipmentGateService');
  const order = await orderRepository.find(orderId);
  const back = `/orders/${orderId}#step-8a-inspection`;
  if (!order || order.status !== 'active') {
    flash.set(req, 'error', 'The inspection can be recorded only on an active order.');
    res.redirect(`/orders/${orderId}`);
    return;
  }
  if (!(await shipmentGateService.inspectionApplies(orderId))) {
    flash.set(req, 'error', 'This order has no pre-shipment inspection on its compliance checklist (it is marked not applicable).');
    res.redirect(back);
    return;
  }
  const result = String(req.body.inspection_result || '');
  const date = str(req.body.inspected_on);
  const agency = str(req.body.agency_name);
  const note = str(req.body.inspection_note);
  const len = (v) => [...v].length;
  let error = null;
  if (!['passed', 'failed'].includes(result)) error = 'Choose whether the inspection passed or failed.';
  else if (!/^\d{4}-\d{2}-\d{2}$/.test(date) || Number.isNaN(Date.parse(date)) || date > todayYmd()) error = 'Enter the date of the inspection (today or earlier).';
  else if (len(agency) < 2 || len(agency) > 150) error = 'Enter the inspection agency (2 to 150 characters).';
  else if (result === 'failed' && len(note) < 10) error = 'Say what failed (at least 10 characters).';
  else if (note !== '' && len(note) < 10) error = 'Write the note in at least 10 characters, or leave it empty.';
  else if (len(note) > 500) error = 'The note is too long (up to 500 characters).';
  else if (!req.file) error = 'Attach the inspection report (PDF or image).';
  if (error) {
    flash.set(req, 'error', error);
    res.redirect(back);
    return;
  }
  let fileId;
  try {
    fileId = await fileUploadService.handleUpload(req, 'inspection_report', 'inspection_report', orderStorage.forReceived(order, 'packing_bl'), null, orderId, user.id, null, agency, 'Pre-shipment inspection report');
  } catch (e) {
    flash.setErrorFromException(req, e);
    res.redirect(back);
    return;
  }
  await shipmentGateService.saveInspection(order, result, date, agency, fileId, note !== '' ? note : null, user.id);
  if (result === 'failed') {
    flash.set(req, 'warning', 'Inspection recorded as FAILED. The managers were notified; the Bill of Lading waits for a Passed inspection.');
  } else {
    flash.set(req, 'success', 'Inspection recorded as Passed.');
  }
  res.redirect(back);
}

/** Lets staff attach the scanned BL copy later, when it wasn't available yet at bl-issued time. */
async function attachBlCopy(req, res) {
  const orderId = parseInt(req.params.id, 10);
  const order = await orderRepository.find(orderId);
  if (!order) {
    flash.set(req, 'error', 'Order not found.');
    res.redirect(`/orders/${orderId}`);
    return;
  }
  try {
    const fileId = await fileUploadService.handleUpload(
      req,
      'bl_copy',
      'bl_copy',
      orderStorage.forReceived(order, 'packing_bl'),
      null,
      orderId,
      req.user.id,
      null,
      'Shipping Line',
      'Scanned Bill of Lading'
    );
    await orderShippingRepository.attachBlCopy(orderId, fileId);
    // External QA report N-08: this action never reached the audit
    // log, so it never notified anyone either.
    await auditLogRepository.log(req.user.id, 'ORDER_BL_COPY_ATTACHED', 'order_shipping', orderId, null, null, null);
    flash.set(req, 'success', 'Scanned BL copy attached.');
  } catch (e) {
    flash.set(req, 'error', `Could not attach the scanned BL copy: ${flash.describeException(e, 'upload failed — check the server error log.')}`);
  }
  res.redirect(`/orders/${orderId}`);
}

/**
 * Owner decision 2026-10-29: records the shipping bill — its number,
 * date and the customs exchange rate printed on it. The CI and Debit
 * Note go to Zoho Books at that rate, so the GST return matches the
 * shipping bill. Can be corrected later; an invoice already in Zoho
 * Books keeps the rate it was sent at.
 */
async function recordShippingBill(req, res) {
  const orderId = parseInt(req.params.id, 10);
  const order = await orderRepository.find(orderId);
  if (!order) {
    flash.set(req, 'error', 'Order not found.');
    res.redirect(`/orders/${orderId}`);
    return;
  }
  const number = str(req.body.shipping_bill_no);
  const date = str(req.body.shipping_bill_date);
  const rate = str(req.body.customs_exchange_rate);
  const m = date.match(/^(\d{4})-(\d{2})-(\d{2})$/);
  const d = m ? new Date(`${date}T00:00:00Z`) : null;
  const isRealDate = d && d.getUTCFullYear() === Number(m[1]) && d.getUTCMonth() + 1 === Number(m[2]) && d.getUTCDate() === Number(m[3]);
  let error = null;
  if (number === '' || [...number].length > 30) {
    error = 'Enter the shipping bill number (up to 30 characters).';
  } else if (!isRealDate || date > todayYmd()) {
    error = 'Enter the shipping bill date (not in the future).';
  } else if (!/^\d+(\.\d+)?$/.test(rate) || Math.round(Number(rate) * 10000) <= 0 || Number(rate) > 100000) { // QA Round 6, R6-N23: at least 0.0001 once stored
    error = `Enter the customs exchange rate printed on the shipping bill (rupees for 1 ${order.currency_code || 'unit'}).`;
  }
  if (error !== null) {
    flash.set(req, 'error', error);
    res.redirect(`/orders/${orderId}#shipping-bill`);
    return;
  }
  const before = await orderShippingRepository.find(orderId);
  await orderShippingRepository.recordShippingBill(orderId, number, date, Number(rate));
  await auditLogRepository.log(req.user.id, 'ORDER_SHIPPING_BILL_RECORDED', 'order_shipping', orderId, 'customs_exchange_rate', before?.customs_exchange_rate ?? null, rate, `Shipping bill ${number} dated ${date}`);
  flash.set(req, 'success', `Shipping bill ${number} recorded (customs rate ${rate}).`);
  res.redirect(`/orders/${orderId}#shipping-bill`);
}

async function recordScannedBlSent(req, res) {
  const orderId = parseInt(req.params.id, 10);
  await orderShippingRepository.recordScannedBlSent(orderId);
  // External QA report N-08: this action never reached the audit log,
  // so it never notified anyone either.
  await auditLogRepository.log(req.user.id, 'ORDER_SCANNED_BL_SENT', 'order_shipping', orderId, null, null, null);
  // Gap list G-2 (owner, 1 Nov 2026): a balance due against the BL (or an LC) is due the order's balance days from today.
  const dueDate = await require('../services/balanceDueService').startFromScannedBl(orderId, todayYmd());
  flash.set(req, 'success', 'Scanned BL copy marked as sent to buyer.' + (dueDate !== null ? ` Balance payment due on ${dates.short(dueDate)}.` : ''));
  res.redirect(`/orders/${orderId}`);
}

async function recordBalancePayment(req, res) {
  const orderId = parseInt(req.params.id, 10);
  // Gap list G-1 (owner, 1 Nov 2026): a "before shipment" balance is recorded from the
  // freight stage on, against the PI — no Commercial Invoice needed yet.
  const early = await require('../services/shipmentGateService').balanceOpenEarly(orderId);
  // 90-item backlog #53: this action had no stage gate at all (unlike
  // clearBalancePayment just below, which does check Stage 8) and no
  // check that the Commercial Invoice was ever actually generated — the
  // buyer can't be remitting against an invoice they were never sent.
  // Same "generated" bar as confirmSupplierSigned's SUPPO check above.
  if (!early && !(await stageGateService.isUnlocked(orderId, 8))) {
    flash.set(req, 'error', 'Stage 8 has not been unlocked for this order yet.');
    res.redirect(`/orders/${orderId}`);
    return;
  }
  if (!early && !(await documentRepository.findLatestForOrderAndTypeCode(orderId, 'CI'))) {
    flash.set(req, 'error', 'Generate the Commercial Invoice for this order before recording the balance remittance.');
    res.redirect(`/orders/${orderId}`);
    return;
  }
  const amount = parseFloat(req.body.balance_amount || 0);
  const receivedAt = str(req.body.balance_received_at) || todayYmd();
  if (((await orderPaymentStatusRepository.find(orderId)) || {}).balance_cleared_at) {
    flash.set(req, 'error', partPaymentService.clearedMessage('balance'));
    res.redirect(`/orders/${orderId}`);
    return;
  }
  if (!(amount > 0)) {
    flash.set(req, 'error', 'Enter the balance amount actually received.');
    res.redirect(`/orders/${orderId}`);
    return;
  }
  // Owner decision D-244 (4 Nov 2026): the INR the bank credited is entered and the rate is worked
  // out from it; the bank's rate on the advice, when given, checks it (₹1 tolerance).
  const inr = remittanceInr.fromPost(req.body, 'balance_', amount, ((await orderRepository.find(orderId)) || {}).currency_code || '');
  if (inr.error) {
    flash.set(req, 'error', inr.error);
    res.redirect(`/orders/${orderId}`);
    return;
  }
  const rate = Number(inr.rate);
  const bankRef = str(req.body.balance_bank_reference);
  const boundsError = fieldValidator.moneyAmount(amount, 'The balance amount') || fieldValidator.exchangeRate(rate) || fieldValidator.bankReference(bankRef);
  if (boundsError) {
    flash.set(req, 'error', boundsError);
    res.redirect(`/orders/${orderId}`);
    return;
  }

  if (await partPaymentService.receiptExists(orderId, 'balance', amount, receivedAt, rate, inr.inr, bankRef)) {
    flash.set(req, 'warning', 'Balance remittance already recorded with these details — nothing changed.');
    res.redirect(`/orders/${orderId}`);
    return;
  }
  // Owner 2 Nov 2026 ("18 yes"): an amount that differs from what is still due says why.
  const balanceCurrency = ((await orderRepository.find(orderId)) || {}).currency_code || '';
  const balanceDiff = await remittanceDifference.evaluatePosted(req.body, 'Balance', balanceCurrency, Number((await partPaymentService.expected(orderId, 'balance')) || 0),
    await partPaymentService.receivedTotal(orderId, 'balance'), amount);
  if (balanceDiff.error) {
    flash.set(req, 'error', balanceDiff.error);
    res.redirect(`/orders/${orderId}`);
    return;
  }
  // QA Round 6, R6-N22: saved together or not at all.
  // QA Round 6, R6-N17: a second click with the same details records and logs nothing more.
  const balanceReceiptId = await orderPaymentStatusRepository.recordLegReceivedWithRate(orderId, 'balance', amount, receivedAt, rate, req.user ? req.user.id : null, bankRef, balanceDiff.reason, balanceDiff.charges, inr);
  if (!balanceReceiptId) {
    flash.set(req, 'warning', 'Balance remittance already recorded with these details — nothing changed.');
    res.redirect(`/orders/${orderId}`);
    return;
  }
  await remittanceDifference.afterReceipt(orderId, 'balance', null, Number(balanceReceiptId), balanceDiff, amount, rate, receivedAt, bankRef, req.user ? req.user.id : null);
  await auditLogRepository.log(req.user ? req.user.id : null, 'CA_EXCHANGE_RATE_RECORDED', 'order_payment_status', orderId, 'balance_exchange_rate', null, String(rate));
  // External QA report L-23: balance payment recording was never audit-logged.
  await auditLogRepository.log(req.user ? req.user.id : null, 'BALANCE_PAYMENT_RECORDED', 'order_payment_status', orderId, 'balance_amount', null, String(amount));
  flash.set(req, 'success', `${`${await remittanceStatement(orderId, amount, rate, inr)} ${remittanceDifference.outcome('balance', 'Balance', balanceCurrency, balanceDiff, amount, rate)}`.trim()} ${'Balance remittance recorded. Mark it cleared once your bank confirms receipt.'}`);
  res.redirect(`/orders/${orderId}`);
}

/** Stage 8->9 gate: balance payment cleared — triggers COO prep / document despatch / closure. */
async function clearBalancePayment(req, res) {
  const orderId = parseInt(req.params.id, 10);
  const user = req.user;
  const stage8 = await stageGateService.isUnlocked(orderId, 8);
  // Gap list G-1 (owner, 1 Nov 2026): a "before shipment" balance is cleared before the
  // Bill of Lading; Stage 8 is passed later, once its Commercial Invoice is approved/sent.
  const early = !stage8 && (await require('../services/shipmentGateService').balanceOpenEarly(orderId));
  if (!stage8 && !early) {
    flash.set(req, 'error', 'Stage 8 has not been unlocked for this order yet — complete Stage 7 first.');
    res.redirect(`/orders/${orderId}`);
    return;
  }
  // Owner decision (2026-10-25): this stage completes only once its
  // document is approved (email off) / sent (email on).
  const stageDocsBlockedBy = stage8 ? await documentGenerationService.stageDocumentBlockedBy(orderId, 8) : [];
  if (stageDocsBlockedBy.length) {
    flash.set(req, 'error', await documentGenerationService.stageDocumentBlockedMessage(stageDocsBlockedBy));
    res.redirect(`/orders/${orderId}`);
    return;
  }
  const alreadyCleared = ((await orderPaymentStatusRepository.find(orderId)) || {}).balance_cleared_at || null;
  if (alreadyCleared !== null) {
    if (early) {
      flash.set(req, 'error', 'The balance is already cleared.');
    } else {
      const clearedYmd = String(alreadyCleared).slice(0, 10);
      await stageGateService.passAndUnlockNext(orderId, 8, user.id);
      await auditLogRepository.log(user.id, 'STAGE_8_COMPLETED_BALANCE_CLEARED_EARLIER', 'orders', orderId, 'balance_cleared_at', null, clearedYmd);
      flash.set(req, 'success', `Step 11 complete — the balance was cleared before shipment on ${dates.short(clearedYmd)}. Stage 9 (Document Despatch & Closure) unlocked.`);
    }
    res.redirect(`/orders/${orderId}`);
    return;
  }
  // QA-5 (GATE-04): being unlocked only proves Stage 7 was passed — it
  // says nothing about whether a balance amount was ever actually
  // recorded (normally set automatically by clearAdvancePayment(), but an
  // admin stage override could reach Stage 8 without it). Without this,
  // clearing a never-recorded (NULL) balance would still unlock Stage 9.
  const existingPayment = await orderPaymentStatusRepository.find(orderId);
  if (!existingPayment || existingPayment.balance_amount === null) {
    flash.set(req, 'error', 'The balance amount has not been recorded for this order yet — it cannot be marked cleared.');
    res.redirect(`/orders/${orderId}`);
    return;
  }
  // External QA report N-05: clearAdvancePayment() pre-fills balance_amount
  // automatically, so the check above alone lets a user clear the balance
  // without ever actually recording the remittance via
  // recordBalancePayment() — balance_remittance_received_at then stays
  // NULL forever, and every later export-benefit claim is refused with a
  // misleading message (see orderFinancialsController.addExportBenefit's
  // own gate on that field).
  if (existingPayment.balance_remittance_received_at === null) {
    flash.set(req, 'error', 'Record the balance remittance before marking it cleared.');
    res.redirect(`/orders/${orderId}`);
    return;
  }
  // Owner decision D-215 (5a): every milestone between the advance and the balance is cleared first.
  const openMilestones = await require('../repositories/paymentMilestoneRepository').notCleared(orderId);
  if (openMilestones.length > 0) {
    const m = openMilestones[0];
    flash.set(req, 'error', `Clear payment milestone ${m.seq} (${Number(m.pct).toFixed(2).replace(/0+$/, '').replace(/\.$/, '')}% ${m.due_text}) before the balance.`);
    res.redirect(`/orders/${orderId}`);
    return;
  }
  // Gap list G-5 (owner, 1 Nov 2026): not cleared while money is still owed, unless a manager approves it with a reason.
  const partCheck = await partPaymentService.clearCheck(orderId, 'balance', null, !!(req.permissions && req.permissions.approve_short_payment), (req.body || {}).short_reason, req.user.id, (req.body || {}).short_kind);
  if (partCheck.error) {
    flash.set(req, 'error', partCheck.error);
    res.redirect(`/orders/${orderId}`);
    return;
  }
  const clearedAt = str(req.body.balance_cleared_at) || todayYmd();
  await orderPaymentStatusRepository.markBalanceCleared(orderId, clearedAt, user.id);
  const shortNote = partCheck.short ? ` ${await partPaymentService.recordShortfall(orderId, 'balance', null, partCheck.short, user)}` : '';
  await require('../services/associatePayoutService').afterPaymentChange(orderId, user.id); // D-264: fixed by itself once the buyer has paid in full
  // External QA report L-23: balance payment clearing was never audit-logged.
  await auditLogRepository.log(user.id, 'BALANCE_PAYMENT_CLEARED', 'order_payment_status', orderId, 'balance_cleared_at', null, clearedAt);
  if (early) {
    flash.set(req, 'success', `Balance payment cleared before shipment. The Bill of Lading (Step 10f) can now be recorded; Step 11 completes once the Commercial Invoice is approved.${shortNote}`);
    res.redirect(`/orders/${orderId}`);
    return;
  }
  await stageGateService.passAndUnlockNext(orderId, 8, user.id);
  flash.set(req, 'success', `Balance payment cleared. Stage 9 (Document Despatch & Closure) unlocked.${shortNote}`);
  res.redirect(`/orders/${orderId}`);
}

// ----------------------------------------------------------------
// CA / Accounting module (Phase 1) — INR actual settlement amounts.
// Routes are gated on inr_actual_edit/inr_actual_delete (see server.js);
// every write is audit-logged since this is exactly the kind of field an
// auditor/CA will want a trail on.
// ----------------------------------------------------------------

/**
 * External QA report L-35 (OOS-01): "the advance FIRC, exchange rate
 * and INR-credited amount (the advance itself was never recorded)" —
 * none of these 3 per-leg CA fields checked that the leg's own payment
 * (advance/balance/freight_amount) had actually been recorded first.
 * Shared by every FIRC/exchange-rate/INR-actual handler below.
 */
function legAmountRecorded(paymentStatus, leg) {
  return !!paymentStatus && paymentStatus[`${leg}_amount`] !== null && paymentStatus[`${leg}_amount`] !== undefined;
}

async function recordAdvanceInrActual(req, res) {
  const orderId = parseInt(req.params.id, 10);
  const user = req.user;
  const amount = parseFloat(req.body.advance_inr_actual || 0);
  if (!(amount > 0)) {
    flash.set(req, 'error', 'Enter the actual INR amount credited to the bank.');
    res.redirect(`/orders/${orderId}`);
    return;
  }
  const paymentStatus = await orderPaymentStatusRepository.find(orderId);
  if (!legAmountRecorded(paymentStatus, 'advance')) {
    flash.set(req, 'error', 'Record the advance payment itself before entering its INR actual amount.');
    res.redirect(`/orders/${orderId}`);
    return;
  }
  if (!(await caFyLockGuard.allow(req, paymentStatus.advance_cleared_at ?? null, 'order_payment_status', orderId, 'advance_inr_actual'))) {
    res.redirect(`/orders/${orderId}`);
    return;
  }
  await orderPaymentStatusRepository.setAdvanceInrActual(orderId, amount, user.id);
  await auditLogRepository.log(user.id, 'CA_INR_ACTUAL_RECORDED', 'order_payment_status', orderId, 'advance_inr_actual', null, String(amount));
  flash.set(req, 'success', 'Advance INR actual amount recorded.');
  res.redirect(`/orders/${orderId}`);
}

async function deleteAdvanceInrActual(req, res) {
  const orderId = parseInt(req.params.id, 10);
  const user = req.user;
  // QA Round 6, R6-N04: nothing to remove is not a removal.
  if ((((await orderPaymentStatusRepository.find(orderId)) || {}).advance_inr_actual ?? null) === null) {
    flash.set(req, 'error', 'No advance INR actual amount is recorded on this order — nothing was removed.');
    res.redirect(`/orders/${orderId}`);
    return;
  }
  if (!(await caFyLockGuard.allow(req, ((await orderPaymentStatusRepository.find(orderId)) || {}).advance_cleared_at ?? null, 'order_payment_status', orderId, 'advance_inr_actual'))) {
    res.redirect(`/orders/${orderId}`);
    return;
  }
  await orderPaymentStatusRepository.clearAdvanceInrActual(orderId);
  await auditLogRepository.log(user.id, 'CA_INR_ACTUAL_DELETED', 'order_payment_status', orderId, 'advance_inr_actual');
  flash.set(req, 'success', 'Advance INR actual amount removed.');
  res.redirect(`/orders/${orderId}`);
}

async function recordBalanceInrActual(req, res) {
  const orderId = parseInt(req.params.id, 10);
  const user = req.user;
  const amount = parseFloat(req.body.balance_inr_actual || 0);
  if (!(amount > 0)) {
    flash.set(req, 'error', 'Enter the actual INR amount credited to the bank.');
    res.redirect(`/orders/${orderId}`);
    return;
  }
  const paymentStatus = await orderPaymentStatusRepository.find(orderId);
  if (!legAmountRecorded(paymentStatus, 'balance')) {
    flash.set(req, 'error', 'Record the balance payment itself before entering its INR actual amount.');
    res.redirect(`/orders/${orderId}`);
    return;
  }
  if (!(await caFyLockGuard.allow(req, paymentStatus.balance_cleared_at ?? null, 'order_payment_status', orderId, 'balance_inr_actual'))) {
    res.redirect(`/orders/${orderId}`);
    return;
  }
  await orderPaymentStatusRepository.setBalanceInrActual(orderId, amount, user.id);
  await auditLogRepository.log(user.id, 'CA_INR_ACTUAL_RECORDED', 'order_payment_status', orderId, 'balance_inr_actual', null, String(amount));
  flash.set(req, 'success', 'Balance INR actual amount recorded.');
  res.redirect(`/orders/${orderId}`);
}

async function deleteBalanceInrActual(req, res) {
  const orderId = parseInt(req.params.id, 10);
  const user = req.user;
  // QA Round 6, R6-N04: nothing to remove is not a removal.
  if ((((await orderPaymentStatusRepository.find(orderId)) || {}).balance_inr_actual ?? null) === null) {
    flash.set(req, 'error', 'No balance INR actual amount is recorded on this order — nothing was removed.');
    res.redirect(`/orders/${orderId}`);
    return;
  }
  if (!(await caFyLockGuard.allow(req, ((await orderPaymentStatusRepository.find(orderId)) || {}).balance_cleared_at ?? null, 'order_payment_status', orderId, 'balance_inr_actual'))) {
    res.redirect(`/orders/${orderId}`);
    return;
  }
  await orderPaymentStatusRepository.clearBalanceInrActual(orderId);
  await auditLogRepository.log(user.id, 'CA_INR_ACTUAL_DELETED', 'order_payment_status', orderId, 'balance_inr_actual');
  flash.set(req, 'success', 'Balance INR actual amount removed.');
  res.redirect(`/orders/${orderId}`);
}

async function recordFreightInrActual(req, res) {
  const orderId = parseInt(req.params.id, 10);
  const user = req.user;
  const amount = parseFloat(req.body.freight_inr_actual || 0);
  if (!(amount > 0)) {
    flash.set(req, 'error', 'Enter the actual INR amount credited to the bank.');
    res.redirect(`/orders/${orderId}`);
    return;
  }
  const paymentStatus = await orderPaymentStatusRepository.find(orderId);
  if (!legAmountRecorded(paymentStatus, 'freight')) {
    flash.set(req, 'error', 'Record the freight payment itself before entering its INR actual amount.');
    res.redirect(`/orders/${orderId}`);
    return;
  }
  if (!(await caFyLockGuard.allow(req, paymentStatus.freight_cleared_at ?? null, 'order_payment_status', orderId, 'freight_inr_actual'))) {
    res.redirect(`/orders/${orderId}`);
    return;
  }
  await orderPaymentStatusRepository.setFreightInrActual(orderId, amount, user.id);
  await auditLogRepository.log(user.id, 'CA_INR_ACTUAL_RECORDED', 'order_payment_status', orderId, 'freight_inr_actual', null, String(amount));
  flash.set(req, 'success', 'Freight INR actual amount recorded.');
  res.redirect(`/orders/${orderId}`);
}

async function deleteFreightInrActual(req, res) {
  const orderId = parseInt(req.params.id, 10);
  const user = req.user;
  // QA Round 6, R6-N04: nothing to remove is not a removal.
  if ((((await orderPaymentStatusRepository.find(orderId)) || {}).freight_inr_actual ?? null) === null) {
    flash.set(req, 'error', 'No freight INR actual amount is recorded on this order — nothing was removed.');
    res.redirect(`/orders/${orderId}`);
    return;
  }
  if (!(await caFyLockGuard.allow(req, ((await orderPaymentStatusRepository.find(orderId)) || {}).freight_cleared_at ?? null, 'order_payment_status', orderId, 'freight_inr_actual'))) {
    res.redirect(`/orders/${orderId}`);
    return;
  }
  await orderPaymentStatusRepository.clearFreightInrActual(orderId);
  await auditLogRepository.log(user.id, 'CA_INR_ACTUAL_DELETED', 'order_payment_status', orderId, 'freight_inr_actual');
  flash.set(req, 'success', 'Freight INR actual amount removed.');
  res.redirect(`/orders/${orderId}`);
}

// ----------------------------------------------------------------
// CA / Accounting module (Phase 2, Batch 3 #3) — exchange rate, one per
// settlement leg (advance/balance/freight), for the register's forex
// gain/loss column — each leg can genuinely clear on a different date
// with a different market rate, so a single order-wide rate (the
// original Phase 2 design) overstated/understated gain/loss for
// whichever leg didn't match it. Same inr_actual_edit gating as Phase 1.
// ----------------------------------------------------------------

async function recordLegExchangeRate(req, res, leg) {
  const orderId = parseInt(req.params.id, 10);
  const user = req.user;
  const rate = parseFloat(req.body[`${leg}_exchange_rate`] || 0);
  if (!(rate > 0)) {
    flash.set(req, 'error', 'Enter the exchange rate for this leg.');
    res.redirect(`/orders/${orderId}`);
    return;
  }
  const rateError = fieldValidator.exchangeRate(rate);
  if (rateError) {
    flash.set(req, 'error', rateError);
    res.redirect(`/orders/${orderId}`);
    return;
  }
  const ops = await orderPaymentStatusRepository.find(orderId);
  if (!legAmountRecorded(ops, leg)) {
    flash.set(req, 'error', `Record the ${leg} payment itself before entering its exchange rate.`);
    res.redirect(`/orders/${orderId}`);
    return;
  }
  if (!(await caFyLockGuard.allow(req, ops[`${leg}_cleared_at`] ?? null, 'order_payment_status', orderId, `${leg}_exchange_rate`))) {
    res.redirect(`/orders/${orderId}`);
    return;
  }
  // Owner decision (2026-10-26, t4): the rate is recorded together with the
  // remittance; changing it afterwards is a correction of a typing mistake
  // and needs a reason, kept in the audit log.
  const previous = ops[`${leg}_exchange_rate`] ?? null;
  const reason = str(req.body.correction_reason).trim();
  if (previous !== null) {
    const error = reasonValidator.check(reason);
    if (error !== null) {
      flash.set(req, 'error', `Correcting a recorded exchange rate needs a reason. ${error}`);
      res.redirect(`/orders/${orderId}`);
      return;
    }
  }
  await orderPaymentStatusRepository.setLegExchangeRate(orderId, leg, rate, user.id);
  await auditLogRepository.log(user.id, previous !== null ? 'CA_EXCHANGE_RATE_CORRECTED' : 'CA_EXCHANGE_RATE_RECORDED', 'order_payment_status', orderId, `${leg}_exchange_rate`, previous !== null ? String(previous) : null, String(rate), previous !== null ? reason : null);
  flash.set(req, 'success', `${leg.charAt(0).toUpperCase()}${leg.slice(1)} exchange rate ${previous !== null ? 'corrected' : 'recorded'}.`);
  res.redirect(`/orders/${orderId}`);
}

async function recordAdvanceExchangeRate(req, res) {
  await recordLegExchangeRate(req, res, 'advance');
}

async function recordBalanceExchangeRate(req, res) {
  await recordLegExchangeRate(req, res, 'balance');
}

async function recordFreightExchangeRate(req, res) {
  await recordLegExchangeRate(req, res, 'freight');
}

async function recordAdvanceFirc(req, res) {
  const orderId = parseInt(req.params.id, 10);
  const user = req.user;
  const reference = str(req.body.advance_firc_reference);
  if (!reference) {
    flash.set(req, 'error', 'Enter the FIRC/eBRC reference.');
    res.redirect(`/orders/${orderId}`);
    return;
  }
  const paymentStatus = await orderPaymentStatusRepository.find(orderId);
  if (!legAmountRecorded(paymentStatus, 'advance')) {
    flash.set(req, 'error', 'Record the advance payment itself before entering its FIRC/eBRC reference.');
    res.redirect(`/orders/${orderId}`);
    return;
  }
  if (!(await caFyLockGuard.allow(req, paymentStatus.advance_cleared_at ?? null, 'order_payment_status', orderId, 'advance_firc_reference'))) {
    res.redirect(`/orders/${orderId}`);
    return;
  }
  const receivedAt = str(req.body.advance_firc_received_at) || todayYmd();
  await orderPaymentStatusRepository.setAdvanceFirc(orderId, reference, receivedAt);
  await auditLogRepository.log(user.id, 'CA_FIRC_RECORDED', 'order_payment_status', orderId, 'advance_firc_reference', null, reference);
  flash.set(req, 'success', 'Advance FIRC/eBRC reference recorded.');
  res.redirect(`/orders/${orderId}`);
}

async function recordBalanceFirc(req, res) {
  const orderId = parseInt(req.params.id, 10);
  const user = req.user;
  const reference = str(req.body.balance_firc_reference);
  if (!reference) {
    flash.set(req, 'error', 'Enter the FIRC/eBRC reference.');
    res.redirect(`/orders/${orderId}`);
    return;
  }
  const paymentStatus = await orderPaymentStatusRepository.find(orderId);
  if (!legAmountRecorded(paymentStatus, 'balance')) {
    flash.set(req, 'error', 'Record the balance payment itself before entering its FIRC/eBRC reference.');
    res.redirect(`/orders/${orderId}`);
    return;
  }
  if (!(await caFyLockGuard.allow(req, paymentStatus.balance_cleared_at ?? null, 'order_payment_status', orderId, 'balance_firc_reference'))) {
    res.redirect(`/orders/${orderId}`);
    return;
  }
  const receivedAt = str(req.body.balance_firc_received_at) || todayYmd();
  await orderPaymentStatusRepository.setBalanceFirc(orderId, reference, receivedAt);
  await auditLogRepository.log(user.id, 'CA_FIRC_RECORDED', 'order_payment_status', orderId, 'balance_firc_reference', null, reference);
  flash.set(req, 'success', 'Balance FIRC/eBRC reference recorded.');
  res.redirect(`/orders/${orderId}`);
}

async function recordFreightFirc(req, res) {
  const orderId = parseInt(req.params.id, 10);
  const user = req.user;
  const reference = str(req.body.freight_firc_reference);
  if (!reference) {
    flash.set(req, 'error', 'Enter the FIRC/eBRC reference.');
    res.redirect(`/orders/${orderId}`);
    return;
  }
  const paymentStatus = await orderPaymentStatusRepository.find(orderId);
  if (!legAmountRecorded(paymentStatus, 'freight')) {
    flash.set(req, 'error', 'Record the freight payment itself before entering its FIRC/eBRC reference.');
    res.redirect(`/orders/${orderId}`);
    return;
  }
  if (!(await caFyLockGuard.allow(req, paymentStatus.freight_cleared_at ?? null, 'order_payment_status', orderId, 'freight_firc_reference'))) {
    res.redirect(`/orders/${orderId}`);
    return;
  }
  const receivedAt = str(req.body.freight_firc_received_at) || todayYmd();
  await orderPaymentStatusRepository.setFreightFirc(orderId, reference, receivedAt);
  await auditLogRepository.log(user.id, 'CA_FIRC_RECORDED', 'order_payment_status', orderId, 'freight_firc_reference', null, reference);
  flash.set(req, 'success', 'Freight FIRC/eBRC reference recorded.');
  res.redirect(`/orders/${orderId}`);
}

/**
 * Order-page polish round: all four BL-originals/endorsement actions
 * below (Stage 9 — "COO received + BL originals endorsed", per
 * stageGateService's own docblock) had no stage check at all — a
 * direct POST with just manage_shipping could record/endorse BL
 * originals on an order still at Stage 1. Same isUnlocked(9) guard
 * closeOrder() already requires further down this file.
 */
async function recordBlOriginalsReceived(req, res) {
  const orderId = parseInt(req.params.id, 10);
  if (!(await stageGateService.isUnlocked(orderId, 9))) {
    flash.set(req, 'error', 'Stage 9 has not been unlocked for this order yet — complete Stage 8 first.');
    res.redirect(`/orders/${orderId}`);
    return;
  }
  // QA Round 8, R8-N13: a whole number 1-10, never silently 3.
  const raw = String((req.body || {}).bl_originals_count ?? '').trim();
  if (!/^\d{1,2}$/.test(raw) || Number(raw) < 1 || Number(raw) > 10) {
    flash.set(req, 'error', 'Enter how many original BL copies were received (1 to 10).');
    res.redirect(`/orders/${orderId}`);
    return;
  }
  const count = Number(raw);
  await orderShippingRepository.recordBlOriginalsReceived(orderId, count);
  // External QA report N-08: this action never reached the audit log,
  // so it never notified anyone either.
  await auditLogRepository.log(req.user.id, 'ORDER_BL_ORIGINALS_RECEIVED', 'order_shipping', orderId, 'bl_originals_received_count', null, String(count));
  flash.set(req, 'success', 'Original BL copies recorded as received from CHA.');
  res.redirect(`/orders/${orderId}`);
}

/** Order-page polish round: same missing isUnlocked(9) gate — see recordBlOriginalsReceived()'s docblock above. */
async function recordBlEndorsed(req, res) {
  const orderId = parseInt(req.params.id, 10);
  const user = req.user;
  if (!(await stageGateService.isUnlocked(orderId, 9))) {
    flash.set(req, 'error', 'Stage 9 has not been unlocked for this order yet — complete Stage 8 first.');
    res.redirect(`/orders/${orderId}`);
    return;
  }
  await orderShippingRepository.recordBlEndorsed(orderId, user.id);
  // External QA report N-08: this action never reached the audit log,
  // so it never notified anyone either.
  await auditLogRepository.log(user.id, 'ORDER_BL_ENDORSED', 'order_shipping', orderId, null, null, null);
  flash.set(req, 'success', 'Original BLs marked as endorsed by NexaCrest.');
  res.redirect(`/orders/${orderId}`);
}

/**
 * docs/schema.sql Section BC — the CRUD save behind the BL Endorsement
 * print feature. Pre-fills onto order_shipping's own vessel_name/
 * voyage_number/bl_number when the form is first shown (see the view),
 * but what's actually generated always reads from this independently-
 * editable row, never back from order_shipping.
 */
/** Order-page polish round: same missing isUnlocked(9) gate — see recordBlOriginalsReceived()'s docblock above. */
async function saveBlEndorsement(req, res) {
  const orderId = parseInt(req.params.id, 10);
  const user = req.user;
  if (!(await stageGateService.isUnlocked(orderId, 9))) {
    flash.set(req, 'error', 'Stage 9 has not been unlocked for this order yet — complete Stage 8 first.');
    res.redirect(`/orders/${orderId}`);
    return;
  }
  await orderBlEndorsementRepository.upsert(
    orderId,
    {
      bl_number: String(req.body.bl_number || '').trim() || null,
      vessel_voyage: String(req.body.vessel_voyage || '').trim() || null,
      port_of_loading: String(req.body.port_of_loading || '').trim() || null,
      port_of_discharge: String(req.body.port_of_discharge || '').trim() || null,
      date_of_endorsement: String(req.body.date_of_endorsement || '').trim() || null,
    },
    user.id
  );
  // External QA report N-08: this action never reached the audit log,
  // so it never notified anyone either.
  await auditLogRepository.log(user.id, 'ORDER_BL_ENDORSEMENT_SAVED', 'order_bl_endorsements', orderId, null, null, null);
  flash.set(req, 'success', 'BL Endorsement details saved.');
  res.redirect(`/orders/${orderId}`);
}

/** Order-page polish round: same missing isUnlocked(9) gate — see recordBlOriginalsReceived()'s docblock above. */
async function generateBlEndorsement(req, res) {
  const orderId = parseInt(req.params.id, 10);
  const user = req.user;
  if (!(await stageGateService.isUnlocked(orderId, 9))) {
    flash.set(req, 'error', 'Stage 9 has not been unlocked for this order yet — complete Stage 8 first.');
    res.redirect(`/orders/${orderId}`);
    return;
  }
  try {
    await documentGenerationService.generateBlEndorsement(orderId, user.id);
    // External QA report N-08: this action never reached the audit
    // log, so it never notified anyone either.
    await auditLogRepository.log(user.id, 'ORDER_BL_ENDORSEMENT_GENERATED', 'orders', orderId, null, null, null);
    flash.set(req, 'success', 'BL Endorsement generated — print it and physically endorse all 3 original BLs.');
  } catch (err) {
    flash.setErrorFromException(req, err);
  }
  res.redirect(`/orders/${orderId}`);
}

/** Stage 9 gate: COO received, BL originals endorsed, complete document set couriered to buyer -> order closed. */
/**
 * 90-item backlog Phase 6 Item 3 — BLI + COOPREP are now a real,
 * server-side hard gate (see documentGenerationService.closureBlockedBy()'s
 * docblock for why this applies unconditionally, dispute or not). The
 * one deliberately narrow escape hatch mirrors every other locked-data
 * override in this controller: edit_locked_data permission (Super Admin
 * bypasses automatically) plus a mandatory reason, both re-checked here
 * rather than trusted from the form.
 */
/**
 * QA batch 4, ORD-14 (owner decision 5 Nov 2026): what is still missing on the original BLs before the
 * order can be closed (step 11a received from the CHA, then endorsed). Port of OrderController::blOriginalsMissing.
 */
async function blOriginalsMissing(orderId) {
  const shipping = (await orderShippingRepository.find(orderId)) || {};
  const missing = [];
  if (!shipping.bl_originals_received_at) {
    missing.push('record the original BLs received from the CHA (step 11a)');
  }
  if (!shipping.bl_endorsed_at) {
    missing.push('mark the original BLs endorsed');
  }
  return missing;
}

async function closeOrder(req, res) {
  const orderId = parseInt(req.params.id, 10);
  const user = req.user;
  if (!(await stageGateService.isUnlocked(orderId, 9))) {
    flash.set(req, 'error', 'Stage 9 has not been unlocked for this order yet — complete Stage 8 first.');
    res.redirect(`/orders/${orderId}`);
    return;
  }

  const overrideRequested = !!req.body.override_gate;
  const overrideReason = str(req.body.override_reason).trim();
  let allowOverride = false;
  if (overrideRequested) {
    if (!req.permissions || !req.permissions.edit_locked_data) {
      flash.set(req, 'error', 'You do not have permission to override the closure document requirement.');
      res.redirect(`/orders/${orderId}`);
      return;
    }
    if (overrideReason.length < 10) {
      flash.set(req, 'error', 'A reason (at least 10 characters) is required to close an order without both required documents approved.');
      res.redirect(`/orders/${orderId}`);
      return;
    }
    allowOverride = true;
  }

  if (!allowOverride) {
    const blockedBy = await documentGenerationService.closureBlockedBy(orderId);
    if (blockedBy.length > 0) {
      flash.set(req, 'error', `Before closing: generate and get approval for ${blockedBy.join(' and ')}. A user with the "Override locked data" permission can force this through with a reason if absolutely necessary.`);
      res.redirect(`/orders/${orderId}`);
      return;
    }
    // QA batch 4, ORD-14 (owner decision 5 Nov 2026): the original BLs must be received from the CHA and endorsed.
    const blMissing = await blOriginalsMissing(orderId);
    if (blMissing.length > 0) {
      flash.set(req, 'error', `Before closing: ${blMissing.join(' and ')}. A user with the "Override locked data" permission can force this through with a reason if absolutely necessary.`);
      res.redirect(`/orders/${orderId}`);
      return;
    }
  }

  const trackingNumber = str(req.body.courier_tracking_number);
  if (trackingNumber === '') {
    flash.set(req, 'error', 'Courier tracking number is required to close the order.');
    res.redirect(`/orders/${orderId}`);
    return;
  }
  // Owner request (3 Nov 2026): the courier charges go in with the tracking number — booked as an order cost now.
  const courierCharges = courierChargesService.parse(req.body);
  if (typeof courierCharges === 'string') {
    flash.set(req, 'error', courierCharges);
    res.redirect(`/orders/${orderId}#step-11g-close-order`);
    return;
  }
  await orderShippingRepository.recordCourierSent(orderId, trackingNumber);
  await stageGateService.passAndUnlockNext(orderId, 9, user.id);
  await orderRepository.markShippedDocsSent(orderId);
  if (courierCharges !== null) {
    await courierChargesService.book((await orderRepository.find(orderId)) || {}, orderId, courierCharges, trackingNumber, user.id);
  }
  if (allowOverride) {
    await auditLogRepository.log(user.id, 'CLOSE_ORDER_DOCUMENT_GATE_OVERRIDE', 'orders', orderId, 'status', null, 'shipped_docs_sent', overrideReason);
  }
  flash.set(req, 'success', `Documents sent to buyer (tracking: ${trackingNumber}) — this order now shows as done to the client. Apply for any government export benefits, then use "Mark Fully Settled" below once there's nothing left outstanding.`);
  res.redirect(`/orders/${orderId}`);
}

/**
 * docs/schema.sql Section BU — export process step 11e, the real final
 * lock. Only reachable from 'shipped_docs_sent' (documents must already
 * be out — see closeOrder() above). Blocks on any government export
 * benefit claim linked to this order that's still awaiting receipt
 * (step 11d: "once we receive the benefits — record in system — then
 * we mark the order a complete close"), with the same edit_locked_data
 * + reason escape hatch as the closeOrder() document-gate override, for
 * the rare case a benefit genuinely never arrives and the order needs
 * closing anyway.
 */
async function markFullySettled(req, res) {
  const orderId = parseInt(req.params.id, 10);
  const user = req.user;
  const order = await orderRepository.find(orderId);
  if (!order) {
    res.status(404).send('Order not found.');
    return;
  }
  if (order.status !== 'shipped_docs_sent') {
    flash.set(req, 'error', 'This order must be in "Documents Sent" status (closeOrder, Stage 9) before it can be marked fully settled.');
    res.redirect(`/orders/${orderId}`);
    return;
  }

  const overrideRequested = !!req.body.override_gate;
  const overrideReason = str(req.body.override_reason).trim();
  let allowOverride = false;
  if (overrideRequested) {
    if (!req.permissions || !req.permissions.edit_locked_data) {
      flash.set(req, 'error', 'You do not have permission to override the outstanding-benefits requirement.');
      res.redirect(`/orders/${orderId}`);
      return;
    }
    if (overrideReason.length < 10) {
      flash.set(req, 'error', 'A reason (at least 10 characters) is required to fully settle an order with a benefit claim still outstanding.');
      res.redirect(`/orders/${orderId}`);
      return;
    }
    allowOverride = true;
  }

  if (!allowOverride) {
    // Owner decision (2026-10-27): Step 13g — every eligible scheme
    // received, or skipped with a reason (a skipped scheme's open claim no
    // longer blocks).
    const benefits = await benefitSettlementService.state(orderId);
    if (benefits.waiting.length > 0) {
      flash.set(req, 'error', `This order has a government export benefit claim still awaiting receipt (${benefits.waiting.join(', ')}) — record it as received in Step 13g, or skip it there with a reason. A user with the "Override locked data" permission can also force this through with a reason if absolutely necessary.`);
      res.redirect(`/orders/${orderId}#step-13g-benefits`);
      return;
    }

    const complianceTasks = await orderComplianceTaskRepository.forOrder(orderId);
    const outstandingComplianceTasks = complianceTasks.filter((ct) => ct.status === 'not_started' || ct.status === 'pending_approval');
    if (outstandingComplianceTasks.length > 0) {
      flash.set(req, 'error', 'This order still has an unresolved Compliance Checklist task — approve or mark it Not Applicable (with a reason) first, or a user with the "Override locked data" permission can force this through with a reason if absolutely necessary.');
      res.redirect(`/orders/${orderId}#compliance-checklist`);
      return;
    }

    const exportBenefitSchemes = await orderExportBenefitSchemeRepository.forOrder(orderId);
    const pendingExportBenefitSchemes = exportBenefitSchemes.filter((s) => s.status === 'pending');
    if (pendingExportBenefitSchemes.length > 0) {
      flash.set(req, 'error', 'This order still has a government export-benefit scheme with no eligibility decision — mark it Eligible or Not Eligible first, or a user with the "Override locked data" permission can force this through with a reason if absolutely necessary.');
      res.redirect(`/orders/${orderId}#order-financials`);
      return;
    }

    if (benefits.unclaimed.length > 0) {
      flash.set(req, 'error', `An eligible government export benefit has not been claimed yet (${benefits.unclaimed.join(', ')}) — record the claim and the money received in Step 13g, or skip it there with a reason. A user with the "Override locked data" permission can also force this through with a reason if absolutely necessary.`);
      res.redirect(`/orders/${orderId}#step-13g-benefits`);
      return;
    }
  }

  await orderRepository.markComplete(orderId);
  await auditLogRepository.log(user.id, 'ORDER_FULLY_SETTLED', 'orders', orderId, 'status', 'shipped_docs_sent', 'complete', allowOverride ? overrideReason : null);
  flash.set(req, 'success', 'Order fully settled and closed.');
  // Owner decision (2026-10-28): every settled order gets its final
  // CAFIN automatically — all payments, bills, expenses and benefits
  // are final by now. Never blocks settlement: if it fails, staff
  // are told to generate it from the CAFIN box.
  try {
    const cafin = await documentGenerationService.generateCaInternalAnnexure(orderId, user.id);
    await auditLogRepository.log(user.id, 'CA_INTERNAL_DOC_AUTO_GENERATED', 'orders', orderId, 'document_reference', null, cafin.document_reference, 'Generated automatically when the order was fully settled');
    flash.set(req, 'success', `Final internal financial annexure generated automatically: ${cafin.document_reference}.`);
  } catch (e) {
    console.error(`[CAFIN AUTO-GENERATION FAILED] order=${orderId} — ${e && e.message}`);
    flash.set(req, 'warning', 'The order is settled, but the internal financial annexure (CAFIN) could not be generated automatically — generate it from the CAFIN box at the top of the order.');
  }
  res.redirect(`/orders/${orderId}`);
}

/**
 * Compliance/pre-closure task checklist (docs/schema.sql Section AR) —
 * "the person who has permission to close the order must able to see this
 * otherwise no meaning for this." Gated on close_orders, same as the view
 * itself; re-checked here (not just route-level/UI-level) per the existing
 * defense-in-depth convention (see wetSignatureGuardService).
 */
async function updateComplianceTask(req, res) {
  const orderId = parseInt(req.params.id, 10);
  const user = req.user;
  const respond = (ok, message) => {
    flash.set(req, ok ? 'success' : 'error', message);
    res.redirect(`/orders/${orderId}#compliance-checklist`);
  };
  if (!req.permissions || !req.permissions.manage_compliance_checklist) { // D-226: split out of close_orders
    respond(false, 'You do not have permission to update the compliance checklist.');
    return;
  }

  // Owner request (2026-10-26, t4): one Save button per checklist card
  // posts every row as tasks[i][...]; each row lands in its own task.
  if (req.body.tasks && typeof req.body.tasks === 'object') {
    await saveComplianceChecklist(req, res, orderId, user, Object.values(req.body.tasks), str(req.body.phase));
    return;
  }

  const taskTypeId = parseInt(req.body.task_type_id, 10) || 0;
  const status = str(req.body.status);
  if (taskTypeId <= 0 || !Object.prototype.hasOwnProperty.call(orderComplianceTaskRepository.STATUSES, status)) {
    respond(false, 'Select a valid compliance task and status.');
    return;
  }

  const skipReason = str(req.body.skip_reason);
  if (status === 'skipped' && skipReason === '') {
    respond(false, 'A reason is required to mark a compliance task as not applicable/skipped.');
    return;
  }

  await orderComplianceTaskRepository.setStatus(orderId, taskTypeId, status, status === 'skipped' ? skipReason : null, user.id);
  await auditLogRepository.log(user.id, 'COMPLIANCE_TASK_STATUS_UPDATED', 'orders', orderId, `compliance_task:${taskTypeId}`, null, status, status === 'skipped' ? skipReason : null);
  respond(true, `Saved — ${orderComplianceTaskRepository.STATUSES[status]}.`);

}

/**
 * Saves a whole compliance checklist card at once. All-or-nothing: if any
 * row is invalid (unknown status, or Skipped without a reason) nothing is
 * written. Only rows whose status or reason changed are updated, so
 * untouched rows keep their resolved-by stamp.
 */
async function saveComplianceChecklist(req, res, orderId, user, rows, phase) {
  const anchor = phase === 'shipment' ? 'compliance-checklist-shipment' : 'compliance-checklist';
  const fail = (message) => {
    flash.set(req, 'error', message);
    res.redirect(`/orders/${orderId}#${anchor}`);
  };
  const current = new Map();
  for (const ct of await orderComplianceTaskRepository.forOrder(orderId)) {
    current.set(Number(ct.task_type_id), ct);
  }

  const changes = [];
  for (const row of rows) {
    const taskTypeId = parseInt((row || {}).task_type_id, 10) || 0;
    const status = str(row.status);
    let reason = str(row.skip_reason).trim();
    if (!current.has(taskTypeId) || !Object.prototype.hasOwnProperty.call(orderComplianceTaskRepository.STATUSES, status)) {
      fail('Select a valid status for every compliance task.');
      return;
    }
    if (status === 'skipped' && reason.length < reasonValidator.MIN_LENGTH) {
      fail(`"${current.get(taskTypeId).task_type_name}" is marked Skipped — give a reason of at least ${reasonValidator.MIN_LENGTH} characters. Nothing was saved.`);
      return;
    }
    reason = status === 'skipped' ? reason : null;
    const before = current.get(taskTypeId);
    if (before.status !== status || (status === 'skipped' && String(before.skip_reason || '') !== reason)) {
      changes.push([taskTypeId, before.status, status, reason]);
    }
  }

  for (const [taskTypeId, from, status, reason] of changes) {
    await orderComplianceTaskRepository.setStatus(orderId, taskTypeId, status, reason, user.id);
    await auditLogRepository.log(user.id, 'COMPLIANCE_TASK_STATUS_UPDATED', 'orders', orderId, `compliance_task:${taskTypeId}`, from, status, reason);
  }
  flash.set(req, 'success', changes.length === 0 ? 'Nothing changed on the checklist.' : `Checklist saved — ${changes.length} task(s) updated.`);
  res.redirect(`/orders/${orderId}#${anchor}`);
}

/**
 * Repeat-order shortcut: skips every currently-outstanding (not yet
 * approved/skipped) compliance task on this order in one submit, with
 * one shared reason — the same deliberate "skipped requires a reason"
 * rule as a single task, just applied to the whole remaining set at
 * once instead of clicking through each one.
 */
async function markAllComplianceTasksNotApplicable(req, res) {
  const orderId = parseInt(req.params.id, 10);
  const user = req.user;
  if (!req.permissions || !req.permissions.manage_compliance_checklist) { // D-226
    flash.set(req, 'error', 'You do not have permission to update the compliance checklist.');
    res.redirect(`/orders/${orderId}`);
    return;
  }

  const skipReason = str(req.body.skip_reason).trim();
  if (skipReason === '') {
    flash.set(req, 'error', 'A reason is required to mark the remaining compliance tasks Not Applicable.');
    res.redirect(`/orders/${orderId}#compliance-checklist`);
    return;
  }

  // Each checklist card (Step 7 / Step 10) offers this for its own phase.
  const phase = str(req.body.phase);
  const tasks = await orderComplianceTaskRepository.forOrder(orderId);
  const outstanding = tasks.filter((ct) => (ct.status === 'not_started' || ct.status === 'pending_approval')
    && (phase === '' || ct.phase === phase));
  for (const ct of outstanding) {
    await orderComplianceTaskRepository.setStatus(orderId, ct.task_type_id, 'skipped', skipReason, user.id);
    await auditLogRepository.log(user.id, 'COMPLIANCE_TASK_STATUS_UPDATED', 'orders', orderId, `compliance_task:${ct.task_type_id}`, ct.status, 'skipped', skipReason);
  }
  flash.set(req, 'success', `${outstanding.length} outstanding compliance task(s) marked Not Applicable.`);
  res.redirect(`/orders/${orderId}#compliance-checklist`);
}

/**
 * Spec Section 13 — "Stage/lock/order status flags" is explicitly named as
 * an Admin-editable field, distinct from the normal stage-gate progression
 * (stageGateService) which is the non-override path every order takes.
 * This is the escape hatch for a genuinely wrong status/lock flag — reason
 * mandatory, logged with old/new value.
 */
async function overrideStatusLock(req, res) {
  const orderId = parseInt(req.params.id, 10);
  const order = await orderRepository.find(orderId);
  if (!order) {
    res.status(404).send('Order not found.');
    return;
  }

  const user = req.user;
  const newStatus = String(req.body.status || '');
  const newIsLocked = req.body.is_locked !== undefined;
  const reason = str(req.body.reason);

  if (!['active', 'shipped_docs_sent', 'complete', 'disputed', 'lost', 'cancelled'].includes(newStatus)) {
    flash.set(req, 'error', 'Invalid status value.');
    res.redirect(`/orders/${orderId}`);
    return;
  }

  const oldIsLocked = !!order.is_locked;
  if (newStatus === order.status && newIsLocked === oldIsLocked) {
    flash.set(req, 'success', 'No change was made.');
    res.redirect(`/orders/${orderId}`);
    return;
  }
  const reasonError = reasonValidator.check(reason);
  if (reasonError) {
    flash.set(req, 'error', reasonError);
    res.redirect(`/orders/${orderId}`);
    return;
  }

  await adminOverrideRepository.updateOrderStatusLock(orderId, newStatus, newIsLocked);
  if (newStatus !== order.status) {
    await auditLogRepository.log(user.id, 'FIELD_EDIT', 'orders', orderId, 'status', order.status, newStatus, reason);
  }
  if (newIsLocked !== oldIsLocked) {
    await auditLogRepository.log(user.id, 'LOCK_OVERRIDE', 'orders', orderId, 'is_locked', oldIsLocked ? '1' : '0', newIsLocked ? '1' : '0', reason);
  }
  flash.set(req, 'success', 'Order status/lock overridden.');
  res.redirect(`/orders/${orderId}`);
}

/**
 * Added 2026-09-19 — reporting had no way to distinguish "still in play"
 * from "buyer walked away" (spec items #7/#10, "quotation/PI lost").
 * Reason is mandatory and audit-logged, same pattern as every other
 * override action in this file; the order locks the same way closeOrder()
 * locks a completed one. Reversing a wrong "lost" call goes through the
 * existing overrideStatusLock() escape hatch above (now that 'lost' is in
 * its allowed-status whitelist) rather than a second bespoke action.
 */
async function markLost(req, res) {
  const orderId = parseInt(req.params.id, 10);
  const user = req.user;
  const order = await orderRepository.find(orderId);
  if (!order) {
    res.status(404).send('Order not found.');
    return;
  }
  // Owner decision D-394: the refusal rules and the write live in orderLostService, shared with the
  // daily quick-quote prospect expiry (never closes an order this would refuse).
  const orderLostService = require('../services/orderLostService');
  const refusal = await orderLostService.refusal(order);
  if (refusal) {
    flash.set(req, 'error', refusal);
    res.redirect(`/orders/${orderId}`);
    return;
  }
  const reason = str(req.body.reason);
  const reasonError = reasonValidator.check(reason);
  if (reasonError) {
    flash.set(req, 'error', reasonError);
    res.redirect(`/orders/${orderId}`);
    return;
  }

  // Owner decision D-378: the optional lost category, saved only when it is one of the listed values.
  const category = String((req.body && req.body.lost_category) ?? '');
  const known = Object.prototype.hasOwnProperty.call(require('../services/salesTargetService').LOST_CATEGORIES, category);
  await orderLostService.markLost(orderId, reason, user.id, known ? category : null);
  flash.set(req, 'success', 'Order marked as lost.');
  res.redirect(`/orders/${orderId}`);
}

/**
 * External QA report M-09: "Formal order cancellation workflow (reason,
 * approval, money/refund handling, audit) distinct from 'mark lost'."
 * markLost() above only covers a pre-money walk-away (status must still
 * be 'active', no BL yet) — this covers cancelling an order that's
 * already further along. A request here never changes the order's own
 * status by itself; only approveCancellation() does, once a privileged
 * second person signs off (close_orders to request, edit_locked_data to
 * decide — same maker-checker separation as every other approval here).
 */
async function requestCancellation(req, res) {
  const orderId = parseInt(req.params.id, 10);
  const user = req.user;
  const order = await orderRepository.find(orderId);
  if (!order) {
    res.status(404).send('Order not found.');
    return;
  }
  if (['shipped_docs_sent', 'complete', 'lost', 'cancelled'].includes(order.status)) {
    flash.set(req, 'error', `An order that is already "${order.status}" cannot have a cancellation requested.`);
    res.redirect(`/orders/${orderId}`);
    return;
  }
  if (await orderCancellationRepository.findPendingForOrder(orderId)) {
    flash.set(req, 'error', 'This order already has a cancellation request awaiting a decision.');
    res.redirect(`/orders/${orderId}`);
    return;
  }
  const reason = str(req.body.reason);
  const reasonError = reasonValidator.check(reason);
  if (reasonError) {
    flash.set(req, 'error', reasonError);
    res.redirect(`/orders/${orderId}`);
    return;
  }

  const cancellationId = await orderCancellationRepository.create(orderId, reason, user.id);
  // External QA report N-07: nobody who can actually approve a
  // cancellation (edit_locked_data, the same tier the approval decision
  // itself is gated on) was ever told one was pending — only the
  // catch-all notification email below fired.
  for (const approverUserId of await permissionRepository.usersWithPermission('edit_locked_data')) {
    await notificationRepository.create(approverUserId, null, 'order_cancellation_requested', orderId, `Cancellation requested for order ${order.order_reference} — awaiting approval.`);
  }
  await auditLogRepository.log(user.id, 'ORDER_CANCELLATION_REQUESTED', 'order_cancellations', cancellationId, null, null, reason);
  // D-408 (owner 22 Nov 2026): land on the request box, which says plainly that it waits for approval.
  flash.set(req, 'success', 'Your cancellation request has been sent for approval. The order stays active until it is approved.');
  res.redirect(`/orders/${orderId}#cancellation-request`);
}

async function approveCancellation(req, res) {
  const orderId = parseInt(req.params.id, 10);
  const cancellationId = parseInt(req.params.cancellationId, 10);
  const user = req.user;
  const cancellation = await orderCancellationRepository.find(cancellationId);
  if (!cancellation || cancellation.order_id !== orderId || cancellation.status !== 'pending') {
    flash.set(req, 'error', 'That cancellation request is no longer pending.');
    res.redirect(`/orders/${orderId}`);
    return;
  }
  // QA-5 maker-checker: the person who requested the cancellation must
  // not also be the one who approves it, unless their role is ticked for
  // "cancellation" in Admin → Self-approval rules (QA Round 8, R8-N09 —
  // default MD + ED; no Super Admin exemption).
  const selfDecision = Number(cancellation.requested_by) === Number(user.id);
  if (selfDecision && !(await makerCheckerGuard.selfApprovalAllowed('cancellation', user.id))) {
    flash.set(req, 'error', 'You requested this cancellation — a different privileged person must approve it.');
    res.redirect(`/orders/${orderId}`);
    return;
  }

  // QA batch 2 (ORD-01): the request may be weeks old — only an order that is still running
  // (active or disputed) can be cancelled. A shipped, settled or lost order keeps its status.
  const freshOrder = await orderRepository.find(orderId);
  if (!freshOrder || !['active', 'disputed'].includes(freshOrder.status)) {
    flash.set(req, 'error', `This order is now "${freshOrder ? freshOrder.status : 'missing'}", so the cancellation can no longer be approved. Reject the request instead.`);
    res.redirect(`/orders/${orderId}`);
    return;
  }

  // QA batch 2 (ORD-03, rule D-212): a refund is "completed" only through Record refund paid, with the
  // date it left the bank and its bank reference. Approval records "pending" or "not applicable".
  let refundStatus = String(req.body.refund_status || 'not_applicable');
  if (refundStatus === 'completed') {
    flash.set(req, 'error', 'Approve with "Refund pending", then record the refund with the date it was paid and its bank reference.');
    res.redirect(`/orders/${orderId}`);
    return;
  }
  if (!['not_applicable', 'pending'].includes(refundStatus)) {
    refundStatus = 'not_applicable';
  }
  const refundAmountRaw = str(req.body.refund_amount);
  const fmt2 = (v) => Number(v).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
  let refundAmount = null;
  if (refundAmountRaw !== '') {
    const received = await partPaymentService.orderReceivedTotal(orderId);
    const n = Number(refundAmountRaw);
    if (!/^-?\d+(\.\d+)?$/.test(refundAmountRaw) || !(n > 0)) {
      flash.set(req, 'error', 'Enter the refund amount as a number above zero, or leave it empty.');
      res.redirect(`/orders/${orderId}`);
      return;
    }
    if (moneyHelper.round2(n) > received) {
      flash.set(req, 'error', `The refund (${fmt2(n)}) is more than the buyer has paid on this order (${fmt2(received)}).`);
      res.redirect(`/orders/${orderId}`);
      return;
    }
    refundAmount = moneyHelper.round2(n);
  }
  const decisionNotes = str(req.body.decision_notes) || null;

  if (!(await orderRepository.cancel(orderId))) {
    flash.set(req, 'error', 'The order changed while you were deciding, so it was not cancelled. Reload and check it.');
    res.redirect(`/orders/${orderId}`);
    return;
  }
  await orderCancellationRepository.approve(cancellationId, user.id, decisionNotes, refundAmount, refundStatus);
  // External QA report N-07: the requester was never told what happened
  // to their own request — only the catch-all notification email below
  // fired.
  await notificationRepository.create(cancellation.requested_by, null, 'order_cancellation_approved', orderId, `Your cancellation request for order ${freshOrder.order_reference} was approved.`);
  await auditLogRepository.log(user.id, 'ORDER_CANCELLATION_APPROVED', 'orders', orderId, 'status', freshOrder.status, 'cancelled', decisionNotes);
  if (selfDecision) {
    await auditLogRepository.log(user.id, 'ORDER_CANCELLATION_SELF_APPROVED', 'order_cancellations', cancellationId, null, null, null, 'Approved the cancellation they requested themselves (Admin → Self-approval rules).');
  }
  flash.set(req, 'success', 'Cancellation approved — order is now cancelled.');
  res.redirect(`/orders/${orderId}`);
}

async function rejectCancellation(req, res) {
  const orderId = parseInt(req.params.id, 10);
  const cancellationId = parseInt(req.params.cancellationId, 10);
  const user = req.user;
  const cancellation = await orderCancellationRepository.find(cancellationId);
  if (!cancellation || cancellation.order_id !== orderId || cancellation.status !== 'pending') {
    flash.set(req, 'error', 'That cancellation request is no longer pending.');
    res.redirect(`/orders/${orderId}`);
    return;
  }
  // Same self-approval rule as approveCancellation() above.
  const selfDecision = Number(cancellation.requested_by) === Number(user.id);
  if (selfDecision && !(await makerCheckerGuard.selfApprovalAllowed('cancellation', user.id))) {
    flash.set(req, 'error', 'You requested this cancellation — a different privileged person must decide on it.');
    res.redirect(`/orders/${orderId}`);
    return;
  }
  const decisionNotes = str(req.body.decision_notes);
  const reasonError = reasonValidator.check(decisionNotes);
  if (reasonError) {
    flash.set(req, 'error', reasonError);
    res.redirect(`/orders/${orderId}`);
    return;
  }

  await orderCancellationRepository.reject(cancellationId, user.id, decisionNotes);
  // External QA report N-07: the requester was never told what happened
  // to their own request — only the catch-all notification email below
  // fired.
  const freshOrder = await orderRepository.find(orderId);
  await notificationRepository.create(cancellation.requested_by, null, 'order_cancellation_rejected', orderId, `Your cancellation request for order ${freshOrder.order_reference} was rejected: ${decisionNotes}`);
  await auditLogRepository.log(user.id, 'ORDER_CANCELLATION_REJECTED', 'order_cancellations', cancellationId, null, 'pending', 'rejected', decisionNotes);
  if (selfDecision) {
    await auditLogRepository.log(user.id, 'ORDER_CANCELLATION_SELF_REJECTED', 'order_cancellations', cancellationId, null, null, null, 'Rejected the cancellation they requested themselves (Admin → Self-approval rules).');
  }
  flash.set(req, 'success', 'Cancellation request rejected — order is unaffected.');
  res.redirect(`/orders/${orderId}`);
}

/**
 * Recording that the refund money has actually moved is a separate,
 * lower-bar step from the approval decision itself (the bank transfer
 * happens outside this system on its own timeline) — gated on
 * close_orders, same tier as requesting the cancellation, not the
 * stricter edit_locked_data the approval decision itself needs.
 */
async function completeCancellationRefund(req, res) {
  const orderId = parseInt(req.params.id, 10);
  const cancellationId = parseInt(req.params.cancellationId, 10);
  const user = req.user;
  const cancellation = await orderCancellationRepository.find(cancellationId);
  if (!cancellation || cancellation.order_id !== orderId || cancellation.status !== 'approved' || cancellation.refund_status !== 'pending') {
    flash.set(req, 'error', 'There is no pending refund to complete for this cancellation.');
    res.redirect(`/orders/${orderId}`);
    return;
  }
  const refundNotes = str(req.body.refund_notes) || null;
  // Owner rule D-212: the refund says when it left the bank and with which reference.
  const refundPaidAt = str(req.body.refund_paid_at);
  const refundReference = str(req.body.refund_reference);
  const m = /^(\d{4})-(\d{2})-(\d{2})$/.exec(refundPaidAt);
  const day = m ? new Date(Date.UTC(Number(m[1]), Number(m[2]) - 1, Number(m[3]))) : null;
  const realDay = day && day.getUTCFullYear() === Number(m[1]) && day.getUTCMonth() + 1 === Number(m[2]) && day.getUTCDate() === Number(m[3]);
  if (!realDay || refundPaidAt > todayIst()) {
    flash.set(req, 'error', 'Enter the date the refund was paid (today or earlier).');
    res.redirect(`/orders/${orderId}`);
    return;
  }
  const refError = fieldValidator.bankReference(refundReference, 'The bank reference of the refund');
  if (refError) {
    flash.set(req, 'error', refError);
    res.redirect(`/orders/${orderId}`);
    return;
  }

  await orderCancellationRepository.completeRefund(cancellationId, user.id, refundNotes, refundPaidAt, refundReference);
  await auditLogRepository.log(user.id, 'ORDER_CANCELLATION_REFUND_COMPLETED', 'order_cancellations', cancellationId, 'refund_status', 'pending', 'completed',
    `Paid ${refundPaidAt}, bank ref ${refundReference}${refundNotes !== null ? ` — ${refundNotes}` : ''}`);
  flash.set(req, 'success', 'Refund marked as completed.');
  res.redirect(`/orders/${orderId}`);
}

module.exports = {
  markOcSentToBuyer,
  keepQuotedDestination, // D-441
  annexureLineInput, // D-336 (exported for its test)
  lineRefusalText, // D-338 (exported for its test)
  recordInspectionResult,
  index, archivedIndex, archive, unarchive, duplicateOrder, create, store, show, addAssignee, removeAssignee, downloadDossier, generatePiFormLink, generateBuyerActionLink, generatePaymentActionLink,
  editDetails, updateDetails, addProduct, updateProduct, deleteProduct, duplicateProduct, useTodaysPrice, requestLinePriceApproval, linePriceApproval, approveLinePrice,
  recordBuyerPo, correctBuyerPoReceivedDate, uploadBuyerPoDocument, recordAdvancePayment, markPaymentReportReviewed, clearAdvancePayment,
  recordLcDetails, confirmLcUsable, saveLcDates, addLcAmendment, updateProductionStatus,
  recordOcAcknowledgment, recordFeedback, setDisputeButtonVisible, saveSupplierPo, skipPiForm, confirmSupplierSigned, uploadSupplierPoDocument, generateSupplierActionLink, skipSupplierPoAck, markSupplierAdvancePaid, markSupplierBalancePaid,
  saveFreightTerms, recordFreightPayment, clearFreightPayment,
  savePacking, saveShipping, uploadDraftBl, reviewDraftBl, recordBlIssued, attachBlCopy, recordShippingBill, recordScannedBlSent,
  recordBalancePayment, clearBalancePayment, recordBlOriginalsReceived, recordBlEndorsed,
  saveBlEndorsement, generateBlEndorsement,
  refreshCompanyDetails,
  approvePaymentTerms, closeOrder, markFullySettled, overrideStatusLock, markLost, updateComplianceTask, markAllComplianceTasksNotApplicable,
  requestCancellation, approveCancellation, rejectCancellation, completeCancellationRefund,
  recordAdvanceInrActual, deleteAdvanceInrActual, recordBalanceInrActual, deleteBalanceInrActual,
  recordFreightInrActual, deleteFreightInrActual,
  recordAdvanceExchangeRate, recordBalanceExchangeRate, recordFreightExchangeRate, recordAdvanceFirc, recordBalanceFirc, recordFreightFirc,
  uploadAdditionalDocument, deleteAdditionalDocument, showRemovedAdditionalDocuments,
};
