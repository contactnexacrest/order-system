'use strict';

const fs = require('fs');
const path = require('path');
const env = require('./config/env'); // loads .env as a side effect — must be first
const express = require('express');
const qs = require('qs');
const session = require('express-session');
const { isTransientDbError, UNAVAILABLE_MESSAGE, ResilientKnexStore } = require('./helpers/dbResilience');
const knex = require('knex');
const multer = require('multer');
const nunjucks = require('nunjucks');

const csrf = require('./helpers/csrf');
const flash = require('./helpers/flash');
const mask = require('./helpers/mask');
const dates = require('./helpers/dates');
const logger = require('./helpers/logger');
const permittedLinks = require('./helpers/permittedLinks');
const orderAccessService = require('./services/orderAccessService');
const navigation = require('./services/navigation'); // D-320

// Process-level safety net — without these, an error thrown outside any
// Express request handler (a stray async callback, a timer) used to just
// print to console and vanish, or crash the process with nothing recorded.
// Still exits after logging: process state after a truly uncaught error is
// unknown, and a process manager (PM2/systemd — see the deployment guide)
// is what should restart it, not this process limping on.
process.on('uncaughtException', (err) => {
  logger.error('UNCAUGHT EXCEPTION', err);
  process.exit(1);
});
process.on('unhandledRejection', (reason) => {
  logger.error('UNHANDLED REJECTION', reason instanceof Error ? reason : new Error(String(reason)));
  // QA Round 7, R7-N04: a database that is briefly unreachable (too many
  // connections, a restart) fails the requests it touches; the process
  // keeps serving once the database is back.
  if (isTransientDbError(reason)) {
    return;
  }
  process.exit(1);
});
const sessionAuth = require('./middleware/sessionAuth');
const permissionCheck = require('./middleware/permissionCheck');
const reportAccessCheck = require('./middleware/reportAccessCheck');
const csrfCheck = require('./middleware/csrfCheck');
const testModeGate = require('./middleware/testModeGate');
const orderLockGuard = require('./middleware/orderLockGuard');

const authController = require('./controllers/authController');
const dashboardController = require('./controllers/dashboardController');
const settingsController = require('./controllers/settingsController');
const holidayController = require('./controllers/holidayController');
const referenceDocController = require('./controllers/referenceDocController');
const sopController = require('./controllers/sopController');
const galleryController = require('./controllers/galleryController');
const gettingStartedController = require('./controllers/gettingStartedController');
const helpController = require('./controllers/helpController');
const caController = require('./controllers/caController');
const gstRefundController = require('./controllers/gstRefundController');
const orderFinancialsController = require('./controllers/orderFinancialsController');
const incentiveController = require('./controllers/incentiveController');
const orderExpenseController = require('./controllers/orderExpenseController');
const vendorBillController = require('./controllers/vendorBillController');
const assetController = require('./controllers/assetController');
const clientsController = require('./controllers/clientsController');
const associateAdminController = require('./controllers/associateAdminController');
const associatePortalController = require('./controllers/associatePortalController');
const clientIntakeController = require('./controllers/clientIntakeController');
const clientIntakeReviewController = require('./controllers/clientIntakeReviewController');
const piIntakeController = require('./controllers/piIntakeController');
const buyerActionController = require('./controllers/buyerActionController');
const paymentActionController = require('./controllers/paymentActionController');
const vendorDetailsController = require('./controllers/vendorDetailsController');
const supplierActionController = require('./controllers/supplierActionController');
const piIntakeReviewController = require('./controllers/piIntakeReviewController');
const reorderRequestController = require('./controllers/reorderRequestController');
const clientPortalController = require('./controllers/clientPortalController');
const clientPortalService = require('./services/clientPortalService');
const ordersController = require('./controllers/ordersController');
const annexureController = require('./controllers/annexureController');
const documentController = require('./controllers/documentController');
const fileStoreController = require('./controllers/fileStoreController');
const reviewController = require('./controllers/reviewController');
const amendmentController = require('./controllers/amendmentController');
const disputeController = require('./controllers/disputeController');
const complaintController = require('./controllers/complaintController');
const emailDispatchController = require('./controllers/emailDispatchController');
const auditLogController = require('./controllers/auditLogController');
const notificationController = require('./controllers/notificationController');
const reportController = require('./controllers/reportController');
const userController = require('./controllers/userController');
const adminOverrideController = require('./controllers/adminOverrideController');
const fieldProtectionController = require('./controllers/fieldProtectionController');
const dataExportController = require('./controllers/dataExportController');
const backupController = require('./controllers/backupController');
const sampleDataController = require('./controllers/sampleDataController');
const signatoryController = require('./controllers/signatoryController');
const superAdminController = require('./controllers/superAdminController');
const permissionAdminController = require('./controllers/permissionAdminController');
const departmentController = require('./controllers/departmentController');
const departmentAdminController = require('./controllers/departmentAdminController');
const divisionController = require('./controllers/divisionController'); // D-257
const brandController = require('./controllers/brandController'); // D-431
const domesticOrderController = require('./controllers/domesticOrderController'); // D-257 Phase 2
const gstRateController = require('./controllers/gstRateController'); // D-257 Phase 2
const importController = require('./controllers/importController'); // D-257 Phase 3
const merchantTradeController = require('./controllers/merchantTradeController'); // D-257 Phase 4
const purchasingController = require('./controllers/purchasingController');
const coordinationController = require('./controllers/coordinationController');
const paymentMilestoneController = require('./controllers/paymentMilestoneController');
const productCategoryController = require('./controllers/productCategoryController');
const moneyVisibility = require('./services/moneyVisibility');
const productsController = require('./controllers/productsController');
const pricingController = require('./controllers/pricingController');
const salesTargetController = require('./controllers/salesTargetController'); // D-378
const testModeController = require('./controllers/testModeController');
const hsCodeController = require('./controllers/hsCodeController');
const logisticsPartnerController = require('./controllers/logisticsPartnerController');
const supplierController = require('./controllers/supplierController');
const portController = require('./controllers/portController');
const portRouteController = require('./controllers/portRouteController');
const paymentPresetController = require('./controllers/paymentPresetController');
const dropdownOptionController = require('./controllers/dropdownOptionController');
const complianceTaskTypeController = require('./controllers/complianceTaskTypeController');
const watermarkController = require('./controllers/watermarkController');
const orderCommentController = require('./controllers/orderCommentController');
const emailTemplateController = require('./controllers/emailTemplateController');
const uiTemplateController = require('./controllers/uiTemplateController');
const accountController = require('./controllers/accountController');
const superAdminOnly = require('./middleware/superAdminOnly');
const associateAuth = require('./middleware/associateAuth');
const clientAuth = require('./middleware/clientAuth');
const saveSessionBeforeRedirect = require('./middleware/saveSessionBeforeRedirect');

const app = express();
// QA-5 TM-03/TM-05/PAR-02: Express matches routes case-insensitively by
// default (unlike the PHP stack's hand-rolled Router, which does a plain
// case-sensitive preg_match and 404s on any other case) — so
// /CLIENT/login or /SETTINGS/update reached the exact same handler as
// /client/login or /settings/update, while testModeGate's own path-prefix
// checks below (an exact-case startsWith) did not recognize the
// differently-cased request and let it straight through, bypassing both
// the client-facing block and the admin-settings freeze. This restores
// parity with PHP's router: a wrong-case path now 404s instead of quietly
// matching.
app.set('case sensitive routing', true);
const viewsDir = path.join(__dirname, '..', 'views');

// --- View engine (Nunjucks) ---------------------------------------------
const njkEnv = nunjucks.configure(viewsDir, {
  autoescape: true,
  express: app,
  watch: false, // template edits need a process restart; avoids an extra chokidar dependency
});
njkEnv.addFilter('maskEmail', mask.maskEmail);
njkEnv.addFilter('maskPhone', mask.maskPhone);
njkEnv.addFilter('humanDate', dates.human);
// D-215 (5a): an order line's stored attribute values (JSON) as an object for the line forms.
// D-257 0B: a product category's option attributes on the order-line form (default HS code and unit, allowed units).
njkEnv.addFilter('categoryLineAttrs', (c) => new nunjucks.runtime.SafeString(require('./repositories/productCategoryRepository').lineOptionAttributes(c)));
njkEnv.addFilter('fromJson', (v) => { try { return v ? JSON.parse(v) : {}; } catch (e) { return {}; } });
// D-270 (point 25): a unit as words ("piece", "CBM", "m²") and a size without trailing zeros (180, 2.5).
njkEnv.addFilter('unitLabel', (u) => require('./services/lineUnits').label(u));
njkEnv.addFilter('sizeNum', (v) => (v === null || v === undefined || v === '' ? '' : require('./services/lineUnits').num(v)));
njkEnv.addFilter('factor4', (v) => String(Math.round(Number(v) * 10000) / 10000));
// HNT-009 (owner-confirmed twice, 13 Nov 2026): money rounded exactly as PHP round($x, 2) — Nunjucks' own round(2) rounds some halves down.
njkEnv.addFilter('round_money', (v) => require('./helpers/money').phpRound(Number(v) || 0, 2));
njkEnv.addFilter('shortDate', dates.short);
const auditWords = require('./helpers/auditWords'); // audit 4 Dec 2026: Recent Activity in plain words
njkEnv.addFilter('auditWhen', auditWords.when);
njkEnv.addFilter('auditAction', auditWords.action);
njkEnv.addFilter('auditEntity', auditWords.entity);
// D-245 P4: the time (HH:MM) of a 'YYYY-MM-DD HH:MM:SS' value, for the incentive history.
njkEnv.addFilter('timeHm', (v) => String(v || '').slice(11, 16));
// Nunjucks 3's selectattr/rejectattr only test truthiness — these filter a
// list of objects by an attribute's exact value instead.
njkEnv.addFilter('whereEq', (list, attr, value) => (list || []).filter((item) => item && item[attr] === value));
njkEnv.addFilter('whereNotIn', (list, attr, values) => (list || []).filter((item) => item && !values.includes(item[attr])));
// Sidebar active-link highlighting (layout/base.njk) — Nunjucks has no
// built-in startswith, and the PHP side's equivalent ($isActive) is a
// plain str_starts_with(), so this is the same one-line check.
njkEnv.addFilter('startswith', (value, prefix) => typeof value === 'string' && value.startsWith(prefix));
// Gallery breadcrumb/folder links need their relative path percent-encoded
// into a ?p= query value (a folder name can contain spaces/&/etc.) —
// Nunjucks has no built-in urlencode, and PHP's view uses urlencode() for
// the exact same links, so this mirrors that one-line call.
njkEnv.addFilter('urlencode', (value) => encodeURIComponent(String(value ?? '')));
// User-reported batch item 12: embeds a small JS array (a supplier's
// factory addresses) into a data-* attribute for client-side use, the
// same way PHP's view does an inline json_encode() — Nunjucks has no
// built-in equivalent to Twig/PHP's json_encode.
njkEnv.addFilter('json', (value) => JSON.stringify(value === undefined ? null : value));
// Mirrors PHP's number_format($v, 2) — comma thousands separator, fixed 2
// decimals — so money amounts render identically on both stacks (e.g.
// "1,500.00", not the raw "1500").
njkEnv.addFilter('money', (value) => {
  const num = parseFloat(value);
  if (Number.isNaN(num)) return value;
  // HNT-L01: rounded as PHP round() first — number_format does the same.
  return require('./helpers/money').round2(num).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
});
// Owner decision D-245 P2: a number with 1 decimal (PHP number_format($v, 1)), e.g. a margin %.
njkEnv.addFilter('fixed1', (value) => {
  const num = parseFloat(value);
  return Number.isNaN(num) ? '' : num.toFixed(1);
});
// Owner decision D-245 P2: a number as a plain 2-decimal string (PHP number_format($v, 2, '.', '')), e.g. for data-floor.
njkEnv.addFilter('fixed2', (value) => {
  const num = parseFloat(value);
  return Number.isNaN(num) ? '' : require('./helpers/money').round2(num).toFixed(2); // HNT-L01: PHP round() first
});
// D-245 P3: a rate with 4 decimals (PHP number_format($v, 4)), e.g. the realised ₹ per USD on a commission statement.
njkEnv.addFilter('fixed4', (value) => {
  const num = parseFloat(value);
  return Number.isNaN(num) ? '' : require('./helpers/money').round4(num).toLocaleString('en-US', { minimumFractionDigits: 4, maximumFractionDigits: 4 }); // HNT-L01
});
// Owner decision 2026-10-29: how a settlement leg is named on the CA pages ('lc' → 'LC payment').
// Owner decision 2026-10-30: team incentives — whole-rupee amounts (PHP number_format($v, 0)) and month/cycle labels.
// D-214 phase 3: a quantity without trailing zeros (120.000 -> 120, 12.500 -> 12.5).
njkEnv.addFilter('qtyTrim', (value) => (value === null || value === undefined ? '' : String(value).replace(/(\.\d*?)0+$/, '$1').replace(/\.$/, '')));
njkEnv.addFilter('money0', (value) => {
  const num = parseFloat(value);
  if (Number.isNaN(num)) return value;
  return require('./helpers/money').phpRound(num, 0).toLocaleString('en-US', { minimumFractionDigits: 0, maximumFractionDigits: 0 }); // HNT-L01: PHP round() first
});
// PHP's rtrim(rtrim(number_format($v, 2), '0'), '.') — a share like "40" or "15.5".
njkEnv.addFilter('pct2', (value) => {
  const num = parseFloat(value);
  if (Number.isNaN(num)) return value;
  return num.toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 }).replace(/0+$/, '').replace(/\.$/, '');
});
njkEnv.addFilter('pluck', (list, attr) => (list || []).map((item) => item && item[attr]));
njkEnv.addGlobal('incentive', {
  // D-245 P4: the roles are an editable list; the label of a role key (the list is loaded by the controller).
  roleLabel: (k) => require('./repositories/incentiveRepository').roleLabel(k),
  monthLabel: (m) => require('./services/incentiveService').monthLabel(m),
  monthName: (m) => require('./services/incentiveService').monthName(m),
});
njkEnv.addFilter('legLabel', (leg) => require('./repositories/caRepository').legLabel(leg));
// Owner decision D-245 (4 Nov 2026): PricingService::pct()/modeLabel() for the pricing views.
// Owner decision D-245 P5: "Estimated" / "Locked" / "Paid" / "Held" beside a commission or incentive amount.
njkEnv.addGlobal('categoryBrandLine', (groups, selected) => require('./repositories/productCategoryRepository').brandLine(groups, selected)); // D-491
njkEnv.addGlobal('profitStateLabel', (st) => require('./services/orderProfitabilityService').stateLabel(st));
njkEnv.addGlobal('incentiveReportStates', require('./services/incentiveReportService').STATES);
// Owner decision D-378: the optional lost category on the Mark Lost form (stored key => label).
njkEnv.addGlobal('salesTargetLostCategories', require('./services/salesTargetService').LOST_CATEGORIES);
// D-378: a container count without trailing zeros (6 → "6", 4.5 → "4.5"), ₹ in Indian grouping, and an
// order-currency amount as the documents print it — PHP's $__num, MoneyFormat::indian and MoneyFormat::amount.
njkEnv.addFilter('targetNum', (v) => require('./services/salesTargetService').num1(v));
njkEnv.addFilter('inr', (v) => require('./helpers/moneyFormat').indian(Number(v) || 0));
// Whole rupees in Indian grouping (₹5,00,000) — PHP MoneyFormat::indian($v, 0).
njkEnv.addFilter('inr0', (v) => require('./helpers/moneyFormat').indian(Number(v) || 0, 0));
njkEnv.addFilter('docAmount', (v, currency) => require('./helpers/moneyFormat').amount(Number(v) || 0, currency));
// D-410 (24 Nov 2026): the choices for what the client's price includes, with their owner-approved texts.
njkEnv.addGlobal('associatePriceRules', { labels: require('./services/associateRules').PRICE_RULES, text: require('./services/associateRules').PRICE_RULE_TEXT });
njkEnv.addGlobal('countryNames', () => require('./helpers/countryList').names()); // D-441: the one country list
njkEnv.addGlobal('pricingFmt', {
  pct: (v) => require('./services/pricingService').pct(v),
  modeLabel: (m, v) => require('./services/pricingService').modeLabel(m, v),
  // D-300: "35", "2.5" — PHP ThicknessPrices::fmt(); "" for null.
  trim3: (v) => (v === null || v === undefined || v === '' ? '' : require('./services/thicknessPrices').fmt(v)),
  thicknessLabel: (mm, cbmFrom) => require('./services/thicknessPrices').label(mm, cbmFrom),
  signed: (v) => require('./services/fxRateService').signed(Number(v)),
  // D-402: a stored insurance rate without trailing zeros ("0.3000" → "0.3") — PHP rtrim(rtrim($v, '0'), '.').
  trimRate: (v) => require('./services/marineInsurance').trimRate(v),
  // D-441: a % or margin without trailing zeros ("10.00" → "10", "-5.50" → "-5.5") — PHP rtrim(rtrim(number_format($v, 2), '0'), '.').
  trim: (v) => (v === null || v === undefined || v === '' ? '' : String(Number(v).toFixed(2)).replace(/\.?0+$/, '')),
});
// Mirrors PHP's number_format($v, 4) — used for CA exchange rates, which
// are recorded and displayed to 4 decimal places (e.g. "88.5000"), not
// the 2-decimal "money" convention used for amounts.
njkEnv.addFilter('rate4', (value) => {
  const num = parseFloat(value);
  if (Number.isNaN(num)) return value;
  return num.toLocaleString('en-US', { minimumFractionDigits: 4, maximumFractionDigits: 4 });
});
// Mirrors PHP's rtrim(rtrim(number_format($v, 3), '0'), '.') — 3 decimals
// with trailing zeros (and a trailing bare dot) trimmed off, used for
// quantity totals where whole numbers shouldn't show ".000".
njkEnv.addFilter('qty', (value) => {
  const num = parseFloat(value);
  if (Number.isNaN(num)) return value;
  const [intPart, fracPart] = num.toLocaleString('en-US', { minimumFractionDigits: 3, maximumFractionDigits: 3 }).split('.');
  const trimmedFrac = fracPart.replace(/0+$/, '');
  return trimmedFrac ? `${intPart}.${trimmedFrac}` : intPart;
});
// nl2br mirrors PHP's nl2br(htmlspecialchars($v)) — escape first (autoescape
// is on globally, so this filter must do its own escaping since it returns
// markup), then turn newlines into <br>, then mark safe.
njkEnv.addFilter('nl2br', (value) => {
  const escaped = nunjucks.runtime.suppressValue(value == null ? '' : String(value), true);
  return new nunjucks.runtime.SafeString(escaped.replace(/\r\n|\r|\n/g, '<br>\n'));
});
// PHP's date('Y-m-d') used inline in a view for a date <input>'s default
// value — a callable global (not a fixed value baked in at configure()
// time) so every request gets the render-time date, not the server's boot
// date.
njkEnv.addGlobal('today', () => {
  const d = new Date();
  return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
});
// Batch 3 #5 — document generate buttons: whether a document of this type code already
// exists for the order, so the view can pick btn-doc-new vs btn-doc-regenerate.
njkEnv.addGlobal('docGenerated', (documents, code) => (documents || []).some((d) => d.document_type_code === code));
// Steps 1/2/3 independent gating: the newest revision's own status for a
// given document type code ('sent', 'approved', ...), or null if that
// type was never generated — documents is already newest-first (see
// documentRepository.forOrder()'s own ORDER BY generated_at DESC).
njkEnv.addGlobal('docStatus', (documents, code) => {
  const doc = (documents || []).find((d) => d.document_type_code === code);
  return doc ? doc.status : null;
});
// QA Round 5, R5-26: a public file's URL with its last-change time added
// (?v=…), so after a deploy every browser fetches the new app.js / app.css
// at once instead of keeping a cached copy. Mirrors PHP's View::asset().
njkEnv.addGlobal('asset', (assetPath) => {
  let version = '0';
  try {
    version = String(Math.floor(fs.statSync(path.join(__dirname, '..', 'public', assetPath)).mtimeMs / 1000));
  } catch (e) {
    // a missing file keeps ?v=0 — the page still loads
  }
  return `${assetPath}?v=${version}`;
});
njkEnv.addGlobal('annexureConfirmAttr', require('./helpers/annexureConfirmAttr').annexureConfirmAttr);
njkEnv.addGlobal('stepBadge', require('./helpers/stepBadge').stepBadge);
njkEnv.addGlobal('financialsStep', require('./helpers/financialsStep').financialsStep);
// Owner report (2026-10-26): pre-selects a dropdown_options value the client typed loosely (e.g. "GSP Form A").
njkEnv.addGlobal('matchOption', (rows, value) => require('./repositories/lookupRepository').matchOption((rows || []).map((r) => r.option_value), value));
njkEnv.addGlobal('formatLeadTimeRange', require('./helpers/leadTimeDisplay').formatRange);
// Order detail page step/sub-step progression (current step, cascade,
// per-sub-step ticks) — see helpers/stepFlow.js.
njkEnv.addGlobal('computeStepFlow', require('./helpers/stepFlow').computeStepFlow);
njkEnv.addGlobal('orderTopView', require('./services/orderTopView')); // D-473
njkEnv.addGlobal('orderTabsView', require('./services/orderTabsView')); // app audit 5 Dec 2026: order page tabs (a03)
njkEnv.addGlobal('vendorBillsView', require('./helpers/vendorBillsView'));
// A "Generate …" sub-step is only done once its document is complete —
// approved, or sent while email sending is on (owner decision 2026-10-25,
// documentGenerationService.isDocumentComplete()) — not merely generated.
njkEnv.addGlobal('docComplete', (documents, code, mailSendingEnabled) => {
  const latest = (documents || []).find((d) => d.document_type_code === code && d.status !== 'superseded');
  return !!latest && require('./services/documentGenerationService').isDocumentComplete(latest, mailSendingEnabled);
});

// Owner request (2026-10-26): before generating a document that already
// exists, say so — so a new revision is a deliberate choice, not a mistake.
njkEnv.addGlobal('docAlreadyNote', (documents, code) => {
  const doc = (documents || []).find((d) => d.document_type_code === code && d.status !== 'superseded');
  if (!doc) {
    return '';
  }
  return new nunjucks.runtime.SafeString(`<span class="doc-already-note">&#9888; Already generated: ${escapeHtml(String(doc.document_reference || code))} Rev.${Number(doc.revision_number) || 0} (${escapeHtml(String(doc.status))}) — have a look in <a href="#document-review-approval">Document Review &amp; Approval</a> before generating a new one.</span>`);
});
// Owner request (2026-10-26): anything still waiting on someone in the
// document section is flagged on it, so nobody moves on and misses it.
njkEnv.addGlobal('docPendingActions', (documents, mailSendingEnabled) => {
  const seen = new Set();
  const items = [];
  for (const doc of documents || []) {
    if (doc.status === 'superseded' || seen.has(doc.document_type_code)) {
      continue;
    }
    seen.add(doc.document_type_code);
    if (require('./services/reviewWorkflowService').NO_REVIEW_TYPES.includes(doc.document_type_code)) continue; // D-449 (QA R11-N14)
    const label = `${doc.document_type_code} ${doc.document_reference || ''}`;
    if (doc.status === 'draft') {
      items.push(`${label} — generated, no reviewer assigned yet`);
    } else if (doc.status === 'in_review') {
      items.push(`${label} — waiting for approval`);
    } else if (doc.status === 'approved' && mailSendingEnabled && !Number(doc.document_type_never_shown_to_buyer)) {
      items.push(`${label} — approved, not yet sent to the buyer`);
    }
  }
  return items;
});

// --- Session store (MySQL-backed via knex, not PHP's file-session
// equivalent — Node is a long-running multi-connection process, so a
// shared, persistent session store is the correct analog, not a behavior
// change) ------------------------------------------------------------------
const sessionKnex = knex({
  client: 'mysql2',
  connection: {
    host: env.get('DB_HOST', '127.0.0.1'),
    port: env.getInt('DB_PORT', 3306),
    database: env.get('DB_DATABASE'),
    user: env.get('DB_USERNAME'),
    password: env.get('DB_PASSWORD', ''),
  },
  // QA Round 7, R7-N05: a small pool that lets idle connections go (knex's
  // default keeps 2 open per process for good), so the session store never
  // crowds the database's connection limit.
  pool: { min: 0, max: env.getInt('SESSION_DB_POOL_SIZE', 5) },
});

app.set('trust proxy', 1);
// QA-5 UP-02/AUTH-14: sitewide response headers, set unconditionally here —
// before every other middleware (including express.static) — rather than
// duplicated in every controller.
//
// - X-Content-Type-Options: nosniff (UP-02) — an uploaded file
//   (dispute/amendment/BL/PO evidence, chat attachments, client-portal
//   payment screenshots) is served back with a Content-Type read from
//   whatever the browser declared at upload time, not sniffed
//   server-side. Without this, a file uploaded as "invoice.pdf" that's
//   actually HTML/JS can be MIME-sniffed by the browser and
//   rendered/executed instead of downloaded — stored XSS via upload.
// - X-Frame-Options: DENY (AUTH-14) — nothing in this app is meant to be
//   framed by another site. Without it, a disgruntled insider (or an
//   outside attacker) can iframe a real authenticated page — e.g. an
//   order's approve/close action — under invisible bait on another page
//   and trick a logged-in staff member's click into landing on the real
//   button underneath (clickjacking).
// - Referrer-Policy: strict-origin-when-cross-origin (AUTH-14) — the
//   default browser policy leaks the full request URL (path + query
//   string) to any third-party resource a page loads, including a
//   quotation/PI intake link's bearer token or a password-reset token if
//   a page ever included an external image/link. This trims what's sent
//   cross-origin to just the origin.
// - Strict-Transport-Security (AUTH-14), production only — tells the
//   browser to only ever reach this host over HTTPS, even if a
//   bookmark/typed URL or an attacker-controlled link points it at plain
//   http://, closing the window for a man-in-the-middle to downgrade the
//   connection and read/tamper with a session cookie in transit. Gated on
//   !env.isLocal() because it would otherwise break local http://
//   development (a browser that's cached the header will refuse to load
//   http://localhost at all until it expires).
app.use((req, res, next) => {
  res.setHeader('X-Content-Type-Options', 'nosniff');
  res.setHeader('X-Frame-Options', 'DENY');
  res.setHeader('Referrer-Policy', 'strict-origin-when-cross-origin');
  if (!env.isLocal()) {
    res.setHeader('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
  }
  next();
});
// External QA report R-05: Express's own default body-size limit (100kb)
// is small enough that a genuine admin editing long T&C/legal text could
// hit it — the fuzzer did, 25 times, with an unhandled PayloadTooLargeError.
// 2mb comfortably covers any real text form in this app (file uploads go
// through multer's own, separate, much larger limit — see uploadLarge
// below) while the friendly 413 handler further down still catches
// anything that somehow still exceeds this.
// QA Round 6, R6-N25: Express's own form parser turned a numbered field
// name such as option_value[30] into a squashed list (qs drops the gaps) —
// with small record ids the value landed under the wrong key, so an edit on
// the dropdown-options page was silently not saved (and bad values were not
// refused). Parsed here with the same qs settings plus allowSparse, so a
// field keeps its id as PHP reads it; name[] is still a list.
app.use(express.text({ type: 'application/x-www-form-urlencoded', limit: '2mb' }));
app.use((req, res, next) => {
  if (typeof req.body === 'string' && req.is('application/x-www-form-urlencoded')) {
    req.body = qs.parse(req.body, { allowPrototypes: true, allowSparse: true, arrayLimit: 100, depth: Infinity, parameterLimit: 10000 });
  }
  next();
});
app.use(express.json({ limit: '2mb' }));
app.use(express.static(path.join(__dirname, '..', 'public')));

app.use(session({
  store: new ResilientKnexStore({ knex: sessionKnex, createTable: true, tableName: 'sessions', sidFieldName: 'sid', onDbCleanupError: (err) => logger.error('SESSION CLEANUP FAILED', err) },
    (err) => logger.error('SESSION STORE ERROR', err)),
  name: 'nexacrest_session',
  secret: env.sessionSecret(),
  resave: false,
  saveUninitialized: false,
  // D-283: the cookie (and the store's expiry) roll on every request — see the
  // maxAge middleware right below.
  rolling: true,
  cookie: {
    path: '/',
    httpOnly: true,
    secure: !env.isLocal(), // HTTPS cookie flag off only for local http:// testing
    sameSite: 'lax',
    maxAge: null, // session cookie — idle timeout is enforced in app logic (SessionAuth), not the cookie
  },
}));
// Owner decision D-283 (11 Nov 2026): the session store and the cookie follow
// the longest idle timeout set in Admin (staff 4 h by default), so the store
// never drops a session earlier than the app's own timeout, and an active person
// is never cut off by the cookie. Each area's own idle limit (staff / buyers /
// associates) is then checked by its middleware.
app.use(wrapAsyncMiddleware(async (req, res, next) => {
  if (req.session && req.session.cookie) {
    req.session.cookie.maxAge = await require('./services/sessionTimeouts').maxIdleMs();
  }
  next();
}));
// QA Round 5, R5-15: a redirect waits for the session (and its flash message) to be saved.
app.use(saveSessionBeforeRedirect);

// asyncHandler is declared further below (used by every route registration);
// these three global middleware run earlier in the stack and need the same
// promise-rejection-to-next(err) wrapping, so a small local copy lives here
// too rather than hoisting the route-handler one up past its usual spot.
function wrapAsyncMiddleware(fn) {
  return (req, res, next) => Promise.resolve(fn(req, res, next)).catch(next);
}

// Test Mode's two access gates (docs/schema.sql Section V) run before
// everything else: the client-facing block must intercept public routes
// that never reach requireAuth, and the admin-settings freeze must apply
// regardless of role, so neither can be expressed as per-route middleware
// alongside requirePermission().
app.use(wrapAsyncMiddleware(testModeGate.injectLocals()));
app.use(wrapAsyncMiddleware(testModeGate.blockClientFacingInTestMode()));
app.use(wrapAsyncMiddleware(testModeGate.blockAdminWritesInTestMode()));

// --- res.renderView(viewPath, data, layout) — Express's res.render()
// doesn't have a layout concept by default, so this reproduces the PHP
// View::render() contract: render the inner template, then wrap it in a
// layout template that receives {content}. Common context (CSRF token,
// flash messages, current user, permissions, unread count) is merged in
// automatically so every controller doesn't have to thread it through. ----

app.use((req, res, next) => {
  res.renderView = function renderView(viewPath, data = {}, layout = 'layout/base') {
    const common = {
      csrfToken: csrf.token(req),
      flashes: flash.pull(req),
      idleMeta: req.idleMeta || null, // D-283: the idle warning popup (app.js)
      currentUser: req.user || null,
      permissions: req.permissions || {},
      isSuperAdmin: req.isSuperAdmin || false,
      unreadCount: req.unreadCount || 0,
      clientIntakePendingCount: req.clientIntakePendingCount || 0,
      piIntakePendingCount: req.piIntakePendingCount || 0,
      myReviewsPendingCount: req.myReviewsPendingCount || 0,
      approvalsCount: req.approvalsCount || 0, // D-310
      showApprovals: !!req.showApprovals, // D-310
      setupNeededCount: req.setupNeededCount || 0, // D-312
      sopLibraryOpen: req.sopLibraryOpen !== false, // D-266
      sopExtrasCard: req.sopExtrasCard || null, // D-266: Users › Edit
      reportExtrasCard: req.reportExtrasCard || null, // D-379: Users › Edit
      emailApprovalsPendingCount: req.emailApprovalsPendingCount || 0,
      settingsExpiryWarningCount: req.settingsExpiryWarningCount || 0,
      zohoWaitingMenu: req.zohoWaitingMenu ?? null,
      zohoPausedText: req.zohoPausedText ?? null,
      // Owner decision D-214: the department this person works as, the others they can switch to, and a preview.
      actingMembership: req.actingMembership || null,
      myMemberships: req.myMemberships || [],
      previewDesignation: req.previewDesignation || null,
      sees: { ...moneyVisibility.flags(req.permissions || {}), client: req.seesClient !== false },
      canSeeDocument: (typeCode) => moneyVisibility.canSeeDocument(req.permissions || {}, typeCode),
      testModeEnabled: req.testModeEnabled || false,
      devServerEnabled: env.isDevServer(),
      isImpersonating: clientPortalService.isImpersonating(req),
      currentPath: req.path,
      query: req.query || {},
      // Owner decision D-257: the switcher, the report Division filter and module menus (all hidden with one active division).
      division: req.divisionUi || { showSwitcher: false, multi: false, modules: {}, active: [], all: [], currentId: null },
      // Owner decision D-320 (point 26): the short left menu and this section's menu bar, from src/config/navigation.json.
      nav: req.user && layout === 'layout/base' ? navigation.forRequest(req) : null,
    };
    const context = Object.assign({}, common, data);
    let content = njkEnv.render(`${viewPath}.njk`, context);
    if (layout === null) {
      res.send(content);
      return;
    }
    const sendPage = () => res.send(njkEnv.render(`${layout}.njk`, Object.assign({}, context, { content })));
    // QA Round 6, R6-N02: on staff pages, a link the user would get a
    // 403 from is shown as plain text (the sidebar has its own checks).
    if (layout !== 'layout/base' || !req.user) {
      sendPage();
      return;
    }
    const perms = req.permissions || {};
    const linksToOneOrder = /href="\/(?:orders|reports\/order)\/\d+/.test(content) && !(perms.view_all_orders && perms.view_archived_orders);
    if (!linksToOneOrder) {
      content = permittedLinks.filterHtml(content, perms, null, req.divisionUi ? req.divisionUi.isDisabledPath : null, req.reportLevels || null);
      sendPage();
      return;
    }
    orderAccessService.orderVisibilityChecker(req.user.id, perms).then((canSeeOrder) => {
      content = permittedLinks.filterHtml(content, perms, canSeeOrder, req.divisionUi ? req.divisionUi.isDisabledPath : null, req.reportLevels || null);
      sendPage();
    }).catch(next);
  };
  next();
});

// QA UI-15: each upload instance tells the friendly 413 page its own limit
// (PHP shows its limit too), so a refused upload says how big a file may be.
function withLimitLabel(instance, bytes) {
  const label = `${Math.round(bytes / (1024 * 1024))} MB`;
  const setLabel = (req, res, next) => { req.uploadLimitLabel = label; next(); };
  const wrapped = {};
  for (const method of ['single', 'array', 'fields', 'any', 'none']) {
    wrapped[method] = (...args) => [setLabel, instance[method](...args)];
  }
  return wrapped;
}
const upload = withLimitLabel(multer({ storage: multer.memoryStorage(), limits: { fileSize: 5 * 1024 * 1024 } }), 5 * 1024 * 1024);
// Amendment signed copies and dispute documents allow up to 10MB per
// file_upload_contexts (see fileUploadService, which enforces the real
// per-context limit from that table) — this instance's own cap is just
// generous enough not to reject a valid upload before fileUploadService
// gets a chance to check it against the DB-configured limit.
const uploadLarge = withLimitLabel(multer({ storage: multer.memoryStorage(), limits: { fileSize: 15 * 1024 * 1024 } }), 15 * 1024 * 1024);
// Order progress chat attachments (docs/schema.sql Section AI) — images and
// videos, up to file_upload_contexts.order_comment_media's real 50MB/file
// limit (fileUploadService enforces that from the DB; this instance's cap
// just has to be generous enough not to reject a valid upload first).
const uploadMedia = withLimitLabel(multer({ storage: multer.memoryStorage(), limits: { fileSize: 50 * 1024 * 1024 } }), 50 * 1024 * 1024);
// QA UI-016: the order-message form names its file field "attachments[]" on both stacks
// (PHP needs the brackets for several files); "attachments" is still accepted. Either
// way req.files is the one list fileUploadService.handleMultipleUploads() reads.
function orderMessageFiles() {
  const flatten = (req, res, next) => {
    const byField = req.files || {};
    req.files = [...(byField.attachments || []), ...(byField['attachments[]'] || [])];
    next();
  };
  return [...uploadMedia.fields([{ name: 'attachments' }, { name: 'attachments[]' }]), flatten];
}

// HNT-003: payment recording actions run one at a time per order (services/partPaymentService.js claimOrderPayments).
const paymentLock = require('./services/partPaymentService').withOrderPaymentLock;

// QA Round 6, R6-N05/N07: a record id in a URL (:id, :orderId, ...) is a
// positive whole number (1-15 digits) — "-1", "0", "1.5", "abc" or a
// 20-digit id skip the route (404) instead of reaching a query. Port of
// Router::ID_PATTERN.
const ID_PATTERN = /^[1-9][0-9]{0,14}$/;
// HNT-008 / PLN-001 (QA 13 Nov 2026): the list is no longer typed by hand (it
// had missed changeId, specId, lineId, milestoneId and offerId, so
// "/milestones/1abc" acted on milestone 1). As PHP's Router::isIdParam():
// every route parameter named "id", "pid" or ending in "Id" is a record id.
// The names are collected from the registered routes (see registerIdParams()
// below the last route) — a new route needs nothing more.
function isIdParam(name) {
  return name === 'id' || name === 'pid' || name.endsWith('Id');
}
// QA ACC-1: Express decodes params but the access checks read the raw path,
// so "/orders/%31/edit" would reach order 1 while every path-based check
// (division, assignment, archive, client, associate) saw no order id at all.
// An id must also appear literally in the raw path, as PHP's router requires
// (it matches the raw path, so "%31" is a 404 there).
function idParamGuard(req, res, next, value) {
  return ID_PATTERN.test(String(value)) && req.path.split('/').includes(String(value)) ? next() : next('route');
}
/** Every id-like parameter name used by a registered route (HNT-008). */
function routeIdParams() {
  const names = new Set(['id']);
  for (const layer of app._router.stack) {
    const routePath = layer.route && layer.route.path;
    for (const p of (Array.isArray(routePath) ? routePath : [routePath])) {
      for (const m of String(p || '').matchAll(/:(\w+)/g)) if (isIdParam(m[1])) names.add(m[1]);
    }
  }
  return [...names];
}
function registerIdParams() {
  app.param(routeIdParams(), idParamGuard);
}

// QA Round 6, R6-N04: for a signed-in staff member, a page or action of an
// order, document or order-linked record that does not exist answers 404 —
// placed just before each route's handler, after its own sign-in /
// permission / CSRF checks, so a user without the permission is refused as
// before and never learns whether the record exists. Port of the PHP
// Router::beforeHandler() check in public_html/index.php.
async function missingRecordGuard(req, res, next) {
  if (!req.user) return next();
  try {
    const missing = (await orderAccessService.missingRecordForPath(req.path))
      ?? (await require('./services/associateBrands').refusalForPath(req.path, req.method, req.user, req.body || {})); // D-432: a brand manager stays in their brand
    if (missing === null) return next();
    res.status(404).send(missing);
  } catch (err) {
    next(err);
  }
}
for (const method of ['get', 'post']) {
  const register = app[method].bind(app);
  app[method] = (path, ...handlers) => (handlers.length === 0
    ? register(path) // app.get('setting') reads a setting
    : register(path, ...handlers.slice(0, -1), missingRecordGuard, handlers[handlers.length - 1]));
}

function asyncHandler(fn) {
  return (req, res, next) => Promise.resolve(fn(req, res, next)).catch(next);
}

const requireAuth = asyncHandler(sessionAuth.required());
function requirePermission(key) {
  return asyncHandler(permissionCheck.requires(key));
}
function requirePermissionAny(keys) {
  return asyncHandler(permissionCheck.requiresAny(keys));
}
// Owner decision D-379: the report-access gate (after the permission check, before CSRF), as PHP ReportAccessCheck.
function requireReport(key, min = null) {
  return asyncHandler(reportAccessCheck.requires(key, min));
}
function requireAnyReport() {
  return asyncHandler(reportAccessCheck.anyReport());
}
const verifyCsrf = csrfCheck.verify();
const checkOrderLock = asyncHandler(orderLockGuard.check());

// =========================================================================
// Routes — mirrors public_html/index.php 1:1. Phases not yet built keep
// their route block commented out immediately below where it belongs, so
// the next phase's routes drop in at the same spot with the same
// middleware chain the PHP original used.
// =========================================================================

// --- Public (unauthenticated) routes ---
app.get('/login', asyncHandler(authController.showLogin));
app.post('/login', verifyCsrf, asyncHandler(authController.login));
app.get('/2fa', asyncHandler(authController.show2fa));
app.post('/2fa', verifyCsrf, asyncHandler(authController.verify2fa));
app.post('/2fa/resend', verifyCsrf, asyncHandler(authController.resend2fa));        // D-265
app.post('/2fa/backup', verifyCsrf, asyncHandler(authController.verify2faBackup)); // D-265
// QA-5 AUTH-15: was a bare GET with no CSRF check — a plain
// <img src="…/logout"> on any page the victim's browser loaded would
// silently end their session (logout CSRF), usable to repeatedly force out
// a coworker mid-approval as harassment. Now POST + verifyCsrf, like every
// other state-changing action.
app.post('/logout', verifyCsrf, asyncHandler(authController.logout));
app.get('/forgot-password', asyncHandler(authController.showForgotPassword));
app.post('/forgot-password', verifyCsrf, asyncHandler(authController.forgotPassword));
app.get('/reset-password/:token', asyncHandler(authController.showResetPassword));
app.post('/reset-password/:token', verifyCsrf, asyncHandler(authController.resetPassword));

// Public quotation-stage intake form — the actual entry point into the
// system for a Zoho-qualified prospect. No auth: staff sends this link
// directly. Submitting only ever creates a client_intake_submissions row,
// never a client or order (see clientIntakeController's docblock).
app.get('/quotation-details', asyncHandler(clientIntakeController.show));
app.post('/quotation-details/submit', verifyCsrf, asyncHandler(clientIntakeController.submit));
// Owner decision 1 Nov 2026 (AS-5): an associate's one-off link, and the buyer's e-mail code + "X introduced us".
app.get('/invite/:token', asyncHandler(clientIntakeController.invite));
// Owner decision D-253: the public associate registration form (one-use link from the MD).
app.get('/associate-register/:token', asyncHandler(require('./controllers/associateRegistrationController').show));
app.post('/associate-register/:token', verifyCsrf, asyncHandler(require('./controllers/associateRegistrationController').submit));
app.get('/quotation-details/verify', asyncHandler(clientIntakeController.showVerify));
app.get('/quotation-details/confirm/:token', asyncHandler(clientIntakeController.confirmLink)); // D-463: the buyer's one-click confirm link
app.post('/quotation-details/verify', verifyCsrf, asyncHandler(clientIntakeController.verify));
app.get('/quotation-details/edit/:token', asyncHandler(clientIntakeController.showEdit));
app.post('/quotation-details/edit/:token', verifyCsrf, asyncHandler(clientIntakeController.updateSubmission));

// PI-stage intake — a SEPARATE public form from the Quotation-stage one
// above, per the business's Client_Forms.xlsx spec (schema.sql Section
// AA). Staff generate the per-order link (see ordersController's
// generatePiFormLink); the client never reaches this without one.
app.get('/pi-details/:token', asyncHandler(piIntakeController.show));
app.post('/pi-details/:token', verifyCsrf, asyncHandler(piIntakeController.submit));

// 90-item backlog #75 — public, no-login counterpart to the client-portal
// OC-acknowledgment and Buyer-PO-upload actions. Staff generate the
// per-order link (see ordersController.generateBuyerActionLink()); the
// buyer never reaches this without one. See buyerActionController's
// docblock and docs/schema.sql Section BG.
// Owner request (2026-10-26, t4): no-login Supplier Action Link (Step 7c).
app.get('/supplier-action/:token', asyncHandler(supplierActionController.show));
app.get('/supplier-action/:token/po-document', asyncHandler(supplierActionController.downloadSupplierPo));
app.post('/supplier-action/:token/acknowledgment', uploadLarge.single('document'), verifyCsrf, asyncHandler(supplierActionController.uploadAcknowledgment));
app.get('/buyer-action/:token', asyncHandler(buyerActionController.show));
app.post('/buyer-action/:token/acknowledge-oc', verifyCsrf, asyncHandler(buyerActionController.acknowledgeOc));
app.get('/buyer-action/:token/buyer-po-document', asyncHandler(buyerActionController.downloadBuyerPo));
app.get('/buyer-action/:token/proforma-invoice', asyncHandler(buyerActionController.downloadProformaInvoice));
app.get('/buyer-action/:token/order-confirmation', asyncHandler(buyerActionController.downloadOrderConfirmation));
app.post('/buyer-action/:token/buyer-po', uploadLarge.single('document'), verifyCsrf, asyncHandler(buyerActionController.uploadBuyerPo));
app.post('/buyer-action/:token/report-payment', uploadLarge.single('screenshot'), verifyCsrf, asyncHandler(buyerActionController.reportPayment));
// Owner request (2026-10-27): no-login Payment Action Link — payment details only.
app.get('/payment-action/:token', asyncHandler(paymentActionController.show));
app.get('/payment-action/:token/document', asyncHandler(paymentActionController.downloadDocument));
app.post('/payment-action/:token/report', uploadLarge.single('screenshot'), verifyCsrf, asyncHandler(paymentActionController.report));
// Owner request (2026-10-27): no-login Vendor Details Link — a supplier / logistics partner fills in their company and bank details.
app.get('/vendor-details/:token', asyncHandler(vendorDetailsController.show));
app.post('/vendor-details/:token', verifyCsrf, asyncHandler(vendorDetailsController.submit));
// Owner decisions 11 Nov 2026 (D-294): the supplier / logistics partner confirms new bank details (link to the registered e-mail).
const vendorBankChangeController = require('./controllers/vendorBankChangeController');
app.get('/vendor-bank-confirm/:token', asyncHandler(vendorBankChangeController.show));
app.post('/vendor-bank-confirm/:token', verifyCsrf, asyncHandler(vendorBankChangeController.confirm));
app.post('/vendor-bank-confirm/:token/not-us', verifyCsrf, asyncHandler(vendorBankChangeController.notUs));

// Client portal login/set-password — public (unauthenticated) by nature,
// gated instead by the client_logins row provisioned at the Stage 3
// advance-cleared gate (clientPortalService.provisionIfNeeded).
app.get('/client/login', asyncHandler(clientPortalController.showLogin));
app.post('/client/login', verifyCsrf, asyncHandler(clientPortalController.login));
app.get('/client/login/code', asyncHandler(clientPortalController.showLoginCode));                              // D-265
app.post('/client/login/code', verifyCsrf, asyncHandler(clientPortalController.verifyLoginCode));             // D-265
app.post('/client/login/code/resend', verifyCsrf, asyncHandler(clientPortalController.resendLoginCode));      // D-265
app.post('/client/logout', verifyCsrf, asyncHandler(clientPortalController.logout));
app.post('/client/end-impersonation', verifyCsrf, asyncHandler(clientPortalController.endImpersonation));
app.get('/client/set-password/:token', asyncHandler(clientPortalController.showSetPassword));
app.post('/client/set-password/:token', verifyCsrf, asyncHandler(clientPortalController.setPassword));
app.get('/client/forgot-password', asyncHandler(clientPortalController.showForgotPassword));
app.post('/client/forgot-password', verifyCsrf, asyncHandler(clientPortalController.forgotPassword));

// --- Authenticated routes ---
app.get('/force-password-change', requireAuth, asyncHandler(authController.showForcePasswordChange));
app.post('/force-password-change', requireAuth, verifyCsrf, asyncHandler(authController.forcePasswordChange));

app.get('/', requireAuth, asyncHandler(dashboardController.index));

// Owner decisions D-280 / D-281 (11 Nov 2026): Admin › E-mail settings.
app.get('/admin/email-settings', requireAuth, requirePermission('manage_company_settings'), asyncHandler(require('./controllers/emailSettingsController').index));
app.post('/admin/email-settings', requireAuth, requirePermission('manage_company_settings'), verifyCsrf, asyncHandler(require('./controllers/emailSettingsController').save));
// Owner decision D-312 (point 4 B): Admin › Setup checklist.
app.get('/admin/setup-checklist', requireAuth, requirePermission('manage_company_settings'), asyncHandler(require('./controllers/setupChecklistController').index));
app.post('/admin/setup-checklist/tick', requireAuth, requirePermission('manage_company_settings'), verifyCsrf, asyncHandler(require('./controllers/setupChecklistController').tick));
app.post('/admin/setup-checklist/apply-recommended', requireAuth, requirePermission('manage_company_settings'), verifyCsrf, asyncHandler(require('./controllers/setupChecklistController').applyRecommended));
app.post('/admin/setup-checklist/national-holidays', requireAuth, requirePermission('manage_company_settings'), verifyCsrf, asyncHandler(require('./controllers/setupChecklistController').nationalHolidays));
// D-283: "Stay logged in" (the 2-minute warning in app.js) — staff; the client and associate ones are with their portals.
app.post('/keep-alive', requireAuth, verifyCsrf, asyncHandler(require('./controllers/sessionController').staffKeepAlive));
// D-282: staff send a client a new set-password link (Client portal login block).
app.post('/clients/:id/portal/send-link', requireAuth, requirePermission('manage_company_settings'), verifyCsrf, asyncHandler(clientsController.sendPortalLink));
// D-283: forget every computer remembered for the login code — one user (Admin) or yourself.
app.post('/users/:id/forget-computers', requireAuth, requirePermission('manage_users'), verifyCsrf, asyncHandler(userController.forgetComputers));
app.post('/account/forget-computers', requireAuth, verifyCsrf, asyncHandler(accountController.forgetComputers));
app.get('/settings', requireAuth, requirePermission('manage_company_settings'), asyncHandler(settingsController.index));
app.post('/settings/update', requireAuth, requirePermission('manage_company_settings'), verifyCsrf, asyncHandler(settingsController.update));
// D-349: MD name / title change — "Apply it to:" open orders and draft documents.
app.get('/settings/md-change', requireAuth, requirePermission('manage_company_settings'), asyncHandler(settingsController.mdChangeForm));
app.post('/settings/md-change', requireAuth, requirePermission('manage_company_settings'), verifyCsrf, asyncHandler(settingsController.mdChangeSave));
app.post('/settings/test-zoho-email', requireAuth, requirePermission('manage_company_settings'), verifyCsrf, asyncHandler(settingsController.testZohoEmail));
app.post('/settings/test-zoho-books', requireAuth, requirePermission('manage_company_settings'), verifyCsrf, asyncHandler(settingsController.testZohoBooks));
app.post('/settings/test-smtp-email', requireAuth, requirePermission('manage_company_settings'), verifyCsrf, asyncHandler(settingsController.testSmtpEmail));
// Owner points 5/8/9 (2 Nov 2026): Document copies clean-up (drafts, never-sent superseded copies, old CAFIN).
const documentCleanupController = require('./controllers/documentCleanupController');
app.get('/settings/document-cleanup', requireAuth, requirePermission('manage_company_settings'), asyncHandler(documentCleanupController.index));
app.post('/settings/document-cleanup', requireAuth, requirePermission('manage_company_settings'), verifyCsrf, asyncHandler(documentCleanupController.save));
app.post('/settings/document-cleanup/run', requireAuth, requirePermission('manage_company_settings'), verifyCsrf, asyncHandler(documentCleanupController.run));
// Owner decision D-266 (7 Nov 2026): who sees which SOP chapter.
const sopAccessController = require('./controllers/sopAccessController');
const reportAccessController = require('./controllers/reportAccessController'); // D-379
app.get('/admin/sop-access', requireAuth, requirePermission('manage_company_settings'), asyncHandler(sopAccessController.index));
app.post('/admin/sop-access/library', requireAuth, requirePermission('manage_company_settings'), verifyCsrf, asyncHandler(sopAccessController.saveLibrary));
app.post('/admin/sop-access/chapter', requireAuth, requirePermission('manage_company_settings'), verifyCsrf, asyncHandler(sopAccessController.saveChapter));
app.post('/admin/sop-access/role', requireAuth, requirePermission('manage_company_settings'), verifyCsrf, asyncHandler(sopAccessController.saveRole));
app.post('/users/:id/sop-chapters', requireAuth, requirePermission('manage_company_settings'), verifyCsrf, asyncHandler(sopAccessController.addUserExtra));
app.post('/users/:id/sop-chapters/remove', requireAuth, requirePermission('manage_company_settings'), verifyCsrf, asyncHandler(sopAccessController.removeUserExtra));
// Owner decision D-379 (15 Nov 2026): Roles and permissions › <role> › Reports tab, its preview and reset, and a person's extra report access.
app.get('/admin/roles/:id/reports', requireAuth, requirePermission('manage_report_access'), asyncHandler(reportAccessController.roleTab));
app.post('/admin/roles/:id/reports', requireAuth, requirePermission('manage_report_access'), verifyCsrf, asyncHandler(reportAccessController.saveRole));
app.post('/admin/roles/:id/reports/reset', requireAuth, requirePermission('manage_report_access'), verifyCsrf, asyncHandler(reportAccessController.resetRole));
app.get('/admin/roles/:id/reports/preview', requireAuth, requirePermission('manage_report_access'), asyncHandler(reportAccessController.preview));
app.post('/users/:id/report-extras', requireAuth, requirePermission('manage_report_access'), verifyCsrf, asyncHandler(reportAccessController.addUserExtra));
app.post('/users/:id/report-extras/remove', requireAuth, requirePermission('manage_report_access'), verifyCsrf, asyncHandler(reportAccessController.removeUserExtra));
// Owner follow-up on point 18 (2 Nov 2026): the "Why is it different?" reasons on buyer remittance forms.
const remittanceReasonController = require('./controllers/remittanceReasonController');
// Owner decision 2 Nov 2026 (D-235): TDS on associate commission — settings and the quarterly TDS register.
const associateTdsController = require('./controllers/associateTdsController');
app.get('/settings/associate-tds', requireAuth, requirePermission('manage_company_settings'), asyncHandler(associateTdsController.settings));
app.post('/settings/associate-tds', requireAuth, requirePermission('manage_company_settings'), verifyCsrf, asyncHandler(associateTdsController.saveSettings));
app.get('/associates/tds', requireAuth, requirePermissionAny(['manage_incentives', 'pay_incentives', 'ca_module_view']), asyncHandler(associateTdsController.register));
app.post('/associates/tds/:payoutId/challan', requireAuth, requirePermission('pay_incentives'), verifyCsrf, asyncHandler(associateTdsController.saveChallan));
app.get('/settings/remittance-reasons', requireAuth, requirePermission('manage_company_settings'), asyncHandler(remittanceReasonController.index));
app.post('/settings/remittance-reasons', requireAuth, requirePermission('manage_company_settings'), verifyCsrf, asyncHandler(remittanceReasonController.create));
app.post('/settings/remittance-reasons/:id/update', requireAuth, requirePermission('manage_company_settings'), verifyCsrf, asyncHandler(remittanceReasonController.update));
app.post('/settings/remittance-reasons/:id/toggle', requireAuth, requirePermission('manage_company_settings'), verifyCsrf, asyncHandler(remittanceReasonController.toggle));

// docs/schema.sql Section AI — email template CRUD (add/edit, never delete).
app.get('/email-templates', requireAuth, requirePermission('manage_email_templates'), asyncHandler(emailTemplateController.index));
app.get('/email-templates/create', requireAuth, requirePermission('manage_email_templates'), asyncHandler(emailTemplateController.create));
app.post('/email-templates', requireAuth, requirePermission('manage_email_templates'), verifyCsrf, asyncHandler(emailTemplateController.store));
app.get('/email-templates/:id/edit', requireAuth, requirePermission('manage_email_templates'), asyncHandler(emailTemplateController.edit));
app.post('/email-templates/:id/update', requireAuth, requirePermission('manage_email_templates'), verifyCsrf, asyncHandler(emailTemplateController.update));
app.post('/email-templates/:id/toggle-active', requireAuth, requirePermission('manage_email_templates'), verifyCsrf, asyncHandler(emailTemplateController.toggleActive));

// docs/schema.sql Section BQ — admin on/off switch per UI template.
app.get('/ui-templates', requireAuth, requirePermission('manage_company_settings'), asyncHandler(uiTemplateController.index));
app.post('/ui-templates/:id/toggle-active', requireAuth, requirePermission('manage_company_settings'), verifyCsrf, asyncHandler(uiTemplateController.toggleActive));

app.get('/account', requireAuth, asyncHandler(accountController.edit));
app.post('/account/signature', requireAuth, verifyCsrf, asyncHandler(accountController.updateSignature));
app.post('/account/notifications', requireAuth, verifyCsrf, asyncHandler(accountController.updateNotificationPreference));
app.post('/account/ui-template', requireAuth, verifyCsrf, asyncHandler(accountController.updateUiTemplate));
app.post('/account/password', requireAuth, verifyCsrf, asyncHandler(accountController.updatePassword));
app.post('/account/backup-codes', requireAuth, verifyCsrf, asyncHandler(accountController.generateBackupCodes)); // D-265
app.get('/holidays', requireAuth, requirePermission('manage_company_settings'), asyncHandler(holidayController.index));
app.post('/holidays', requireAuth, requirePermission('manage_company_settings'), verifyCsrf, asyncHandler(holidayController.create));
app.post('/holidays/:id/update', requireAuth, requirePermission('manage_company_settings'), verifyCsrf, asyncHandler(holidayController.update));
app.post('/holidays/:id/delete', requireAuth, requirePermission('manage_company_settings'), verifyCsrf, asyncHandler(holidayController.remove));

app.get('/hs-codes', requireAuth, requirePermission('manage_hs_codes'), asyncHandler(hsCodeController.index));
app.post('/hs-codes', requireAuth, requirePermission('manage_hs_codes'), verifyCsrf, asyncHandler(hsCodeController.create));
app.post('/hs-codes/:id/update', requireAuth, requirePermission('manage_hs_codes'), verifyCsrf, asyncHandler(hsCodeController.update));
app.post('/hs-codes/:id/toggle', requireAuth, requirePermission('manage_hs_codes'), verifyCsrf, asyncHandler(hsCodeController.toggleActive));
app.post('/hs-codes/:id/delete', requireAuth, requirePermission('manage_hs_codes'), verifyCsrf, asyncHandler(hsCodeController.remove));
app.post('/hs-codes/bulk-import', requireAuth, requirePermission('manage_hs_codes'), verifyCsrf, asyncHandler(hsCodeController.bulkImport));
app.post('/hs-codes/product-guide', requireAuth, requirePermission('manage_hs_codes'), verifyCsrf, asyncHandler(hsCodeController.importProductGuide));
app.post('/hs-codes/product-guide/:id/delete', requireAuth, requirePermission('manage_hs_codes'), verifyCsrf, asyncHandler(hsCodeController.deleteProductGuideEntry));
app.get('/logistics-partners', requireAuth, requirePermission('manage_logistics_partners'), asyncHandler(logisticsPartnerController.index));
app.get('/logistics-partners/create', requireAuth, requirePermission('manage_logistics_partners'), asyncHandler(logisticsPartnerController.createForm));
app.post('/logistics-partners', requireAuth, requirePermission('manage_logistics_partners'), verifyCsrf, asyncHandler(logisticsPartnerController.create));
app.get('/logistics-partners/:id/edit', requireAuth, requirePermission('manage_logistics_partners'), asyncHandler(logisticsPartnerController.editForm));
app.post('/logistics-partners/:id/update', requireAuth, requirePermission('manage_logistics_partners'), verifyCsrf, asyncHandler(logisticsPartnerController.update));
app.post('/logistics-partners/:id/toggle', requireAuth, requirePermission('manage_logistics_partners'), verifyCsrf, asyncHandler(logisticsPartnerController.toggleActive));
app.post('/logistics-partners/:id/delete', requireAuth, requirePermission('manage_logistics_partners'), verifyCsrf, asyncHandler(logisticsPartnerController.remove));
app.post('/logistics-partners/:id/details-link', requireAuth, requirePermission('manage_logistics_partners'), verifyCsrf, asyncHandler(logisticsPartnerController.sendDetailsLink));
// D-294: verify / first check / reject a bank details change, or e-mail the confirmation link again.
for (const [a, m] of [['verify', 'partnerVerify'], ['check', 'partnerCheck'], ['reject', 'partnerReject'], ['resend', 'partnerResend']]) {
  app.post(`/logistics-partners/:id/bank-changes/:changeId/${a}`, requireAuth, requirePermission('manage_logistics_partners'), verifyCsrf, asyncHandler(require('./controllers/vendorBankChangeController')[m]));
}
// Suppliers directory (docs/schema.sql Section BZ) — same shape as Logistics Partners.
app.get('/suppliers', requireAuth, requirePermission('manage_suppliers'), asyncHandler(supplierController.index));
app.get('/suppliers/create', requireAuth, requirePermission('manage_suppliers'), asyncHandler(supplierController.createForm));
app.post('/suppliers', requireAuth, requirePermission('manage_suppliers'), verifyCsrf, asyncHandler(supplierController.create));
app.get('/suppliers/:id/edit', requireAuth, requirePermission('manage_suppliers'), asyncHandler(supplierController.editForm));
app.post('/suppliers/:id/update', requireAuth, requirePermission('manage_suppliers'), verifyCsrf, asyncHandler(supplierController.update));
app.post('/suppliers/:id/toggle', requireAuth, requirePermission('manage_suppliers'), verifyCsrf, asyncHandler(supplierController.toggleActive));
app.post('/suppliers/:id/delete', requireAuth, requirePermission('manage_suppliers'), verifyCsrf, asyncHandler(supplierController.remove));
app.post('/suppliers/:id/details-link', requireAuth, requirePermission('manage_suppliers'), verifyCsrf, asyncHandler(supplierController.sendDetailsLink));
// D-294: verify / first check / reject a bank details change, or e-mail the confirmation link again.
for (const [a, m] of [['verify', 'supplierVerify'], ['check', 'supplierCheck'], ['reject', 'supplierReject'], ['resend', 'supplierResend']]) {
  app.post(`/suppliers/:id/bank-changes/:changeId/${a}`, requireAuth, requirePermission('manage_suppliers'), verifyCsrf, asyncHandler(require('./controllers/vendorBankChangeController')[m]));
}
// D-303 (point 15): "+ Add a new supplier (quick)" from a product price.
app.post('/suppliers/quick-add', requireAuth, requirePermissionAny(['record_market_prices', 'manage_suppliers']), verifyCsrf, asyncHandler(supplierController.quickAdd));
// D-360: products on the Suppliers pages — "+ Add product" (existing or new product) and the per-offer switch.
app.post('/suppliers/offers/:offerId/active', requireAuth, requirePermission('manage_suppliers'), requirePermission('record_market_prices'), verifyCsrf, asyncHandler(supplierController.offerActive));
app.get('/suppliers/:id/add-product', requireAuth, requirePermission('manage_suppliers'), requirePermission('record_market_prices'), asyncHandler(supplierController.addProductForm));
app.post('/suppliers/:id/add-product', requireAuth, requirePermission('manage_suppliers'), requirePermission('record_market_prices'), verifyCsrf, asyncHandler(supplierController.addProduct));
app.post('/suppliers/:id/factory-addresses', requireAuth, requirePermission('manage_suppliers'), verifyCsrf, asyncHandler(supplierController.addFactoryAddress));
app.post('/suppliers/:id/factory-addresses/:addressId/delete', requireAuth, requirePermission('manage_suppliers'), verifyCsrf, asyncHandler(supplierController.deleteFactoryAddress));

app.get('/ports', requireAuth, requirePermission('manage_ports'), asyncHandler(portController.index));
app.get('/ports/create', requireAuth, requirePermission('manage_ports'), asyncHandler(portController.createForm));
app.post('/ports', requireAuth, requirePermission('manage_ports'), verifyCsrf, asyncHandler(portController.create));
app.get('/ports/:id/edit', requireAuth, requirePermission('manage_ports'), asyncHandler(portController.editForm));
app.post('/ports/:id/update', requireAuth, requirePermission('manage_ports'), verifyCsrf, asyncHandler(portController.update));
app.post('/ports/:id/toggle', requireAuth, requirePermission('manage_ports'), verifyCsrf, asyncHandler(portController.toggleActive));
app.post('/ports/:id/set-default', requireAuth, requirePermission('manage_ports'), verifyCsrf, asyncHandler(portController.setDefault));

app.get('/port-routes', requireAuth, requirePermission('manage_ports'), asyncHandler(portRouteController.index));
app.get('/port-routes/create', requireAuth, requirePermission('manage_ports'), asyncHandler(portRouteController.createForm));
app.post('/port-routes', requireAuth, requirePermission('manage_ports'), verifyCsrf, asyncHandler(portRouteController.create));
app.get('/port-routes/:id/edit', requireAuth, requirePermission('manage_ports'), asyncHandler(portRouteController.editForm));
app.post('/port-routes/:id/update', requireAuth, requirePermission('manage_ports'), verifyCsrf, asyncHandler(portRouteController.update));
app.post('/port-routes/:id/toggle', requireAuth, requirePermission('manage_ports'), verifyCsrf, asyncHandler(portRouteController.toggleActive));
app.get('/port-routes/lookup', requireAuth, requirePermission('manage_orders'), asyncHandler(portRouteController.lookup));

app.get('/admin/dropdown-options', requireAuth, requirePermission('manage_dropdown_options'), asyncHandler(dropdownOptionController.index));
app.post('/admin/dropdown-options/:listKey/create', requireAuth, requirePermission('manage_dropdown_options'), verifyCsrf, asyncHandler(dropdownOptionController.create));
app.post('/admin/dropdown-options/:listKey/update', requireAuth, requirePermission('manage_dropdown_options'), verifyCsrf, asyncHandler(dropdownOptionController.update));

app.get('/payment-presets', requireAuth, requirePermission('manage_payment_presets'), asyncHandler(paymentPresetController.index));
app.get('/payment-presets/create', requireAuth, requirePermission('manage_payment_presets'), asyncHandler(paymentPresetController.createForm));
app.post('/payment-presets', requireAuth, requirePermission('manage_payment_presets'), verifyCsrf, asyncHandler(paymentPresetController.create));
app.get('/payment-presets/:id/edit', requireAuth, requirePermission('manage_payment_presets'), asyncHandler(paymentPresetController.editForm));
app.post('/payment-presets/:id/update', requireAuth, requirePermission('manage_payment_presets'), verifyCsrf, asyncHandler(paymentPresetController.update));
app.post('/payment-presets/:id/toggle', requireAuth, requirePermission('manage_payment_presets'), verifyCsrf, asyncHandler(paymentPresetController.toggleActive));

app.get('/compliance-task-types', requireAuth, requirePermission('manage_compliance_task_types'), asyncHandler(complianceTaskTypeController.index));
app.get('/compliance-task-types/create', requireAuth, requirePermission('manage_compliance_task_types'), asyncHandler(complianceTaskTypeController.createForm));
app.post('/compliance-task-types', requireAuth, requirePermission('manage_compliance_task_types'), verifyCsrf, asyncHandler(complianceTaskTypeController.create));
app.get('/compliance-task-types/:id/edit', requireAuth, requirePermission('manage_compliance_task_types'), asyncHandler(complianceTaskTypeController.editForm));
app.post('/compliance-task-types/:id/update', requireAuth, requirePermission('manage_compliance_task_types'), verifyCsrf, asyncHandler(complianceTaskTypeController.update));
app.post('/compliance-task-types/:id/toggle', requireAuth, requirePermission('manage_compliance_task_types'), verifyCsrf, asyncHandler(complianceTaskTypeController.toggleActive));
app.post('/compliance-task-types/:id/delete', requireAuth, requirePermission('manage_compliance_task_types'), verifyCsrf, asyncHandler(complianceTaskTypeController.remove));

app.get('/watermarks', requireAuth, requirePermission('manage_company_settings'), asyncHandler(watermarkController.index));
app.post('/watermarks/:which', requireAuth, requirePermission('manage_company_settings'), verifyCsrf, asyncHandler(watermarkController.update));
app.get('/reference-docs', requireAuth, asyncHandler(referenceDocController.index));
app.get('/reference-docs/custom/create', requireAuth, requirePermission('manage_company_settings'), asyncHandler(referenceDocController.customCreateForm));
app.post('/reference-docs/custom', requireAuth, requirePermission('manage_company_settings'), uploadLarge.single('file'), verifyCsrf, asyncHandler(referenceDocController.customCreate));
app.get('/reference-docs/custom/:id', requireAuth, asyncHandler(referenceDocController.customShow));
app.get('/reference-docs/custom/:id/edit', requireAuth, requirePermission('manage_company_settings'), asyncHandler(referenceDocController.customEditForm));
app.post('/reference-docs/custom/:id/update', requireAuth, requirePermission('manage_company_settings'), uploadLarge.single('file'), verifyCsrf, asyncHandler(referenceDocController.customUpdate));
app.post('/reference-docs/custom/:id/delete', requireAuth, requirePermission('manage_company_settings'), verifyCsrf, asyncHandler(referenceDocController.customDelete));
app.get('/reference-docs/custom/:id/download', requireAuth, asyncHandler(referenceDocController.customDownload));
app.get('/reference-docs/categories', requireAuth, requirePermission('manage_company_settings'), asyncHandler(referenceDocController.categoriesIndex));
app.post('/reference-docs/categories', requireAuth, requirePermission('manage_company_settings'), verifyCsrf, asyncHandler(referenceDocController.categoryCreate));
app.post('/reference-docs/categories/:id/update', requireAuth, requirePermission('manage_company_settings'), verifyCsrf, asyncHandler(referenceDocController.categoryUpdate));
app.post('/reference-docs/categories/:id/delete', requireAuth, requirePermission('manage_company_settings'), verifyCsrf, asyncHandler(referenceDocController.categoryDelete));
app.get('/reference-docs/:code', requireAuth, asyncHandler(referenceDocController.show));
app.get('/reference-docs/:code/edit', requireAuth, requirePermission('manage_company_settings'), asyncHandler(referenceDocController.edit));
app.post('/reference-docs/:code', requireAuth, requirePermission('manage_company_settings'), verifyCsrf, asyncHandler(referenceDocController.update));

// SOP viewer — reads docs/SOP/*.md live off disk, any logged-in staff member can view.
app.get('/getting-started', requireAuth, asyncHandler(gettingStartedController.show));
// Owner request (2 Nov 2026): illustrated supplier / logistics partner bill + payment guide.
app.get('/help/supplier-logistics-payments', requireAuth, asyncHandler(helpController.supplierLogisticsPayments));
app.get('/sop', requireAuth, asyncHandler(sopController.index));
app.get('/sop-assets/:file', requireAuth, asyncHandler(sopController.asset));
app.get('/sop-guides/:file', requireAuth, asyncHandler(sopController.guide)); // QA R11-N11
app.get('/sop/:chapter', requireAuth, asyncHandler(sopController.show));

// Gallery — reads docs/gallery/** live off disk, any logged-in staff member
// can view. No upload form: files are added directly on the server's
// filesystem (e.g. via FTP); folders double as categories with no code
// change needed.
app.get('/gallery', requireAuth, asyncHandler(galleryController.index));
app.get('/gallery/file', requireAuth, asyncHandler(galleryController.file));

// NOTE: deliberately "/company-assets", not "/assets" — that path collides
// with the static public/ folder (css/js/img), same reasoning as the PHP original.
app.get('/company-assets', requireAuth, requirePermission('manage_assets'), asyncHandler(assetController.index));
app.get('/company-assets/preview', requireAuth, asyncHandler(assetController.preview));
app.post('/company-assets/replace', requireAuth, requirePermission('manage_assets'), upload.single('file'), verifyCsrf, asyncHandler(assetController.replace));
app.post('/company-assets/:id/delete', requireAuth, requirePermission('delete_assets'), verifyCsrf, asyncHandler(assetController.remove));

app.get('/signatories', requireAuth, requirePermission('manage_signatories'), asyncHandler(signatoryController.index));
app.post('/signatories/designations', requireAuth, requirePermission('manage_signatories'), verifyCsrf, asyncHandler(signatoryController.createDesignation));
app.post('/signatories/designations/:id/toggle', requireAuth, requirePermission('manage_signatories'), verifyCsrf, asyncHandler(signatoryController.toggleDesignation));
app.post('/signatories/designations/:id/update', requireAuth, requirePermission('manage_signatories'), verifyCsrf, asyncHandler(signatoryController.updateDesignation));
app.post('/signatories/designations/:id/delete', requireAuth, requirePermission('manage_signatories'), verifyCsrf, asyncHandler(signatoryController.deleteDesignation));
app.post('/signatories/users/:id/eligibility', requireAuth, requirePermission('manage_signatories'), verifyCsrf, asyncHandler(signatoryController.setEligibility));
app.post('/signatories/users/:id/upload', requireAuth, requirePermission('manage_signatories'), upload.single('file'), verifyCsrf, asyncHandler(signatoryController.uploadUserAsset));
app.post('/signatories/user-assets/:id/deactivate', requireAuth, requirePermission('manage_signatories'), verifyCsrf, asyncHandler(signatoryController.deactivateUserAsset));
app.get('/signatories/user-assets/:id/preview', requireAuth, requirePermission('manage_signatories'), asyncHandler(signatoryController.previewUserAsset));
app.post('/signatories/global-default', requireAuth, requirePermission('manage_signatories'), verifyCsrf, asyncHandler(signatoryController.setGlobalDefault));
app.post('/signatories/document-types/:id', requireAuth, requirePermission('manage_signatories'), verifyCsrf, asyncHandler(signatoryController.setDocumentTypeDefault));

const requireSuperAdmin = asyncHandler(superAdminOnly.required());
app.get('/super-admin', requireAuth, requireSuperAdmin, asyncHandler(superAdminController.index));
// Owner decision 1 Nov 2026 (D-221): which roles may approve their own work (payment terms, document review, e-mail send).
app.get('/admin/self-approval', requireAuth, requireSuperAdmin, asyncHandler(require('./controllers/selfApprovalController').index));
app.post('/admin/self-approval', requireAuth, requireSuperAdmin, verifyCsrf, asyncHandler(require('./controllers/selfApprovalController').save));
app.post('/super-admin/delegations', requireAuth, requireSuperAdmin, verifyCsrf, asyncHandler(superAdminController.grantDelegation));
app.post('/super-admin/delegations/:id/revoke', requireAuth, requireSuperAdmin, verifyCsrf, asyncHandler(superAdminController.revokeDelegation));
app.post('/super-admin/set-permanent', requireAuth, requireSuperAdmin, verifyCsrf, asyncHandler(superAdminController.setPermanent));

// Test Mode (docs/schema.sql Section V) — Super Admin only, same tier as
// /super-admin itself, given how broadly it affects the whole system
// (client access, every business email, every admin settings screen).
app.get('/test-mode', requireAuth, requireSuperAdmin, asyncHandler(testModeController.index));
app.post('/test-mode/enable', requireAuth, requireSuperAdmin, verifyCsrf, asyncHandler(testModeController.enable));
app.post('/test-mode/disable', requireAuth, requireSuperAdmin, verifyCsrf, asyncHandler(testModeController.disable));
app.post('/test-mode/test-email', requireAuth, requireSuperAdmin, verifyCsrf, asyncHandler(testModeController.updateTestEmail));
app.post('/test-mode/delete-test-data', requireAuth, requireSuperAdmin, verifyCsrf, asyncHandler(testModeController.deleteTestData));

// Owner decision D-214, phase 4: the system coordinates — My tasks, owners per department, the cockpit, task due days.
app.get('/my-tasks', requireAuth, requirePermissionAny(['manage_orders', 'view_orders']), asyncHandler(coordinationController.myTasks));
app.get('/cockpit', requireAuth, requirePermission('view_cockpit'), requireReport('cockpit'), asyncHandler(coordinationController.cockpit));
app.get('/admin/task-types', requireAuth, requirePermission('manage_task_types'), asyncHandler(coordinationController.taskTypes));
app.post('/admin/task-types', requireAuth, requirePermission('manage_task_types'), verifyCsrf, asyncHandler(coordinationController.updateTaskTypes));
app.post('/orders/:id/department-owners', requireAuth, requirePermission('assign_department_owner'), checkOrderLock, verifyCsrf, asyncHandler(coordinationController.setOwner));

// Owner decision D-214, phase 3: Procurement — requirements raised by Sales, quotes, award, approval, receipt and quality check.
app.post('/orders/:id/purchase-requirements', requireAuth, requirePermission('raise_purchase_requirements'), checkOrderLock, verifyCsrf, asyncHandler(purchasingController.raise));
app.get('/procurement', requireAuth, requirePermissionAny(['manage_purchasing', 'approve_purchases']), asyncHandler(purchasingController.queue));
app.get('/procurement/suppliers', requireAuth, requirePermission('manage_purchasing'), asyncHandler(purchasingController.suppliers));
app.get('/procurement/:id', requireAuth, requirePermissionAny(['manage_purchasing', 'approve_purchases']), asyncHandler(purchasingController.show));
app.post('/procurement/:id/quotes', requireAuth, requirePermission('manage_purchasing'), verifyCsrf, asyncHandler(purchasingController.addQuote));
app.post('/procurement/:id/award', requireAuth, requirePermission('manage_purchasing'), verifyCsrf, asyncHandler(purchasingController.award));
app.post('/procurement/:id/renegotiate', requireAuth, requirePermission('see_purchase_limits'), verifyCsrf, asyncHandler(purchasingController.askRenegotiate)); // D-441
app.post('/procurement/:id/approve', requireAuth, requirePermission('approve_purchases'), verifyCsrf, asyncHandler(purchasingController.approve));
app.post('/procurement/:id/receive', requireAuth, requirePermission('manage_purchasing'), verifyCsrf, asyncHandler(purchasingController.receive));
app.post('/procurement/:id/cancel', requireAuth, requirePermission('manage_purchasing'), verifyCsrf, asyncHandler(purchasingController.cancel));

// Owner decision D-214: "Log in as" a department, switching, Admin "Preview as", and Admin → Departments.
app.get('/choose-department', requireAuth, asyncHandler(departmentController.chooseForm));
app.post('/choose-department', requireAuth, verifyCsrf, asyncHandler(departmentController.choose));
app.post('/switch-department', requireAuth, verifyCsrf, asyncHandler(departmentController.switchDepartment));
app.post('/admin/preview-as', requireAuth, requirePermission('manage_permissions'), verifyCsrf, asyncHandler(departmentController.previewStart));
app.post('/preview/exit', requireAuth, verifyCsrf, asyncHandler(departmentController.previewEnd));
// Owner decision D-257 (5 Nov 2026): divisions.
app.post('/divisions/choose', requireAuth, requirePermission('see_all_divisions'), verifyCsrf, asyncHandler(divisionController.choose));
app.get('/admin/divisions', requireAuth, requirePermission('manage_divisions'), asyncHandler(divisionController.index));
// D-431 (owner 25–26 Nov 2026): Admin › Brands — division names associates see; rules per brand (D-411 permission).
app.get('/admin/brands', requireAuth, requirePermissionAny(['manage_divisions', 'manage_associate_rules', 'manage_pricing']), asyncHandler(brandController.index));
app.post('/admin/brands', requireAuth, requirePermission('manage_divisions'), verifyCsrf, asyncHandler(brandController.create));
app.get('/admin/brands/:id', requireAuth, requirePermissionAny(['manage_divisions', 'manage_associate_rules', 'manage_pricing']), asyncHandler(brandController.show));
app.post('/admin/brands/:id', requireAuth, requirePermission('manage_divisions'), verifyCsrf, asyncHandler(brandController.update));
app.post('/admin/brands/:id/rules', requireAuth, requirePermission('manage_associate_rules'), verifyCsrf, asyncHandler(brandController.saveRules));
app.post('/users/:id/brand', requireAuth, requirePermission('manage_divisions'), verifyCsrf, asyncHandler(brandController.setUserBrand)); // D-432
app.post('/admin/brands/:id/pricing', requireAuth, requirePermission('manage_pricing'), verifyCsrf, asyncHandler(brandController.savePricing)); // D-435
app.post('/admin/brands/:id/ladder', requireAuth, requirePermission('manage_associate_rules'), verifyCsrf, asyncHandler(brandController.saveLadder));
app.get('/admin/divisions/:id', requireAuth, requirePermission('manage_divisions'), asyncHandler(divisionController.show));
app.post('/admin/divisions/:id/modules', requireAuth, requirePermission('manage_divisions'), verifyCsrf, asyncHandler(divisionController.saveModules));
app.post('/admin/divisions/:id/settings', requireAuth, requirePermission('manage_divisions'), verifyCsrf, asyncHandler(divisionController.saveSetting));
app.post('/admin/divisions/:id/settings/delete', requireAuth, requirePermission('manage_divisions'), verifyCsrf, asyncHandler(divisionController.deleteSetting));
app.post('/admin/divisions/:id/activate', requireAuth, requirePermission('manage_divisions'), verifyCsrf, asyncHandler(divisionController.activate));
app.post('/admin/divisions/:id/deactivate', requireAuth, requirePermission('manage_divisions'), verifyCsrf, asyncHandler(divisionController.deactivate));
app.post('/users/:id/division', requireAuth, requirePermission('manage_users'), verifyCsrf, asyncHandler(divisionController.setUserDivision));
app.post('/admin/departments/:id/division', requireAuth, requirePermission('manage_permissions'), verifyCsrf, asyncHandler(divisionController.setDepartmentDivision));
app.post('/admin/divisions/:id/starter-departments', requireAuth, requirePermission('manage_divisions'), verifyCsrf, asyncHandler(divisionController.starterDepartments));
app.post('/admin/divisions/:id/staff', requireAuth, requirePermission('manage_divisions'), verifyCsrf, asyncHandler(divisionController.addStaff));
// Owner decision D-257 Phase 2 (5 Nov 2026): Domestic Trade orders and the GST rates.
app.get('/admin/gst-rates', requireAuth, requirePermission('manage_divisions'), asyncHandler(gstRateController.index));
app.post('/admin/gst-rates', requireAuth, requirePermission('manage_divisions'), verifyCsrf, asyncHandler(gstRateController.store));
app.post('/admin/gst-rates/:id/toggle', requireAuth, requirePermission('manage_divisions'), verifyCsrf, asyncHandler(gstRateController.toggle));
app.get('/domestic/orders/create', requireAuth, requirePermission('manage_orders'), asyncHandler(domesticOrderController.create));
app.post('/domestic/orders', requireAuth, requirePermission('manage_orders'), verifyCsrf, asyncHandler(domesticOrderController.store));
app.post('/domestic/orders/:id/party', requireAuth, requirePermission('manage_orders'), verifyCsrf, asyncHandler(domesticOrderController.saveParty));
app.post('/domestic/orders/:id/lines', requireAuth, requirePermission('manage_orders'), verifyCsrf, asyncHandler(domesticOrderController.addLine));
app.post('/domestic/orders/:id/lines/:lineId/delete', requireAuth, requirePermission('manage_orders'), verifyCsrf, asyncHandler(domesticOrderController.removeLine));
app.post('/domestic/orders/:id/purchase', requireAuth, requirePermission('manage_orders'), verifyCsrf, asyncHandler(domesticOrderController.savePurchase));
app.post('/domestic/orders/:id/dispatch', requireAuth, requirePermission('manage_orders'), verifyCsrf, asyncHandler(domesticOrderController.saveDispatch));
app.post('/domestic/orders/:id/invoice-sent', requireAuth, requirePermission('manage_orders'), verifyCsrf, asyncHandler(domesticOrderController.invoiceSent));
app.post('/domestic/orders/:id/advance', requireAuth, requirePermission('manage_orders'), verifyCsrf, asyncHandler(domesticOrderController.advance));
app.post('/domestic/orders/:id/payments', requireAuth, requirePermission('manage_payments'), verifyCsrf, asyncHandler(domesticOrderController.recordPayment));
app.post('/domestic/orders/:id/documents', requireAuth, requirePermission('generate_documents'), verifyCsrf, asyncHandler(domesticOrderController.generate));
app.post('/clients/:id/gst', requireAuth, requirePermission('manage_orders'), verifyCsrf, asyncHandler(domesticOrderController.saveClientGst));
app.post('/domestic/orders/:id/zoho', requireAuth, requirePermission('ca_module_manage'), verifyCsrf, asyncHandler(domesticOrderController.pushZoho));
app.get('/domestic/orders/:id/zoho-check', requireAuth, requirePermission('ca_module_manage'), asyncHandler(domesticOrderController.zohoCheck));
// Owner decision D-257 Phase 3 (5 Nov 2026): Import & Distribution — imports, landed cost, stock, duty rates.
// /import/… belongs to the module "Import, stock and landed cost" (on for IMP only).
app.get('/import', requireAuth, requirePermission('view_purchase_prices'), asyncHandler(importController.index));
app.get('/import/create', requireAuth, requirePermission('manage_purchasing'), asyncHandler(importController.create));
app.get('/import/reports', requireAuth, requirePermission('view_purchase_prices'), asyncHandler(importController.reports));
app.post('/import', requireAuth, requirePermission('manage_purchasing'), verifyCsrf, asyncHandler(importController.store));
app.get('/import/:id', requireAuth, requirePermission('view_purchase_prices'), asyncHandler(importController.show));
app.post('/import/:id/po', requireAuth, requirePermission('manage_purchasing'), verifyCsrf, asyncHandler(importController.saveHeader));
app.post('/import/:id/po-document', requireAuth, requirePermission('view_purchase_prices'), verifyCsrf, asyncHandler(importController.poDocument));
app.post('/import/:id/lines', requireAuth, requirePermission('manage_purchasing'), verifyCsrf, asyncHandler(importController.addLine));
app.post('/import/:id/lines/:lineId/delete', requireAuth, requirePermission('manage_purchasing'), verifyCsrf, asyncHandler(importController.removeLine));
app.post('/import/:id/lc', requireAuth, requirePermission('manage_purchasing'), verifyCsrf, asyncHandler(importController.saveLc));
app.post('/import/:id/bl', requireAuth, requirePermission('manage_purchasing'), verifyCsrf, asyncHandler(importController.saveShipment));
app.post('/import/:id/clearance', requireAuth, requirePermission('manage_purchasing'), verifyCsrf, asyncHandler(importController.saveClearance));
app.post('/import/:id/igst-credit', requireAuth, requirePermission('manage_purchasing'), verifyCsrf, asyncHandler(importController.igstCredit));
app.post('/import/:id/payments', requireAuth, requirePermission('manage_payments'), verifyCsrf, asyncHandler(importController.recordPayment));
app.post('/import/:id/advance', requireAuth, requirePermission('manage_purchasing'), verifyCsrf, asyncHandler(importController.advance));
app.post('/import/:id/duty-payment', requireAuth, requirePermission('manage_payments'), verifyCsrf, asyncHandler(importController.dutyPayment));
app.post('/import/:id/zoho', requireAuth, requirePermission('ca_module_manage'), verifyCsrf, asyncHandler(importController.pushZoho));
app.get('/import/:id/zoho-check', requireAuth, requirePermission('ca_module_manage'), asyncHandler(importController.zohoCheck));
app.get('/admin/import-duty-rates', requireAuth, requirePermission('manage_divisions'), asyncHandler(importController.dutyRates));
app.post('/admin/import-duty-rates', requireAuth, requirePermission('manage_divisions'), verifyCsrf, asyncHandler(importController.storeDutyRate));
app.post('/admin/import-duty-rates/:id/toggle', requireAuth, requirePermission('manage_divisions'), verifyCsrf, asyncHandler(importController.toggleDutyRate));
// Owner decision D-257 Phase 4 (5 Nov 2026): Merchant Trade — deals, both legs, BL / switch BL, RBI checks.
// /merchant/… belongs to the module "Merchant trade" (on for MTT only).
app.get('/merchant', requireAuth, requirePermission('view_purchase_prices'), asyncHandler(merchantTradeController.index));
app.get('/merchant/create', requireAuth, requirePermission('manage_purchasing'), asyncHandler(merchantTradeController.create));
app.get('/merchant/reports', requireAuth, requirePermission('view_purchase_prices'), asyncHandler(merchantTradeController.reports));
app.post('/merchant', requireAuth, requirePermission('manage_purchasing'), verifyCsrf, asyncHandler(merchantTradeController.store));
app.get('/merchant/:id', requireAuth, requirePermission('view_purchase_prices'), asyncHandler(merchantTradeController.show));
app.post('/merchant/:id/deal', requireAuth, requirePermission('manage_purchasing'), verifyCsrf, asyncHandler(merchantTradeController.saveHeader));
app.post('/merchant/:id/lines', requireAuth, requirePermission('manage_purchasing'), verifyCsrf, asyncHandler(merchantTradeController.addLine));
app.post('/merchant/:id/lines/:lineId/delete', requireAuth, requirePermission('manage_purchasing'), verifyCsrf, asyncHandler(merchantTradeController.removeLine));
app.post('/merchant/:id/backing', requireAuth, requirePermission('manage_purchasing'), verifyCsrf, asyncHandler(merchantTradeController.saveBacking));
app.post('/merchant/:id/bl', requireAuth, requirePermission('manage_purchasing'), verifyCsrf, asyncHandler(merchantTradeController.saveShipment));
app.post('/merchant/:id/bank-documents', requireAuth, requirePermission('manage_purchasing'), verifyCsrf, asyncHandler(merchantTradeController.saveDocument));
app.post('/merchant/:id/payments', requireAuth, requirePermission('manage_payments'), verifyCsrf, asyncHandler(merchantTradeController.recordPayment));
app.post('/merchant/:id/advance', requireAuth, requirePermission('manage_purchasing'), verifyCsrf, asyncHandler(merchantTradeController.advance));
app.post('/merchant/:id/document', requireAuth, requirePermission('view_purchase_prices'), verifyCsrf, asyncHandler(merchantTradeController.document));
app.post('/merchant/:id/zoho', requireAuth, requirePermission('ca_module_manage'), verifyCsrf, asyncHandler(merchantTradeController.pushZoho));
app.get('/merchant/:id/zoho-check', requireAuth, requirePermission('ca_module_manage'), asyncHandler(merchantTradeController.zohoCheck));
app.get('/admin/departments', requireAuth, requirePermission('manage_permissions'), asyncHandler(departmentAdminController.index));
app.post('/admin/departments', requireAuth, requirePermission('manage_permissions'), verifyCsrf, asyncHandler(departmentAdminController.createDepartment));
app.post('/admin/departments/:id/update', requireAuth, requirePermission('manage_permissions'), verifyCsrf, asyncHandler(departmentAdminController.updateDepartment));
app.post('/admin/designations', requireAuth, requirePermission('manage_permissions'), verifyCsrf, asyncHandler(departmentAdminController.createDesignation));
app.post('/admin/designations/:id/update', requireAuth, requirePermission('manage_permissions'), verifyCsrf, asyncHandler(departmentAdminController.updateDesignation));
app.post('/users/:id/memberships', requireAuth, requirePermission('manage_users'), verifyCsrf, asyncHandler(departmentAdminController.addMembership));
app.post('/users/:id/memberships/:membershipId/end', requireAuth, requirePermission('manage_users'), verifyCsrf, asyncHandler(departmentAdminController.endMembership));

app.get('/admin/permissions', requireAuth, requirePermission('manage_permissions'), asyncHandler(permissionAdminController.index));
app.post('/admin/permissions/grant', requireAuth, requirePermission('manage_permissions'), verifyCsrf, asyncHandler(permissionAdminController.grantOverride));
app.post('/admin/permissions/:id/remove', requireAuth, requirePermission('manage_permissions'), verifyCsrf, asyncHandler(permissionAdminController.removeOverride));
app.post('/admin/roles', requireAuth, requirePermission('manage_permissions'), verifyCsrf, asyncHandler(permissionAdminController.roleCreate));
app.get('/admin/roles/:id/edit', requireAuth, requirePermission('manage_permissions'), asyncHandler(permissionAdminController.roleEditForm));
app.post('/admin/roles/:id/update', requireAuth, requirePermission('manage_permissions'), verifyCsrf, asyncHandler(permissionAdminController.roleUpdate));
app.post('/admin/roles/:id/delete', requireAuth, requirePermission('manage_permissions'), verifyCsrf, asyncHandler(permissionAdminController.roleDelete));
app.get('/admin/roles/:id/permissions', requireAuth, requirePermission('manage_permissions'), asyncHandler(permissionAdminController.rolePermissionsForm));
app.post('/admin/roles/:id/permissions', requireAuth, requirePermission('manage_permissions'), verifyCsrf, asyncHandler(permissionAdminController.rolePermissionsUpdate));
app.post('/admin/permission-definitions', requireAuth, requirePermission('manage_permissions'), verifyCsrf, asyncHandler(permissionAdminController.permissionCreate));
app.get('/admin/permission-definitions/:id/edit', requireAuth, requirePermission('manage_permissions'), asyncHandler(permissionAdminController.permissionEditForm));
app.post('/admin/permission-definitions/:id/update', requireAuth, requirePermission('manage_permissions'), verifyCsrf, asyncHandler(permissionAdminController.permissionUpdate));
app.post('/admin/permission-definitions/:id/delete', requireAuth, requirePermission('manage_permissions'), verifyCsrf, asyncHandler(permissionAdminController.permissionDelete));

// --- Phase B: clients / orders / stage gates / document generation ---
app.get('/clients', requireAuth, requirePermissionAny(['manage_orders', 'view_clients']), asyncHandler(clientsController.index));
app.get('/clients/inactive', requireAuth, requirePermissionAny(['manage_orders', 'view_clients']), asyncHandler(clientsController.inactiveIndex));
app.get('/clients/create', requireAuth, requirePermission('manage_orders'), asyncHandler(clientsController.create));
app.post('/clients', requireAuth, requirePermission('manage_orders'), verifyCsrf, asyncHandler(clientsController.store));
app.get('/clients/:id/duplicate', requireAuth, requirePermission('manage_orders'), asyncHandler(clientsController.duplicateForm));
app.post('/clients/:id/duplicate', requireAuth, requirePermission('manage_orders'), verifyCsrf, asyncHandler(clientsController.duplicateStore));
app.get('/clients/:id', requireAuth, requirePermissionAny(['manage_orders', 'view_clients']), asyncHandler(clientsController.show));
app.get('/clients/:id/edit', requireAuth, requirePermission('manage_orders'), asyncHandler(clientsController.editForm));
app.post('/clients/:id/update', requireAuth, requirePermission('manage_orders'), verifyCsrf, asyncHandler(clientsController.update));
// Batch 3 #12 — separate endpoint, deliberately NOT gated by the data-lock check inside update() above.
app.post('/clients/:id/agreement-footer', requireAuth, requirePermission('manage_orders'), verifyCsrf, asyncHandler(clientsController.updateAgreementFooter));
// Item 2 — agreement file upload + expiry + force-expire + renew (schema.sql Section BE).
app.post('/clients/:id/agreement/upload', requireAuth, requirePermission('manage_orders'), uploadLarge.single('agreement_file'), verifyCsrf, asyncHandler(clientsController.uploadAgreement));
app.post('/clients/:id/agreement/force-expire', requireAuth, requirePermission('manage_orders'), verifyCsrf, asyncHandler(clientsController.forceExpireAgreement));
app.post('/clients/:id/agreement/renew', requireAuth, requirePermission('manage_orders'), uploadLarge.single('agreement_file'), verifyCsrf, asyncHandler(clientsController.renewAgreement));
app.get('/clients/:id/agreement/download', requireAuth, requirePermission('manage_orders'), asyncHandler(clientsController.downloadAgreement));
app.post('/clients/:id/toggle-active', requireAuth, requirePermission('manage_orders'), verifyCsrf, asyncHandler(clientsController.toggleActive));
// Owner decision D-394: quick-quote prospects — keep longer, e-mail the Public Quotation Form.
app.post('/clients/:id/prospect-keep', requireAuth, requirePermission('manage_orders'), verifyCsrf, asyncHandler(clientsController.keepProspect));
app.post('/clients/:id/send-quotation-form', requireAuth, requirePermission('manage_orders'), verifyCsrf, asyncHandler(clientsController.sendQuotationForm));
// Batch 3 #13b — free-form extra documents attached to this client (schema.sql Section AZ).
app.post('/clients/:id/additional-documents', requireAuth, requirePermission('manage_orders'), uploadLarge.single('document'), verifyCsrf, asyncHandler(clientsController.uploadAdditionalDocument));
app.post('/clients/:id/additional-documents/:fileId/delete', requireAuth, requirePermission('manage_orders'), verifyCsrf, asyncHandler(clientsController.deleteAdditionalDocument));
app.get('/clients/:id/additional-documents/removed', requireAuth, requirePermission('manage_orders'), asyncHandler(clientsController.showRemovedAdditionalDocuments));
// docs/schema.sql Section AV — the per-client flag is a manage_company_settings action (same tier as other
// global/client-config toggles); the impersonation action itself re-checks that flag plus the global switch
// inside clientsController.impersonate(), on top of its own impersonate_client permission gate here.
app.post('/clients/:id/impersonation-allowed', requireAuth, requirePermission('manage_company_settings'), verifyCsrf, asyncHandler(clientsController.setImpersonationAllowed));
app.post('/clients/:id/order-history-visibility', requireAuth, requirePermission('manage_company_settings'), verifyCsrf, asyncHandler(clientsController.setOrderHistoryVisibilityOverride));
app.post('/clients/:id/document-downloads-visibility', requireAuth, requirePermission('manage_company_settings'), verifyCsrf, asyncHandler(clientsController.setDocumentDownloadsVisibilityOverride));
app.post('/clients/:id/impersonate', requireAuth, requirePermission('impersonate_client'), verifyCsrf, asyncHandler(clientsController.impersonate));
app.post('/clients/:id/reset-password', requireAuth, requirePermission('manage_company_settings'), verifyCsrf, asyncHandler(clientsController.resetPortalPassword));

// Staff review queue for public quotation-details submissions.
app.get('/client-intake', requireAuth, requirePermission('manage_orders'), asyncHandler(clientIntakeReviewController.index));
app.post('/client-intake/:id/accept', requireAuth, requirePermission('manage_orders'), verifyCsrf, asyncHandler(clientIntakeReviewController.accept));
// Owner decision D-394: a request from a prospect's e-mail updates that prospect (see each change first).
app.get('/client-intake/:id/update-prospect', requireAuth, requirePermission('manage_orders'), asyncHandler(clientIntakeReviewController.updateProspectForm));
app.post('/client-intake/:id/update-prospect', requireAuth, requirePermission('manage_orders'), verifyCsrf, asyncHandler(clientIntakeReviewController.updateProspect));
app.post('/client-intake/:id/reject', requireAuth, requirePermission('manage_orders'), verifyCsrf, asyncHandler(clientIntakeReviewController.reject));
app.post('/client-intake/:id/resend-link', requireAuth, requirePermission('manage_orders'), verifyCsrf, asyncHandler(clientIntakeReviewController.resendLink));

app.get('/pi-intake-review', requireAuth, requirePermission('manage_orders'), asyncHandler(piIntakeReviewController.index));
app.post('/pi-intake-review/:id/accept', requireAuth, requirePermission('manage_orders'), verifyCsrf, asyncHandler(piIntakeReviewController.accept));
app.post('/pi-intake-review/:id/reject', requireAuth, requirePermission('manage_orders'), verifyCsrf, asyncHandler(piIntakeReviewController.reject));
app.get('/reorder-requests', requireAuth, requirePermission('manage_orders'), asyncHandler(reorderRequestController.index));
app.get('/reorder-requests/:id', requireAuth, requirePermission('manage_orders'), asyncHandler(reorderRequestController.show));
app.post('/reorder-requests/:id/approve', requireAuth, requirePermission('manage_orders'), verifyCsrf, asyncHandler(reorderRequestController.approve));
app.post('/reorder-requests/:id/reject', requireAuth, requirePermission('manage_orders'), verifyCsrf, asyncHandler(reorderRequestController.reject));

app.get('/orders', requireAuth, requirePermissionAny(['manage_orders', 'view_orders']), asyncHandler(ordersController.index));
app.get('/orders/archived', requireAuth, requirePermission('view_archived_orders'), asyncHandler(ordersController.archivedIndex));
app.get('/orders/create', requireAuth, requirePermission('manage_orders'), asyncHandler(ordersController.create));
app.post('/orders', requireAuth, requirePermission('manage_orders'), verifyCsrf, asyncHandler(ordersController.store));
app.get('/orders/:id', requireAuth, requirePermissionAny(['manage_orders', 'view_orders']), asyncHandler(ordersController.show));
app.post('/orders/:id/assignees', requireAuth, requirePermission('assign_order_owner'), verifyCsrf, asyncHandler(ordersController.addAssignee));
app.post('/orders/:id/assignees/:userId/remove', requireAuth, requirePermission('assign_order_owner'), verifyCsrf, asyncHandler(ordersController.removeAssignee));
app.get('/orders/:id/edit', requireAuth, requirePermission('manage_orders'), asyncHandler(ordersController.editDetails));
app.post('/orders/:id/edit', requireAuth, requirePermission('manage_orders'), checkOrderLock, verifyCsrf, asyncHandler(ordersController.updateDetails));
app.post('/orders/:id/archive', requireAuth, requirePermission('manage_orders'), verifyCsrf, asyncHandler(ordersController.archive));
app.post('/orders/:id/unarchive', requireAuth, requirePermission('manage_orders'), verifyCsrf, asyncHandler(ordersController.unarchive));
app.post('/orders/:id/duplicate', requireAuth, requirePermission('manage_orders'), verifyCsrf, asyncHandler(ordersController.duplicateOrder));
app.post('/orders/:id/products', requireAuth, requirePermission('manage_orders'), checkOrderLock, verifyCsrf, asyncHandler(ordersController.addProduct));
app.post('/orders/:id/quality-documents', requireAuth, requirePermissionAny(['manage_orders', 'manage_purchasing']), checkOrderLock, uploadLarge.single('file'), verifyCsrf, asyncHandler(require('./controllers/orderQualityDocumentController').save)); // D-257 0B
app.post('/orders/:id/products/:productId', requireAuth, requirePermission('manage_orders'), checkOrderLock, verifyCsrf, asyncHandler(ordersController.updateProduct));
app.post('/orders/:id/products/:productId/delete', requireAuth, requirePermission('manage_orders'), checkOrderLock, verifyCsrf, asyncHandler(ordersController.deleteProduct));
// Owner decision D-245 P2: a line below the floor goes to the MD; only the MD approves it (never below the minimum price).
app.post('/orders/:id/products/:productId/price-approval-request', requireAuth, requirePermission('manage_orders'), checkOrderLock, verifyCsrf, asyncHandler(ordersController.requestLinePriceApproval));
app.get('/orders/:id/products/:productId/price-approval', requireAuth, requirePermission('manage_pricing'), asyncHandler(ordersController.linePriceApproval));
app.post('/orders/:id/products/:productId/price-approval', requireAuth, requirePermission('manage_pricing'), checkOrderLock, verifyCsrf, asyncHandler(ordersController.approveLinePrice));
app.post('/orders/:id/products/:productId/todays-price', requireAuth, requirePermission('manage_orders'), checkOrderLock, verifyCsrf, asyncHandler(ordersController.useTodaysPrice));
app.post('/orders/:id/products/:productId/duplicate', requireAuth, requirePermission('manage_orders'), checkOrderLock, verifyCsrf, asyncHandler(ordersController.duplicateProduct));
app.post('/orders/:id/buyer-po', requireAuth, requirePermission('manage_orders'), checkOrderLock, verifyCsrf, asyncHandler(ordersController.recordBuyerPo));
app.post('/orders/:id/buyer-po/received-date', requireAuth, requirePermission('manage_orders'), checkOrderLock, verifyCsrf, asyncHandler(ordersController.correctBuyerPoReceivedDate));
app.post('/orders/:id/buyer-po/documents', requireAuth, requirePermission('manage_orders'), uploadLarge.single('document'), checkOrderLock, verifyCsrf, asyncHandler(ordersController.uploadBuyerPoDocument));
// Batch 3 #13b — free-form extra documents attached to this order (schema.sql Section AZ).
app.post('/orders/:id/additional-documents', requireAuth, requirePermissionAny(['manage_orders', 'upload_order_documents']), uploadLarge.single('document'), checkOrderLock, verifyCsrf, asyncHandler(ordersController.uploadAdditionalDocument));
app.post('/orders/:id/additional-documents/:fileId/delete', requireAuth, requirePermission('manage_orders'), checkOrderLock, verifyCsrf, asyncHandler(ordersController.deleteAdditionalDocument));
app.get('/orders/:id/additional-documents/removed', requireAuth, requirePermission('manage_orders'), asyncHandler(ordersController.showRemovedAdditionalDocuments));
app.get('/ca', requireAuth, requirePermission('ca_module_view'), requireReport('ca_reports'), asyncHandler(caController.index));
app.get('/ca/cafin-export', requireAuth, requirePermission('view_cafin'), requireReport('cafin'), asyncHandler(caController.cafinExport));
app.get('/ca/reports', requireAuth, requirePermission('ca_module_view'), requireReport('ca_reports'), asyncHandler(caController.reports));
app.get('/ca/zoho-sync', requireAuth, requirePermission('ca_module_manage'), asyncHandler(caController.zohoSync));
app.post('/ca/zoho-sync/run', requireAuth, requirePermission('ca_module_manage'), verifyCsrf, asyncHandler(caController.runZohoSync));
// Owner decision 2 Nov 2026 (D-238): send every client and product to Zoho Books again.
app.post('/ca/zoho-sync/repush-master-data', requireAuth, requirePermission('ca_module_manage'), verifyCsrf, asyncHandler(caController.repushMasterData));
app.get('/orders/:id/zoho-check', requireAuth, requirePermission('ca_module_manage'), asyncHandler(caController.orderZohoCheck));
// Owner 2 Nov 2026 (point 16): sync one order's records to Zoho Books from the order page.
app.post('/orders/:id/zoho-sync', requireAuth, requirePermission('ca_module_manage'), verifyCsrf, asyncHandler(caController.syncOrderToZoho));
app.get('/ca/expenses', requireAuth, requirePermission('ca_module_view'), requireReport('ca_reports', 'all'), asyncHandler(caController.expenses));
app.get('/ca/tds-summary', requireAuth, requirePermission('ca_module_view'), requireReport('ca_reports', 'all'), asyncHandler(caController.tdsSummary));
app.post('/ca/expenses/:id/tds', requireAuth, requirePermission('inr_actual_edit'), verifyCsrf, asyncHandler(caController.setExpenseTds));
app.post('/ca/expenses/:id/link-order', requireAuth, requirePermission('inr_actual_edit'), verifyCsrf, asyncHandler(caController.linkExpenseToOrder));
app.post('/orders/:id/ca-internal-doc/toggle', requireAuth, requirePermission('ca_internal_doc_manage'), checkOrderLock, verifyCsrf, asyncHandler(caController.toggleInternalDoc));
app.post('/orders/:id/ca-internal-doc/generate', requireAuth, requirePermission('ca_internal_doc_manage'), verifyCsrf, asyncHandler(caController.generateInternalDoc));
app.post('/orders/:id/export-benefits', requireAuth, requirePermissionAny(['manage_order_financials', 'manage_export_benefit_claims']), checkOrderLock, verifyCsrf, asyncHandler(orderFinancialsController.addExportBenefit));
app.post('/orders/:id/export-benefits/:benefitId/received', requireAuth, requirePermission('manage_order_financials'), checkOrderLock, verifyCsrf, asyncHandler(orderFinancialsController.markExportBenefitReceived));
app.post('/orders/:id/financials/costs-confirmed', requireAuth, requirePermission('manage_order_financials'), checkOrderLock, verifyCsrf, asyncHandler(orderFinancialsController.confirmCosts));
app.post('/orders/:id/financials/complete', requireAuth, requirePermission('manage_order_financials'), checkOrderLock, verifyCsrf, asyncHandler(orderFinancialsController.completeFinancials));
app.post('/orders/:id/export-benefits/save-all', requireAuth, requirePermission('manage_order_financials'), checkOrderLock, verifyCsrf, asyncHandler(orderFinancialsController.saveExportBenefits));
app.post('/orders/:id/export-benefits/skip', requireAuth, requirePermission('manage_order_financials'), checkOrderLock, verifyCsrf, asyncHandler(orderFinancialsController.skipExportBenefitClaim));
app.post('/orders/:id/export-benefits/:benefitId/correct', requireAuth, requirePermission('manage_order_financials'), checkOrderLock, verifyCsrf, asyncHandler(orderFinancialsController.correctExportBenefit));
app.post('/orders/:id/export-benefits/:benefitId/delete', requireAuth, requirePermission('manage_order_financials'), checkOrderLock, verifyCsrf, asyncHandler(orderFinancialsController.deleteExportBenefit));
app.post('/orders/:id/financials/skip', requireAuth, requirePermission('manage_order_financials'), checkOrderLock, verifyCsrf, asyncHandler(orderFinancialsController.skipFinancials));
app.post('/orders/:id/financials/skip/undo', requireAuth, requirePermission('manage_order_financials'), checkOrderLock, verifyCsrf, asyncHandler(orderFinancialsController.undoSkipFinancials));
app.post('/orders/:id/export-benefit-schemes', requireAuth, requirePermissionAny(['manage_order_financials', 'manage_export_benefit_claims']), checkOrderLock, verifyCsrf, asyncHandler(orderFinancialsController.setExportBenefitSchemeStatus));
// Owner decision (2 Nov 2026, gap-list Q-6): ECGC buyer limit + shipment declaration, claim tracking, Missing eBRC / FIRC report.
const complianceTrackingController = require('./controllers/complianceTrackingController');
app.post('/clients/:id/ecgc', requireAuth, requirePermissionAny(['manage_export_benefit_claims', 'ca_module_manage']), uploadLarge.single('ecgc_limit_file'), verifyCsrf, asyncHandler(complianceTrackingController.saveClientEcgc));
app.post('/orders/:id/ecgc-declaration', requireAuth, requirePermissionAny(['manage_export_benefit_claims', 'ca_module_manage']), checkOrderLock, verifyCsrf, asyncHandler(complianceTrackingController.declareShipment));
app.post('/orders/:id/export-benefits/:benefitId/tracking', requireAuth, requirePermissionAny(['manage_export_benefit_claims', 'manage_order_financials']), checkOrderLock, verifyCsrf, asyncHandler(complianceTrackingController.saveClaimTracking));
app.get('/reports/missing-ebrc', requireAuth, requirePermissionAny(['ca_module_view', 'manage_export_benefit_claims', 'manage_order_financials']), requireReport('missing_ebrc'), asyncHandler(complianceTrackingController.missingEbrcReport));
app.post('/orders/:id/lc-details', requireAuth, requirePermission('manage_order_financials'), upload.single('lc_file'), checkOrderLock, verifyCsrf, asyncHandler(orderFinancialsController.saveLcDetails));
app.post('/orders/:id/lc-received', requireAuth, requirePermission('manage_order_financials'), checkOrderLock, verifyCsrf, asyncHandler(orderFinancialsController.recordLcReceived));
app.post('/orders/:id/payment/lc/firc', requireAuth, requirePermission('inr_actual_edit'), checkOrderLock, verifyCsrf, asyncHandler(orderFinancialsController.recordLcFirc));
app.post('/orders/:id/inspection-fee', requireAuth, requirePermission('manage_order_financials'), checkOrderLock, verifyCsrf, asyncHandler(orderFinancialsController.saveInspectionFee));
app.post('/orders/:id/travel-expenses', requireAuth, requirePermission('manage_order_financials'), checkOrderLock, verifyCsrf, asyncHandler(orderFinancialsController.saveTravelExpenses));
// Team incentives and associates (owner decision 2026-10-30).
app.get('/incentives/settings', requireAuth, requirePermission('manage_incentives'), asyncHandler(incentiveController.settings));
app.post('/incentives/settings', requireAuth, requirePermission('manage_incentives'), verifyCsrf, asyncHandler(incentiveController.saveSettings));
// Owner decision 2 Nov 2026 (point 4): the Agreements register.
const agreementController = require('./controllers/agreementController');
app.get('/agreements', requireAuth, requirePermissionAny(['view_agreements', 'manage_agreements']), asyncHandler(agreementController.index));
app.get('/agreements/new', requireAuth, requirePermission('manage_agreements'), asyncHandler(agreementController.create));
app.post('/agreements', requireAuth, requirePermission('manage_agreements'), uploadLarge.single('agreement_file'), verifyCsrf, asyncHandler(agreementController.save));
app.get('/agreements/:id/edit', requireAuth, requirePermission('manage_agreements'), asyncHandler(agreementController.edit));
app.post('/agreements/:id/update', requireAuth, requirePermission('manage_agreements'), uploadLarge.single('agreement_file'), verifyCsrf, asyncHandler(agreementController.save));
app.post('/agreements/:id/terminate', requireAuth, requirePermission('manage_agreements'), verifyCsrf, asyncHandler(agreementController.terminate));
app.get('/agreements/:id/file', requireAuth, requirePermissionAny(['view_agreements', 'manage_agreements']), asyncHandler(agreementController.download));
// Associates — staff side (owner decision 1 Nov 2026, "AS all as recommended").
app.get('/associates', requireAuth, requirePermissionAny(['view_associates', 'manage_associates', 'manage_associate_bank']), asyncHandler(associateAdminController.index));
app.get('/associates/new', requireAuth, requirePermission('manage_associates'), asyncHandler(associateAdminController.create));
// Owner decision D-255 (5 Nov 2026): associate price requests (queue, manual pricing) and an associate's price access.
const priceRequestController = require('./controllers/priceRequestController');
app.get('/associates/price-requests', requireAuth, requirePermissionAny(['view_price_buildup', 'manage_pricing']), asyncHandler(priceRequestController.index));
app.post('/associates/price-requests/:id/price', requireAuth, requirePermission('manage_pricing'), verifyCsrf, asyncHandler(priceRequestController.price));
app.get('/associates/:id/price-access', requireAuth, requirePermission('manage_pricing'), asyncHandler(priceRequestController.access));
app.post('/associates/:id/price-access', requireAuth, requirePermission('manage_pricing'), verifyCsrf, asyncHandler(priceRequestController.saveAccess));
app.post('/associates', requireAuth, requirePermission('manage_associates'), uploadLarge.single('agreement_file'), verifyCsrf, asyncHandler(associateAdminController.save));
// Owner decision D-253 (4 Nov 2026, A1): associate self-registration through the MD's one-use link.
const associateRegistrationController = require('./controllers/associateRegistrationController');
app.get('/associates/registrations', requireAuth, requirePermission('manage_associates'), asyncHandler(associateRegistrationController.index));
app.post('/associates/registrations/links', requireAuth, requirePermission('manage_associates'), verifyCsrf, asyncHandler(associateRegistrationController.createLink));
app.post('/associates/registrations/links/:id/cancel', requireAuth, requirePermission('manage_associates'), verifyCsrf, asyncHandler(associateRegistrationController.cancelLink));
app.post('/associates/registrations/settings', requireAuth, requirePermission('manage_associates'), verifyCsrf, asyncHandler(associateRegistrationController.saveSettings));
app.post('/associates/registrations/:id/accept', requireAuth, requirePermission('manage_associates'), verifyCsrf, asyncHandler(associateRegistrationController.accept));
app.post('/associates/registrations/:id/reject', requireAuth, requirePermission('manage_associates'), verifyCsrf, asyncHandler(associateRegistrationController.reject));
// D-261 (owner approval 6 Nov 2026): associate portal access levels — only the MD changes them (checked in the service).
const associateAccessController = require('./controllers/associateAccessController');
app.get('/associates/access-levels', requireAuth, requirePermissionAny(['view_associates', 'manage_associates', 'manage_associate_rules']), asyncHandler(associateAccessController.levels));
app.post('/associates/access-levels', requireAuth, requirePermission('manage_associate_rules'), verifyCsrf, asyncHandler(associateAccessController.saveLevels));
app.post('/associates/:id/access', requireAuth, requirePermissionAny(['manage_associates', 'manage_associate_rules']), verifyCsrf, asyncHandler(associateAccessController.setLevel));
app.post('/associates/:id/access/not-yet', requireAuth, requirePermissionAny(['manage_associates', 'manage_associate_rules']), verifyCsrf, asyncHandler(associateAccessController.notYet));
app.get('/associates/ladder', requireAuth, requirePermissionAny(['manage_associates', 'manage_associate_rules']), asyncHandler(associateAdminController.ladder));
app.post('/associates/ladder', requireAuth, requirePermissionAny(['manage_associates', 'manage_associate_rules']), verifyCsrf, asyncHandler(associateAdminController.saveLadder));
// D-450 / D-454: Option 2 (per-client rate card) — company defaults, an associate's next agreement, a client's rates.
app.post('/associates/rate-card-settings', requireAuth, requirePermission('manage_associate_rules'), verifyCsrf, asyncHandler(associateAdminController.saveRateCardSettings));
app.post('/associates/:id/rate-card/next', requireAuth, requirePermission('manage_associate_rules'), verifyCsrf, asyncHandler(associateAdminController.saveNextAgreement));
app.post('/associates/:id/clients/:clientId/rates', requireAuth, requirePermission('manage_associate_rules'), verifyCsrf, asyncHandler(associateAdminController.saveClientRates));
app.get('/reports/associates', requireAuth, requirePermission('manage_associates'), asyncHandler(associateAdminController.report));
app.get('/associates/:id', requireAuth, requirePermissionAny(['view_associates', 'manage_associates', 'manage_associate_bank']), asyncHandler(associateAdminController.show));
app.get('/associates/:id/edit', requireAuth, requirePermission('manage_associates'), asyncHandler(associateAdminController.edit));
app.post('/associates/:id/update', requireAuth, requirePermission('manage_associates'), uploadLarge.single('agreement_file'), verifyCsrf, asyncHandler(associateAdminController.save));
app.post('/associates/:id/status', requireAuth, requirePermission('manage_associates'), verifyCsrf, asyncHandler(associateAdminController.changeStatus));
app.post('/associates/:id/brand', requireAuth, requirePermission('manage_divisions'), verifyCsrf, asyncHandler(associateAdminController.changeBrand)); // D-431
app.post('/associates/:id/portal/invite', requireAuth, requirePermission('manage_associates'), verifyCsrf, asyncHandler(associateAdminController.invitePortal));
app.post('/associates/:id/portal/disable', requireAuth, requirePermission('manage_associates'), verifyCsrf, asyncHandler(associateAdminController.disablePortal));
app.get('/associates/:id/view-as', requireAuth, requirePermission('manage_associates'), asyncHandler(associateAdminController.viewAs));
app.post('/associates/:id/agreement-generate', requireAuth, requirePermission('manage_associates'), verifyCsrf, asyncHandler(associateAdminController.generateAgreement)); // D-445 / D-451
app.get('/associates/:id/agreement', requireAuth, requirePermission('manage_associates'), asyncHandler(associateAdminController.downloadAgreement));
app.post('/associates/:id/agreement-documents/:docId/make-available', requireAuth, requirePermission('manage_associates'), verifyCsrf, asyncHandler(associateAdminController.makeAgreementAvailable)); // D-475
app.get('/associates/:id/agreement-documents/:docId/download', requireAuth, requirePermission('manage_associates'), asyncHandler(associateAdminController.downloadAgreementDocument)); // D-475
app.post('/associates/:id/agreement-signed-by-both', requireAuth, requirePermission('manage_associates'), uploadLarge.single('document'), verifyCsrf, asyncHandler(associateAdminController.uploadAgreementSignedByBoth)); // D-475
app.post('/associates/:id/agreement-signed-by-both/replace', requireAuth, requirePermission('manage_associates'), uploadLarge.single('document'), verifyCsrf, asyncHandler(associateAdminController.replaceAgreementSignedByBoth)); // D-476
app.get('/associates/:id/agreement-finals/:finalId/download', requireAuth, requirePermission('manage_associates'), asyncHandler(associateAdminController.downloadAgreementFinal)); // D-476
app.post('/associates/:id/clients', requireAuth, requirePermission('manage_associates'), verifyCsrf, asyncHandler(associateAdminController.linkClient));
app.post('/associates/:id/invitations/:invId/expiry', requireAuth, requirePermission('manage_associates'), verifyCsrf, asyncHandler(associateAdminController.changeLinkExpiry)); // D-483
app.post('/associates/:id/invitations/:invId/end', requireAuth, requirePermission('manage_associates'), verifyCsrf, asyncHandler(associateAdminController.endLink)); // D-483
app.post('/associates/:id/clients/:clientId/unlink', requireAuth, requirePermission('manage_associates'), verifyCsrf, asyncHandler(associateAdminController.unlinkClient));
app.post('/associates/:id/bank', requireAuth, requirePermission('manage_associate_bank'), uploadLarge.single('proof_file'), verifyCsrf, asyncHandler(associateAdminController.addBank));
app.post('/associates/:id/bank/:bankId/check', requireAuth, requirePermission('manage_associate_bank'), verifyCsrf, asyncHandler(associateAdminController.firstCheck));
app.post('/associates/:id/bank/:bankId/verify', requireAuth, requirePermission('manage_associate_bank'), verifyCsrf, asyncHandler(associateAdminController.verifyBank));
app.post('/associates/:id/bank/:bankId/reject', requireAuth, requirePermission('manage_associate_bank'), verifyCsrf, asyncHandler(associateAdminController.rejectBank));
// Owner decisions 11 Nov 2026 (D-291, D-293): remind the associate to confirm new bank details; the MD sets the commission rule.
app.post('/associates/:id/bank/:bankId/remind', requireAuth, requirePermission('manage_associate_bank'), verifyCsrf, asyncHandler(associateAdminController.remindBank));
app.get('/associates/:id/commission-rule', requireAuth, requirePermission('manage_associate_rules'), asyncHandler(associateAdminController.commissionRule));
app.post('/associates/:id/commission-rule', requireAuth, requirePermission('manage_associate_rules'), verifyCsrf, asyncHandler(associateAdminController.saveCommissionRule));
// D-410 (24 Nov 2026): this associate's own choice of what the client's price includes (MD only, with a reason).
// D-410 (8): payment advices — staff download (manage_associates) and the MD's correction (Rev n, reason).
app.get('/associates/:id/payment-advices/:adviceId/:format', requireAuth, requirePermission('manage_associates'), asyncHandler(associateAdminController.paymentAdvice));
app.post('/associates/:id/payment-advices/:adviceId/revise', requireAuth, requirePermission('manage_associate_rules'), verifyCsrf, asyncHandler(associateAdminController.revisePaymentAdvice));
app.post('/associates/:id/price-rule', requireAuth, requirePermission('manage_pricing'), verifyCsrf, asyncHandler(associateAdminController.savePriceRule));
app.get('/associates/:id/bank/:bankId/number', requireAuth, requirePermission('manage_associate_bank'), asyncHandler(associateAdminController.bankNumber));
app.post('/associates/:id/documents', requireAuth, requirePermissionAny(['manage_associates', 'manage_associate_bank']), uploadLarge.single('document_file'), verifyCsrf, asyncHandler(associateAdminController.uploadDocument));
// Owner decision D-252 (A3): accept / reject one KYC document.
app.post('/associates/:id/documents/:docId/review', requireAuth, requirePermission('manage_associates'), verifyCsrf, asyncHandler(associateAdminController.reviewDocument));
app.post('/associates/:id/documents/:docId/reference', requireAuth, requirePermission('manage_associates'), verifyCsrf, asyncHandler(associateAdminController.correctDocumentReference)); // owner 4 Dec 2026
app.post('/associates/:id/video-kyc', requireAuth, requirePermission('manage_associates'), uploadMedia.single('video_file'), verifyCsrf, asyncHandler(associateAdminController.recordVideoKyc)); // D-417 (optional file, 25 MB by its upload context)
app.get('/associates/:id/documents/:docId', requireAuth, requirePermissionAny(['manage_associates', 'manage_associate_bank']), asyncHandler(associateAdminController.downloadDocument));
app.post('/associates/:id/messages', requireAuth, requirePermission('manage_associates'), verifyCsrf, asyncHandler(associateAdminController.reply));
app.post('/associates/payouts/:payoutId/hold', requireAuth, requirePermission('manage_associates'), verifyCsrf, asyncHandler(associateAdminController.holdPayout));
app.post('/associates/payouts/:payoutId/release', requireAuth, requirePermission('manage_associates'), verifyCsrf, asyncHandler(associateAdminController.releasePayout));
app.post('/associates/payouts/:payoutId/clawback', requireAuth, requirePermission('manage_associates'), verifyCsrf, asyncHandler(associateAdminController.clawback));
// Owner decision 2026-10-30: the team incentive is fixed when the buyer has fully paid, which is often when the order is closed; it writes only the incentive's own rows (manage_incentives).
app.post('/orders/:id/incentive', requireAuth, requirePermission('manage_incentives'), verifyCsrf, asyncHandler(incentiveController.saveOrder));
app.post('/orders/:id/incentive/people', requireAuth, requirePermission('manage_incentives'), verifyCsrf, asyncHandler(incentiveController.saveOrderPeople));
app.post('/orders/:id/incentive/recalculate', requireAuth, requirePermission('manage_incentives'), verifyCsrf, asyncHandler(incentiveController.recalculate));
// Owner decision D-245 P4: the MD locks an order's incentive (nothing locks by itself), one or all ready; unlock (above) needs a reason.
app.post('/orders/:id/incentive/lock', requireAuth, requirePermission('manage_incentives'), verifyCsrf, asyncHandler(incentiveController.lock));
// D-264: the MD corrects a fixed associate commission before it is paid (reason, audited, associate told).
app.post('/orders/:id/incentive/associate-commission', requireAuth, requirePermission('manage_incentives'), verifyCsrf, asyncHandler(incentiveController.changeAssociateCommission));
app.get('/incentives/ready', requireAuth, requirePermission('manage_incentives'), asyncHandler(incentiveController.ready));
app.post('/incentives/ready/lock-all', requireAuth, requirePermission('manage_incentives'), verifyCsrf, asyncHandler(incentiveController.lockAll));
app.post('/incentives/roles/:key/delete', requireAuth, requirePermission('manage_incentives'), verifyCsrf, asyncHandler(incentiveController.deleteRole));
app.get('/my-incentives', requireAuth, requirePermission('view_own_incentives'), asyncHandler(incentiveController.mine));
app.get('/incentives/payouts', requireAuth, requirePermission('pay_incentives'), asyncHandler(incentiveController.payouts));
app.post('/incentives/payouts/paid-all', requireAuth, requirePermission('pay_incentives'), verifyCsrf, asyncHandler(incentiveController.markPaid));
app.post('/incentives/payouts/:payoutId/paid', requireAuth, requirePermission('pay_incentives'), uploadLarge.fields([{ name: 'form_15ca_file', maxCount: 1 }, { name: 'form_15cb_file', maxCount: 1 }]), verifyCsrf, asyncHandler(incentiveController.markPaid));
app.post('/orders/:id/cost-entries', requireAuth, requirePermission('manage_order_financials'), checkOrderLock, verifyCsrf, asyncHandler(orderFinancialsController.addCostEntry));
app.post('/orders/:id/cost-entries/:entryId/delete', requireAuth, requirePermission('manage_order_financials'), checkOrderLock, verifyCsrf, asyncHandler(orderFinancialsController.deleteCostEntry));
app.get('/ca/bank-statement', requireAuth, requirePermission('ca_module_view'), requireReport('ca_reports', 'all'), asyncHandler(caController.bankStatement));
app.post('/ca/bank-statement/upload', requireAuth, requirePermission('inr_actual_edit'), upload.single('statement'), verifyCsrf, asyncHandler(caController.uploadBankStatement));
app.post('/ca/bank-statement/:id/match-revenue', requireAuth, requirePermission('inr_actual_edit'), verifyCsrf, asyncHandler(caController.matchBankLineToRevenue));
app.post('/ca/bank-statement/:id/match-expense', requireAuth, requirePermission('inr_actual_edit'), verifyCsrf, asyncHandler(caController.matchBankLineToExpense));
app.post('/ca/bank-statement/:id/unmatch', requireAuth, requirePermission('inr_actual_edit'), verifyCsrf, asyncHandler(caController.unmatchBankLine));
app.get('/ca/reconciliation', requireAuth, requirePermission('ca_module_view'), requireReport('ca_reports', 'all'), asyncHandler(caController.reconciliation));
app.get('/ca/export-benefits', requireAuth, requirePermission('ca_module_view'), requireReport('ca_reports'), asyncHandler(caController.exportBenefits));
app.post('/ca/export-benefits', requireAuth, requirePermission('inr_actual_edit'), verifyCsrf, asyncHandler(caController.recordExportBenefit));
app.post('/ca/export-benefits/:id/mark-received', requireAuth, requirePermission('inr_actual_edit'), verifyCsrf, asyncHandler(caController.markExportBenefitReceived));
// Owner decision 2026-10-31 (option A): GST refunds under LUT — claims per period, bank credits, Zoho journals.
app.get('/ca/gst-refunds', requireAuth, requirePermission('ca_module_view'), requireReport('ca_reports', 'all'), asyncHandler(gstRefundController.index));
app.post('/ca/gst-refunds', requireAuth, requirePermission('inr_actual_edit'), verifyCsrf, asyncHandler(gstRefundController.recordClaim));
app.post('/ca/gst-refunds/:id/credits', requireAuth, requirePermission('inr_actual_edit'), verifyCsrf, asyncHandler(gstRefundController.recordCredit));
app.post('/ca/gst-refunds/credits/:creditId/delete', requireAuth, requirePermission('inr_actual_edit'), verifyCsrf, asyncHandler(gstRefundController.deleteCredit));
app.get('/ca/fy-locks', requireAuth, requirePermission('ca_module_manage'), asyncHandler(caController.fyLocks));
app.post('/ca/fy-locks/lock', requireAuth, requirePermission('ca_module_manage'), verifyCsrf, asyncHandler(caController.lockFinancialYear));
app.post('/ca/fy-locks/unlock', requireAuth, requirePermission('ca_module_manage'), verifyCsrf, asyncHandler(caController.unlockFinancialYear));
app.post('/orders/:id/payment/advance/exchange-rate', requireAuth, requirePermission('inr_actual_edit'), checkOrderLock, verifyCsrf, asyncHandler(ordersController.recordAdvanceExchangeRate));
app.post('/orders/:id/payment/balance/exchange-rate', requireAuth, requirePermission('inr_actual_edit'), checkOrderLock, verifyCsrf, asyncHandler(ordersController.recordBalanceExchangeRate));
app.post('/orders/:id/payment/freight/exchange-rate', requireAuth, requirePermission('inr_actual_edit'), checkOrderLock, verifyCsrf, asyncHandler(ordersController.recordFreightExchangeRate));
app.post('/orders/:id/payment/advance/firc', requireAuth, requirePermission('inr_actual_edit'), checkOrderLock, verifyCsrf, asyncHandler(ordersController.recordAdvanceFirc));
app.post('/orders/:id/payment/balance/firc', requireAuth, requirePermission('inr_actual_edit'), checkOrderLock, verifyCsrf, asyncHandler(ordersController.recordBalanceFirc));
app.post('/orders/:id/payment/freight/firc', requireAuth, requirePermission('inr_actual_edit'), checkOrderLock, verifyCsrf, asyncHandler(ordersController.recordFreightFirc));
app.post('/orders/:id/payment/advance/inr-actual', requireAuth, requirePermission('inr_actual_edit'), checkOrderLock, verifyCsrf, asyncHandler(ordersController.recordAdvanceInrActual));
app.post('/orders/:id/payment/advance/inr-actual/delete', requireAuth, requirePermission('inr_actual_delete'), checkOrderLock, verifyCsrf, asyncHandler(ordersController.deleteAdvanceInrActual));
app.post('/orders/:id/payment/balance/inr-actual', requireAuth, requirePermission('inr_actual_edit'), checkOrderLock, verifyCsrf, asyncHandler(ordersController.recordBalanceInrActual));
app.post('/orders/:id/payment/balance/inr-actual/delete', requireAuth, requirePermission('inr_actual_delete'), checkOrderLock, verifyCsrf, asyncHandler(ordersController.deleteBalanceInrActual));
app.post('/orders/:id/payment/freight/inr-actual', requireAuth, requirePermission('inr_actual_edit'), checkOrderLock, verifyCsrf, asyncHandler(ordersController.recordFreightInrActual));
app.post('/orders/:id/payment/freight/inr-actual/delete', requireAuth, requirePermission('inr_actual_delete'), checkOrderLock, verifyCsrf, asyncHandler(ordersController.deleteFreightInrActual));
app.post('/orders/:id/payment/advance', requireAuth, requirePermission('manage_payments'), checkOrderLock, verifyCsrf, asyncHandler(paymentLock(ordersController.recordAdvancePayment)));
app.post('/orders/:id/payment-reports/:reportId/reviewed', requireAuth, requirePermission('manage_payments'), checkOrderLock, verifyCsrf, asyncHandler(ordersController.markPaymentReportReviewed));
// External QA report Q-ROLE-1: clearing a payment (confirming the bank
// actually received it) is split out of manage_payments (recording it)
// so the same person can't do both.
app.post('/orders/:id/payment/advance/clear', requireAuth, requirePermission('clear_payments'), checkOrderLock, verifyCsrf, asyncHandler(ordersController.clearAdvancePayment));
// Step 5 LC leg (order.payment_method = 'LC') — same manage_payments/
// clear_payments split as the cash-advance leg above, since recording
// vs. confirming-usable is the same record/clear duty split either way.
app.post('/orders/:id/payment/lc', requireAuth, requirePermission('manage_payments'), upload.single('lc_file'), checkOrderLock, verifyCsrf, asyncHandler(ordersController.recordLcDetails));
// Gap list G-4 (owner, 1 Nov 2026): the LC's dates and its amendments.
app.post('/orders/:id/lc-dates', requireAuth, requirePermission('manage_payments'), checkOrderLock, verifyCsrf, asyncHandler(ordersController.saveLcDates));
app.post('/orders/:id/lc-amendments', requireAuth, requirePermission('manage_payments'), upload.single('amendment_file'), checkOrderLock, verifyCsrf, asyncHandler(ordersController.addLcAmendment));
app.post('/orders/:id/payment/lc/confirm-usable', requireAuth, requirePermission('clear_payments'), checkOrderLock, verifyCsrf, asyncHandler(ordersController.confirmLcUsable));
// D-262: the MD's "Refresh company details on this order" (bank, LUT, IEC, address …), with a reason.
app.post('/orders/:id/company-details/refresh', requireAuth, requirePermission('manage_company_settings'), checkOrderLock, verifyCsrf, asyncHandler(ordersController.refreshCompanyDetails));
app.post('/orders/:id/payment-terms/approve', requireAuth, requirePermission('approve_payment_terms'), checkOrderLock, verifyCsrf, asyncHandler(ordersController.approvePaymentTerms));
app.post('/orders/:id/production-status', requireAuth, requirePermission('manage_supplier_po'), checkOrderLock, verifyCsrf, asyncHandler(ordersController.updateProductionStatus));
app.post('/orders/:id/dispute-visibility', requireAuth, requirePermission('manage_disputes'), checkOrderLock, verifyCsrf, asyncHandler(ordersController.setDisputeButtonVisible));

// docs/schema.sql Section AI — order progress chat.
app.post('/orders/:id/comments', requireAuth, requirePermission('manage_orders'), orderMessageFiles(), verifyCsrf, asyncHandler(orderCommentController.post));
app.get('/orders/:id/comment-attachments/:fileId/download', requireAuth, requirePermission('download_pdf'), asyncHandler(orderCommentController.downloadAttachment));

// Step 16 — staff recording feedback the client gave over the phone/in person rather than via the portal. No checkOrderLock: feedback is only reachable once the order is shipped_docs_sent/complete, which is already past the point of being "locked" in the ordinary editing sense.
app.post('/orders/:id/feedback', requireAuth, requirePermission('manage_orders'), verifyCsrf, asyncHandler(ordersController.recordFeedback));

// Annexure A — Product Technical Specifications (schema tables shipped
// with no screen ever built against them; this is that missing piece).
app.get('/orders/:id/annexure', requireAuth, requirePermission('manage_orders'), asyncHandler(annexureController.index));
app.post('/orders/:id/annexure/toggle', requireAuth, requirePermission('manage_orders'), checkOrderLock, verifyCsrf, asyncHandler(annexureController.toggleInclude));
app.post('/orders/:id/annexure/mode', requireAuth, requirePermission('manage_orders'), checkOrderLock, verifyCsrf, asyncHandler(annexureController.updateMode));
app.post('/orders/:id/annexure/terms', requireAuth, requirePermission('manage_orders'), checkOrderLock, verifyCsrf, asyncHandler(annexureController.updateTerms));
// D-336: Annexure B (as shipped) — "Copy everything from Annexure A".
app.post('/orders/:id/annexure/copy-from-a', requireAuth, requirePermission('manage_orders'), checkOrderLock, verifyCsrf, asyncHandler(annexureController.copyFromA));
// D-341: one "Save all changes" for the whole annexure page (mode, entries, new images images[<id>], Additional Terms).
app.post('/orders/:id/annexure/save-all', requireAuth, requirePermission('manage_orders'), upload.any(), checkOrderLock, verifyCsrf, asyncHandler(annexureController.saveAll));
app.post('/orders/:id/annexure/products', requireAuth, requirePermission('manage_orders'), upload.single('image'), checkOrderLock, verifyCsrf, asyncHandler(annexureController.createProduct));
app.post('/orders/:id/annexure/products/:productId', requireAuth, requirePermission('manage_orders'), checkOrderLock, verifyCsrf, asyncHandler(annexureController.updateProduct));
app.post('/orders/:id/annexure/products/:productId/delete', requireAuth, requirePermission('manage_orders'), checkOrderLock, verifyCsrf, asyncHandler(annexureController.deleteProduct));
app.post('/orders/:id/annexure/products/:productId/images', requireAuth, requirePermission('manage_orders'), upload.single('image'), checkOrderLock, verifyCsrf, asyncHandler(annexureController.uploadImage));
app.post('/orders/:id/annexure/images/:imageId/remove', requireAuth, requirePermission('manage_orders'), checkOrderLock, verifyCsrf, asyncHandler(annexureController.removeImage));

app.post('/orders/:id/oc-acknowledgment', requireAuth, requirePermission('manage_orders'), checkOrderLock, verifyCsrf, asyncHandler(ordersController.recordOcAcknowledgment));
// Gap list G-6 (owner, 1 Nov 2026): with e-mail off, the buyer's 48 hours start when the OC is marked as sent.
app.post('/orders/:id/oc-sent-to-buyer', requireAuth, requirePermission('manage_orders'), checkOrderLock, verifyCsrf, asyncHandler(ordersController.markOcSentToBuyer));

app.post('/orders/:id/supplier-po', requireAuth, requirePermission('manage_supplier_po'), checkOrderLock, verifyCsrf, asyncHandler(ordersController.saveSupplierPo));
app.post('/orders/:id/supplier-po/signed', requireAuth, requirePermission('manage_supplier_po'), checkOrderLock, verifyCsrf, asyncHandler(ordersController.confirmSupplierSigned));
// External QA report Q-ROLE-3: split out of manage_order_financials so
// Accounts can confirm supplier payments without gaining the broader
// financials permission's access to cost entries/export benefits/the
// profitability report.
app.post('/orders/:id/supplier-po/advance-paid', requireAuth, requirePermission('manage_supplier_payments'), checkOrderLock, verifyCsrf, asyncHandler(ordersController.markSupplierAdvancePaid));
app.post('/orders/:id/supplier-po/balance-paid', requireAuth, requirePermission('manage_supplier_payments'), checkOrderLock, verifyCsrf, asyncHandler(ordersController.markSupplierBalancePaid));
// Owner decisions (2026-10-27): bill first, then pay — the supplier's bills
// (7e / 10a) and the logistics partners' bills (CHA, transport, forwarder).
app.post('/orders/:id/vendor-bills/supplier', requireAuth, requirePermission('manage_supplier_payments'), uploadLarge.single('bill_file'), checkOrderLock, verifyCsrf, asyncHandler(vendorBillController.addSupplierBill));
// Owner decision (2 Nov 2026): Logistics enters the logistics partners' bills (manage_logistics_bills); paying stays with manage_supplier_payments.
app.post('/orders/:id/vendor-bills/logistics', requireAuth, requirePermission('manage_logistics_bills'), uploadLarge.single('bill_file'), checkOrderLock, verifyCsrf, asyncHandler(vendorBillController.addLogisticsBill));
app.post('/orders/:id/vendor-bills/:billId/pay', requireAuth, requirePermission('manage_supplier_payments'), checkOrderLock, verifyCsrf, asyncHandler(vendorBillController.payBill));
app.post('/orders/:id/vendor-bills/:billId/delete', requireAuth, requirePermissionAny(['manage_supplier_payments', 'manage_logistics_bills']), checkOrderLock, verifyCsrf, asyncHandler(vendorBillController.deleteBill));
// Owner decisions (2026-10-27): the order's actual expenses with receipts (Step 12a).
app.post('/orders/:id/expenses', requireAuth, requirePermission('manage_order_financials'), uploadLarge.single('receipt'), checkOrderLock, verifyCsrf, asyncHandler(orderExpenseController.add));
app.post('/orders/:id/expenses/:expenseId/delete', requireAuth, requirePermission('manage_order_financials'), checkOrderLock, verifyCsrf, asyncHandler(orderExpenseController.remove));
app.post('/orders/:id/supplier-po/documents', requireAuth, requirePermission('manage_supplier_po'), uploadLarge.single('document'), checkOrderLock, verifyCsrf, asyncHandler(ordersController.uploadSupplierPoDocument));
app.post('/orders/:id/supplier-po/supplier-link', requireAuth, requirePermission('manage_supplier_po'), checkOrderLock, verifyCsrf, asyncHandler(ordersController.generateSupplierActionLink));
app.post('/orders/:id/supplier-po/ack-skip', requireAuth, requirePermission('manage_supplier_po'), checkOrderLock, verifyCsrf, asyncHandler(ordersController.skipSupplierPoAck));

app.post('/orders/:id/freight-terms', requireAuth, requirePermission('manage_shipping'), checkOrderLock, verifyCsrf, asyncHandler(ordersController.saveFreightTerms));
app.post('/orders/:id/payment/freight', requireAuth, requirePermission('manage_payments'), checkOrderLock, verifyCsrf, asyncHandler(paymentLock(ordersController.recordFreightPayment)));
app.post('/orders/:id/payment/freight/clear', requireAuth, requirePermission('clear_payments'), checkOrderLock, verifyCsrf, asyncHandler(ordersController.clearFreightPayment));

app.post('/orders/:id/packing', requireAuth, requirePermission('manage_shipping'), upload.single('buyer_approval'), checkOrderLock, verifyCsrf, asyncHandler(ordersController.savePacking));
app.post('/orders/:id/shipping', requireAuth, requirePermission('manage_shipping'), checkOrderLock, verifyCsrf, asyncHandler(ordersController.saveShipping));
app.post('/orders/:id/draft-bl', requireAuth, requirePermission('manage_shipping'), upload.single('draft_bl'), checkOrderLock, verifyCsrf, asyncHandler(ordersController.uploadDraftBl));
app.post('/orders/:id/draft-bl/:roundId/review', requireAuth, requirePermission('manage_shipping'), checkOrderLock, verifyCsrf, asyncHandler(ordersController.reviewDraftBl));
app.post('/orders/:id/destination-kept', requireAuth, requirePermission('view_price_buildup'), checkOrderLock, verifyCsrf, asyncHandler(ordersController.keepQuotedDestination)); // D-441
app.post('/orders/:id/bl-issued', requireAuth, requirePermission('manage_shipping'), upload.single('bl_copy'), checkOrderLock, verifyCsrf, asyncHandler(ordersController.recordBlIssued));
// Gap list G-3 (owner, 1 Nov 2026): the pre-shipment inspection's result and report.
app.post('/orders/:id/inspection-result', requireAuth, requirePermission('manage_shipping'), upload.single('inspection_report'), checkOrderLock, verifyCsrf, asyncHandler(ordersController.recordInspectionResult));
app.post('/orders/:id/bl-copy', requireAuth, requirePermission('manage_shipping'), upload.single('bl_copy'), checkOrderLock, verifyCsrf, asyncHandler(ordersController.attachBlCopy));
app.post('/orders/:id/shipping-bill', requireAuth, requirePermission('manage_shipping'), checkOrderLock, verifyCsrf, asyncHandler(ordersController.recordShippingBill));
app.post('/orders/:id/scanned-bl-sent', requireAuth, requirePermission('manage_shipping'), checkOrderLock, verifyCsrf, asyncHandler(ordersController.recordScannedBlSent));

app.post('/orders/:id/payment/balance', requireAuth, requirePermission('manage_payments'), checkOrderLock, verifyCsrf, asyncHandler(paymentLock(ordersController.recordBalancePayment)));
app.post('/orders/:id/payment/balance/clear', requireAuth, requirePermission('clear_payments'), checkOrderLock, verifyCsrf, asyncHandler(ordersController.clearBalancePayment));
// Owner decision D-215 (5a): the order's own payment schedule, and each milestone between the advance and the balance as its own payment.
app.post('/orders/:id/payment-schedule', requireAuth, requirePermission('manage_orders'), checkOrderLock, verifyCsrf, asyncHandler(paymentMilestoneController.saveSchedule));
app.post('/orders/:id/payment/milestones/:milestoneId', requireAuth, requirePermission('manage_payments'), checkOrderLock, verifyCsrf, asyncHandler(paymentLock(paymentMilestoneController.record)));
app.post('/orders/:id/payment/milestones/:milestoneId/clear', requireAuth, requirePermission('clear_payments'), checkOrderLock, verifyCsrf, asyncHandler(paymentMilestoneController.clear));

app.post('/orders/:id/bl-originals-received', requireAuth, requirePermission('manage_shipping'), checkOrderLock, verifyCsrf, asyncHandler(ordersController.recordBlOriginalsReceived));
app.post('/orders/:id/bl-endorsed', requireAuth, requirePermission('manage_shipping'), checkOrderLock, verifyCsrf, asyncHandler(ordersController.recordBlEndorsed));
app.post('/orders/:id/bl-endorsement', requireAuth, requirePermission('manage_shipping'), checkOrderLock, verifyCsrf, asyncHandler(ordersController.saveBlEndorsement));
app.post('/orders/:id/bl-endorsement/generate', requireAuth, requirePermission('manage_shipping'), checkOrderLock, verifyCsrf, asyncHandler(ordersController.generateBlEndorsement));
app.post('/orders/:id/close', requireAuth, requirePermission('close_orders'), verifyCsrf, asyncHandler(ordersController.closeOrder));
app.post('/orders/:id/mark-fully-settled', requireAuth, requirePermission('settle_orders'), verifyCsrf, asyncHandler(ordersController.markFullySettled));
app.post('/orders/:id/mark-lost', requireAuth, requirePermission('close_orders'), verifyCsrf, asyncHandler(ordersController.markLost));
// External QA report M-09: formal cancellation workflow, distinct from mark-lost above.
app.post('/orders/:id/cancellation/request', requireAuth, requirePermission('close_orders'), verifyCsrf, asyncHandler(ordersController.requestCancellation));
app.post('/orders/:id/cancellation/:cancellationId/approve', requireAuth, requirePermission('edit_locked_data'), verifyCsrf, asyncHandler(ordersController.approveCancellation));
app.post('/orders/:id/cancellation/:cancellationId/reject', requireAuth, requirePermission('edit_locked_data'), verifyCsrf, asyncHandler(ordersController.rejectCancellation));
app.post('/orders/:id/cancellation/:cancellationId/complete-refund', requireAuth, requirePermission('close_orders'), verifyCsrf, asyncHandler(ordersController.completeCancellationRefund));
// Owner decision D-337 (12 Nov 2026): the order's buyer details follow the client — at once while nothing is issued, by approved request after.
const buyerDetailsController = require('./controllers/buyerDetailsController');
app.post('/orders/:id/buyer-details/refresh', requireAuth, requirePermission('manage_orders'), checkOrderLock, verifyCsrf, asyncHandler(buyerDetailsController.refresh));
app.post('/orders/:id/buyer-details/request', requireAuth, requirePermission('manage_orders'), checkOrderLock, verifyCsrf, asyncHandler(buyerDetailsController.request));
app.post('/orders/:id/buyer-details/:requestId/approve', requireAuth, requirePermission('approve_buyer_details_change'), checkOrderLock, verifyCsrf, asyncHandler(buyerDetailsController.approve));
app.post('/orders/:id/buyer-details/:requestId/refuse', requireAuth, requirePermission('approve_buyer_details_change'), checkOrderLock, verifyCsrf, asyncHandler(buyerDetailsController.refuse));
app.post('/orders/:id/compliance-tasks', requireAuth, requirePermission('manage_compliance_checklist'), checkOrderLock, verifyCsrf, asyncHandler(ordersController.updateComplianceTask));
app.post('/orders/:id/compliance-tasks/mark-all-na', requireAuth, requirePermission('manage_compliance_checklist'), checkOrderLock, verifyCsrf, asyncHandler(ordersController.markAllComplianceTasksNotApplicable));

app.post('/orders/:id/documents/generate', requireAuth, requirePermissionAny(['generate_documents', 'generate_compliance_documents']), verifyCsrf, asyncHandler(documentController.generate));
app.post('/orders/:id/documents/:documentId/delete', requireAuth, requirePermission('generate_documents'), checkOrderLock, verifyCsrf, asyncHandler(documentController.deleteDraft));
app.get('/documents/:documentId/download', requireAuth, requirePermissionAny(['download_pdf', 'view_cafin']), asyncHandler(documentController.download));
// Batch 3 #13b/#13a — widened so a view-only visitor (view_orders/view_clients) can open what they can already see listed on the order/client page.
app.get('/file-store/:id/download', requireAuth, requirePermissionAny(['manage_orders', 'view_orders', 'view_clients']), asyncHandler(fileStoreController.download));

// Admin field-override routes for clients/orders (Spec Section 13) — wired
// here alongside their owning controllers rather than deferred to Phase E,
// since clientsController/ordersController already exist.
app.post('/clients/:id/override-unique-number', requireAuth, requirePermission('edit_locked_data'), verifyCsrf, asyncHandler(clientsController.overrideUniqueNumber));
app.post('/orders/:id/override-status-lock', requireAuth, requirePermission('edit_locked_data'), verifyCsrf, asyncHandler(ordersController.overrideStatusLock));

// --- Product Interface (internal product catalog, docs/schema.sql Section U) ---
app.get('/products', requireAuth, requirePermission('view_product_catalog'), asyncHandler(productsController.index));
app.get('/products/create', requireAuth, requirePermission('manage_product_catalog'), asyncHandler(productsController.create));
app.post('/products/create', requireAuth, requirePermission('manage_product_catalog'), verifyCsrf, asyncHandler(productsController.store));
// Owner decision D-215 (5a): product categories and their attributes (before /products/:id, which would match first).
app.get('/products/categories', requireAuth, requirePermission('manage_product_catalog'), asyncHandler(productCategoryController.index));
app.post('/products/categories', requireAuth, requirePermission('manage_product_catalog'), verifyCsrf, asyncHandler(productCategoryController.store));
app.post('/products/categories/:id', requireAuth, requirePermission('manage_product_catalog'), verifyCsrf, asyncHandler(productCategoryController.update));
app.post('/products/categories/:id/settings', requireAuth, requirePermission('manage_product_catalog'), verifyCsrf, asyncHandler(productCategoryController.settings));
// Owner decisions D-300..D-306 (11 Nov 2026): one page per category (tabs), its price rules, and the one-time clean-up pages (before /products/:id).
const catalogueMasterController = require('./controllers/catalogueMasterController');
app.get('/products/categories/:id', requireAuth, requirePermissionAny(['manage_product_catalog', 'manage_pricing', 'view_price_buildup']), asyncHandler(productCategoryController.show));
app.post('/products/categories/:id/price-rules', requireAuth, requirePermission('manage_pricing'), verifyCsrf, asyncHandler(productCategoryController.saveRules));
app.get('/products/price-rules', requireAuth, requirePermissionAny(['manage_pricing', 'view_price_buildup']), asyncHandler(productCategoryController.priceRules));
app.get('/products/fix-hs-codes', requireAuth, requirePermission('manage_product_catalog'), asyncHandler(catalogueMasterController.fixHsCodes));
// Owner decisions D-382 … D-384 (18 Nov 2026): Forms of stone, Specifications (HS) — manage_pricing, as Pricing ›
// Specifications — and a product's "Sold as" ticks (manage_product_specifications, as the rest of its Specifications page).
// Before /products/:id, which would match first.
const productFormController = require('./controllers/productFormController');
app.get('/pricing/forms', requireAuth, requirePermissionAny(['view_price_buildup', 'manage_pricing']), asyncHandler(productFormController.forms));
app.post('/pricing/forms', requireAuth, requirePermission('manage_pricing'), verifyCsrf, asyncHandler(productFormController.saveForm));
app.post('/pricing/forms/:id', requireAuth, requirePermission('manage_pricing'), verifyCsrf, asyncHandler(productFormController.saveForm));
app.post('/pricing/forms/:id/delete', requireAuth, requirePermission('manage_pricing'), verifyCsrf, asyncHandler(productFormController.deleteForm));
app.get('/products/hs-specifications', requireAuth, requirePermissionAny(['view_price_buildup', 'manage_pricing']), asyncHandler(productFormController.specifications));
app.post('/products/hs-specifications', requireAuth, requirePermission('manage_pricing'), verifyCsrf, asyncHandler(productFormController.saveSpecification));
app.post('/products/hs-specifications/:id', requireAuth, requirePermission('manage_pricing'), verifyCsrf, asyncHandler(productFormController.saveSpecification));
app.post('/products/hs-specifications/:id/delete', requireAuth, requirePermission('manage_pricing'), verifyCsrf, asyncHandler(productFormController.deleteSpecification));
app.post('/products/:id/sold-as', requireAuth, requirePermission('manage_product_specifications'), verifyCsrf, asyncHandler(productFormController.saveSoldAs));
app.post('/products/:id/hs-code', requireAuth, requirePermission('manage_product_catalog'), verifyCsrf, asyncHandler(catalogueMasterController.saveHsCode));
app.get('/products/link-suppliers', requireAuth, requirePermissionAny(['record_market_prices', 'manage_suppliers']), asyncHandler(catalogueMasterController.linkSuppliers));
app.post('/products/link-suppliers', requireAuth, requirePermissionAny(['record_market_prices', 'manage_suppliers']), verifyCsrf, asyncHandler(catalogueMasterController.saveLinks));
// Owner decision D-361 (13 Nov 2026): Configure / Edit (manage_product_catalog only — owner decision 2), "Link a supplier"
// for a product with no supplier yet (decision 1) and "Link these prices" for legacy supplier prices (decision 3).
const productConfigureController = require('./controllers/productConfigureController');
app.get('/products/link-prices', requireAuth, requirePermissionAny(['record_market_prices', 'manage_suppliers']), asyncHandler(productConfigureController.linkPricesForm));
app.post('/products/link-prices', requireAuth, requirePermissionAny(['record_market_prices', 'manage_suppliers']), verifyCsrf, asyncHandler(productConfigureController.linkPrices));
app.get('/products/:id/configure', requireAuth, requirePermission('manage_product_catalog'), asyncHandler(productConfigureController.form));
app.post('/products/:id/configure', requireAuth, requirePermission('manage_product_catalog'), verifyCsrf, asyncHandler(productConfigureController.save));
app.post('/products/:id/configure/reset', requireAuth, requirePermission('manage_product_catalog'), verifyCsrf, asyncHandler(productConfigureController.reset));
app.post('/products/:id/configure/use-price', requireAuth, requirePermission('manage_product_catalog'), verifyCsrf, asyncHandler(productConfigureController.usePrice));
app.get('/products/:id/link-supplier', requireAuth, requirePermission('manage_suppliers'), requirePermission('record_market_prices'), asyncHandler(productConfigureController.linkSupplierForm));
app.post('/products/:id/link-supplier', requireAuth, requirePermission('manage_suppliers'), requirePermission('record_market_prices'), verifyCsrf, asyncHandler(productConfigureController.linkSupplier));
app.post('/products/move-category', requireAuth, requirePermission('manage_product_catalog'), verifyCsrf, asyncHandler(productsController.moveCategory)); // D-435
app.get('/products/:id', requireAuth, requirePermission('view_product_catalog'), asyncHandler(productsController.show));
app.get('/products/:id/edit', requireAuth, requirePermission('manage_product_catalog'), asyncHandler(productsController.edit));
// Owner decision D-358 (13 Nov 2026): duplicate a product — confirm screen, then the copy (Inactive).
app.get('/products/:id/duplicate', requireAuth, requirePermission('manage_product_catalog'), asyncHandler(productsController.duplicateForm));
app.post('/products/:id/duplicate', requireAuth, requirePermission('manage_product_catalog'), verifyCsrf, asyncHandler(productsController.duplicate));
// D-435 (owner 26 Nov 2026): a product added by a brand manager — approve / refuse ("Approve new products"), or send again.
app.post('/products/:id/approval', requireAuth, requirePermission('approve_new_products'), verifyCsrf, asyncHandler(productsController.decideApproval));
app.post('/products/:id/resubmit', requireAuth, requirePermission('manage_product_catalog'), verifyCsrf, asyncHandler(productsController.resubmitApproval));
app.post('/products/:id/update', requireAuth, requirePermission('manage_product_catalog'), verifyCsrf, asyncHandler(productsController.update));
app.post('/products/:id/delete', requireAuth, requirePermission('manage_product_catalog'), verifyCsrf, asyncHandler(productsController.remove));
// Owner (12 Nov 2026): deactivate / reactivate a product (a used product is never deleted).
app.post('/products/:id/deactivate', requireAuth, requirePermission('manage_product_catalog'), verifyCsrf, asyncHandler(productsController.deactivate));
app.post('/products/:id/reactivate', requireAuth, requirePermission('manage_product_catalog'), verifyCsrf, asyncHandler(productsController.reactivate));
app.post('/products/:id/images/upload', requireAuth, requirePermission('manage_product_catalog'), upload.single('image'), verifyCsrf, asyncHandler(productsController.uploadImage));
app.post('/products/images/:imageId/delete', requireAuth, requirePermission('manage_product_catalog'), verifyCsrf, asyncHandler(productsController.deleteImage));
app.get('/products/images/:imageId/view', requireAuth, requirePermission('view_product_catalog'), asyncHandler(productsController.viewImage));
app.post('/products/:id/suppliers/add', requireAuth, requirePermission('manage_product_catalog'), verifyCsrf, asyncHandler(productsController.addSupplier));
app.post('/products/suppliers/:supplierId/update', requireAuth, requirePermission('manage_product_catalog'), verifyCsrf, asyncHandler(productsController.updateSupplier));
app.post('/products/suppliers/:supplierId/delete', requireAuth, requirePermission('manage_product_catalog'), verifyCsrf, asyncHandler(productsController.deleteSupplier));
app.post('/products/suppliers/:supplierId/set-primary', requireAuth, requirePermission('manage_product_catalog'), verifyCsrf, asyncHandler(productsController.setPrimarySupplier));
app.post('/products/:id/misc-charges/add', requireAuth, requirePermission('manage_product_catalog'), verifyCsrf, asyncHandler(productsController.addMiscCharge));
app.post('/products/misc-charges/:chargeId/delete', requireAuth, requirePermission('manage_product_catalog'), verifyCsrf, asyncHandler(productsController.deleteMiscCharge));
// Owner decision D-245 (4 Nov 2026), P1: pricing settings, commission levels and ladder, product pricing overrides, market prices.
app.get('/pricing/settings', requireAuth, requirePermissionAny(['view_price_buildup', 'manage_pricing', 'manage_associate_rules']), asyncHandler(pricingController.settings));
app.post('/pricing/settings', requireAuth, requirePermission('manage_pricing'), verifyCsrf, asyncHandler(pricingController.saveSettings));
// D-411 (24 Nov 2026): what the client's price includes for associates — its own form, "Manage associate rules".
app.post('/pricing/settings/associate-price-rule', requireAuth, requirePermission('manage_associate_rules'), verifyCsrf, asyncHandler(pricingController.saveAssociatePriceRule));
// Owner decision D-378 (15 Nov 2026): sales targets — the Targets page, its settings, a person's / associate's target, moving an order's target credit.
// D-379: Department level = the read-only team view; All (with manage_sales_targets) = the full page.
app.get('/sales-targets', requireAuth, requireReport('sales_targets', 'department'), asyncHandler(salesTargetController.index));
app.get('/sales-targets/settings', requireAuth, requirePermission('manage_sales_targets'), requireReport('sales_targets', 'all'), asyncHandler(salesTargetController.settings));
app.post('/sales-targets/settings', requireAuth, requirePermission('manage_sales_targets'), requireReport('sales_targets', 'all'), verifyCsrf, asyncHandler(salesTargetController.saveSettings));
app.post('/sales-targets/person/:id', requireAuth, requirePermission('manage_sales_targets'), requireReport('sales_targets', 'all'), verifyCsrf, asyncHandler(salesTargetController.savePerson));
app.post('/sales-targets/associate/:id', requireAuth, requirePermission('manage_sales_targets'), requireReport('sales_targets', 'all'), verifyCsrf, asyncHandler(salesTargetController.saveAssociate));
app.post('/sales-targets/credit/:orderId', requireAuth, requirePermission('manage_sales_targets'), requireReport('sales_targets', 'all'), verifyCsrf, asyncHandler(salesTargetController.moveCredit));
// Owner decision D-441 (27 Nov / 2 Dec 2026): Pricing › Destination markets (view: MD / ED; changes: Manage pricing).
const destinationMarketController = require('./controllers/destinationMarketController');
app.get('/pricing/markets', requireAuth, requirePermissionAny(['view_price_buildup', 'manage_pricing']), asyncHandler(destinationMarketController.index));
app.post('/pricing/markets', requireAuth, requirePermission('manage_pricing'), verifyCsrf, asyncHandler(destinationMarketController.save));
app.get('/pricing/markets/countries', requireAuth, requirePermissionAny(['view_price_buildup', 'manage_pricing']), asyncHandler(destinationMarketController.countries));
app.post('/pricing/markets/countries', requireAuth, requirePermission('manage_pricing'), verifyCsrf, asyncHandler(destinationMarketController.saveCountry));
app.post('/pricing/markets/override', requireAuth, requirePermission('manage_pricing'), verifyCsrf, asyncHandler(destinationMarketController.saveOverride));
app.get('/pricing/markets/research', requireAuth, requirePermissionAny(['view_price_buildup', 'manage_pricing']), asyncHandler(destinationMarketController.research));
app.get('/pricing/commission-levels', requireAuth, requirePermissionAny(['view_price_buildup', 'manage_pricing', 'manage_associate_rules']), asyncHandler(pricingController.levels));
app.post('/pricing/commission-levels', requireAuth, requirePermission('manage_associate_rules'), verifyCsrf, asyncHandler(pricingController.addLevel));
app.post('/pricing/commission-levels/:id', requireAuth, requirePermission('manage_associate_rules'), verifyCsrf, asyncHandler(pricingController.updateLevel));
app.post('/pricing/commission-levels/:id/active', requireAuth, requirePermission('manage_associate_rules'), verifyCsrf, asyncHandler(pricingController.toggleLevel));
app.post('/pricing/commission-levels/:id/delete', requireAuth, requirePermission('manage_associate_rules'), verifyCsrf, asyncHandler(pricingController.deleteLevel));
app.post('/pricing/commission-ladder', requireAuth, requirePermission('manage_associate_rules'), verifyCsrf, asyncHandler(pricingController.saveLadder));
app.post('/products/:id/pricing', requireAuth, requirePermission('manage_pricing'), verifyCsrf, asyncHandler(pricingController.saveProductOverrides));
app.get('/products/:id/market-prices', requireAuth, requirePermissionAny(['record_market_prices', 'view_price_buildup']), asyncHandler(pricingController.marketPrices));
app.post('/products/:id/market-prices', requireAuth, requirePermission('record_market_prices'), verifyCsrf, asyncHandler(pricingController.addMarketPrice));
app.post('/products/suppliers/:supplierId/use-for-pricing', requireAuth, requirePermission('record_market_prices'), verifyCsrf, asyncHandler(pricingController.useForPricing));
app.post('/products/suppliers/:supplierId/market-price', requireAuth, requirePermission('record_market_prices'), verifyCsrf, asyncHandler(pricingController.updateMarketDates));
// D-300 (point 12): one supplier price — every thickness, CHA + transport, history. D-301 (point 4): the exchange rate.
app.get('/products/suppliers/:supplierId/price', requireAuth, requirePermissionAny(['record_market_prices', 'view_price_buildup']), asyncHandler(pricingController.editPrice));
app.post('/products/suppliers/:supplierId/price', requireAuth, requirePermission('record_market_prices'), verifyCsrf, asyncHandler(pricingController.savePrice));
// D-359 (plan rule 8): the simple "Edit price" form — one supplier's offer, one Save, Undo, live preview.
const editPriceController = require('./controllers/editPriceController');
app.get('/products/suppliers/:supplierId/edit-price', requireAuth, requirePermission('record_market_prices'), asyncHandler(editPriceController.form));
app.get('/products/suppliers/:supplierId/edit-price/preview', requireAuth, requirePermission('record_market_prices'), asyncHandler(editPriceController.preview));
app.post('/products/suppliers/:supplierId/edit-price', requireAuth, requirePermission('record_market_prices'), verifyCsrf, asyncHandler(editPriceController.save));
app.post('/products/suppliers/:supplierId/edit-price/undo', requireAuth, requirePermission('record_market_prices'), verifyCsrf, asyncHandler(editPriceController.undo));
// D-335: "Add / update a price" (one thickness typed, the ticked ones worked out) and the BASE for orders.
app.post('/products/suppliers/:supplierId/thickness-price', requireAuth, requirePermission('record_market_prices'), verifyCsrf, asyncHandler(pricingController.addThicknessPrice));
app.post('/products/suppliers/:supplierId/base', requireAuth, requirePermission('record_market_prices'), verifyCsrf, asyncHandler(pricingController.setBase));
app.post('/pricing/fx-rates/fetch', requireAuth, requirePermission('manage_pricing'), verifyCsrf, asyncHandler(pricingController.fetchFxRate));
app.post('/pricing/fx-rates/:id/decide', requireAuth, requirePermission('manage_pricing'), verifyCsrf, asyncHandler(pricingController.decideFxRate));
// Owner decision D-255 (5 Nov 2026): specifications that change the price — per category (manage_pricing) and per product (manage_product_specifications).
const specController = require('./controllers/specController');
app.get('/pricing/specifications', requireAuth, requirePermissionAny(['view_price_buildup', 'manage_pricing']), asyncHandler(specController.index));
app.post('/pricing/specifications', requireAuth, requirePermission('manage_pricing'), verifyCsrf, asyncHandler(specController.addSpec));
app.post('/pricing/specifications/:id', requireAuth, requirePermission('manage_pricing'), verifyCsrf, asyncHandler(specController.updateSpec));
app.post('/pricing/specifications/:id/active', requireAuth, requirePermission('manage_pricing'), verifyCsrf, asyncHandler(specController.toggleSpec));
app.post('/pricing/specifications/:id/delete', requireAuth, requirePermission('manage_pricing'), verifyCsrf, asyncHandler(specController.deleteSpec));
app.post('/pricing/specifications/:id/options', requireAuth, requirePermission('manage_pricing'), verifyCsrf, asyncHandler(specController.addOption));
app.post('/pricing/spec-options/:id', requireAuth, requirePermission('manage_pricing'), verifyCsrf, asyncHandler(specController.updateOption));
app.post('/pricing/spec-options/:id/active', requireAuth, requirePermission('manage_pricing'), verifyCsrf, asyncHandler(specController.toggleOption));
app.post('/pricing/spec-options/:id/delete', requireAuth, requirePermission('manage_pricing'), verifyCsrf, asyncHandler(specController.deleteOption));
app.get('/products/:id/specifications', requireAuth, requirePermissionAny(['view_price_buildup', 'manage_product_specifications', 'manage_pricing']), asyncHandler(specController.product));
app.post('/products/:id/specifications/settings', requireAuth, requirePermission('manage_product_specifications'), verifyCsrf, asyncHandler(specController.saveProductFields));
app.post('/products/:id/specifications/add', requireAuth, requirePermission('manage_product_specifications'), verifyCsrf, asyncHandler(specController.addProductSpec));
app.post('/products/:id/specifications/reset', requireAuth, requirePermission('manage_product_specifications'), verifyCsrf, asyncHandler(specController.resetProduct));
app.post('/products/:id/specifications/:specId', requireAuth, requirePermission('manage_product_specifications'), verifyCsrf, asyncHandler(specController.saveProductSpec));
app.post('/products/:id/specifications/:specId/hide', requireAuth, requirePermission('manage_product_specifications'), verifyCsrf, asyncHandler(specController.hideProductSpec));
app.post('/products/:id/specifications/:specId/show', requireAuth, requirePermission('manage_product_specifications'), verifyCsrf, asyncHandler(specController.showProductSpec));
app.post('/products/:id/specifications/:specId/reset', requireAuth, requirePermission('manage_product_specifications'), verifyCsrf, asyncHandler(specController.resetProductSpec));
app.post('/products/:id/specifications/:specId/options', requireAuth, requirePermission('manage_product_specifications'), verifyCsrf, asyncHandler(specController.addProductOption));
app.post('/products/:pid/own-specs/:id', requireAuth, requirePermission('manage_product_specifications'), verifyCsrf, asyncHandler(specController.updateSpec));
app.post('/products/:pid/own-specs/:id/delete', requireAuth, requirePermission('manage_product_specifications'), verifyCsrf, asyncHandler(specController.deleteSpec));
app.post('/products/:pid/spec-options/:id/delete', requireAuth, requirePermission('manage_product_specifications'), verifyCsrf, asyncHandler(specController.deleteOption));
// D-389: the order of a product's own option (its other fields are posted unchanged).
app.post('/products/:pid/spec-options/:id', requireAuth, requirePermission('manage_product_specifications'), verifyCsrf, asyncHandler(specController.updateOption));
// The order form's live quote for a product with chosen options (selling-price visibility is checked inside; never cost).
app.get('/pricing/line-quote', requireAuth, asyncHandler(priceRequestController.lineQuote));

// --- Phase C: Stages 4-9 ---
// (routes land here once Phase C's controllers exist)

// --- Phase D: review/approval, deferred send, amendments, disputes, audit log ---
// Reviewer assignment/approval/rejection ordering matters: the assigned
// reviewer check for approve/reject happens inside reviewWorkflowService
// (any authenticated user can hit the route; the service throws if they're
// not the assigned reviewer for that specific review row) — mirrors the
// PHP router's identical permission list (approve/reject take no
// PermissionCheck, only SessionAuth::required()).
app.get('/reviews', requireAuth, asyncHandler(reviewController.queue));
// Owner decision D-310 (point 27): one Approvals page — each row is shown only to someone who may act on it (checked per row, as on /reviews).
app.get('/approvals', requireAuth, asyncHandler(require('./controllers/approvalsController').index));
app.post('/documents/:documentId/reviewers', requireAuth, requirePermission('approve_documents'), verifyCsrf, asyncHandler(reviewController.assign));
app.post('/reviews/:reviewId/approve', requireAuth, verifyCsrf, asyncHandler(reviewController.approve));
app.post('/reviews/:reviewId/reject', requireAuth, verifyCsrf, asyncHandler(reviewController.reject));
app.post('/documents/:documentId/cross-verify', requireAuth, requirePermission('cross_verify_documents'), verifyCsrf, asyncHandler(reviewController.crossVerify));

app.get('/orders/:id/email/compose', requireAuth, requirePermission('generate_documents'), asyncHandler(emailDispatchController.composeGeneric));
app.post('/orders/:id/email/send', requireAuth, requirePermission('generate_documents'), verifyCsrf, asyncHandler(emailDispatchController.requestSendGeneric));
app.get('/orders/:id/documents/:documentId/send', requireAuth, requirePermission('generate_documents'), asyncHandler(emailDispatchController.compose));
app.post('/orders/:id/documents/:documentId/send', requireAuth, requirePermission('generate_documents'), verifyCsrf, asyncHandler(emailDispatchController.requestSend));
app.get('/email-approvals', requireAuth, requirePermission('approve_email_send'), asyncHandler(emailDispatchController.approvalQueue));
app.post('/email-log/:emailLogId/approve', requireAuth, requirePermission('approve_email_send'), verifyCsrf, asyncHandler(emailDispatchController.approve));
app.post('/email-log/:emailLogId/reject', requireAuth, requirePermission('approve_email_send'), verifyCsrf, asyncHandler(emailDispatchController.reject));
app.post('/email-log/:emailLogId/send-now', requireAuth, requirePermission('approve_email_send'), verifyCsrf, asyncHandler(emailDispatchController.sendNow));
// No requirePermission wrapper: a Level-2 approver may cancel any row, but a
// plain requester may also cancel their own — that ownership check can only
// happen once the row is loaded, so it lives in emailDispatchService.cancelSend().
app.post('/email-log/:emailLogId/cancel', requireAuth, verifyCsrf, asyncHandler(emailDispatchController.cancel));

app.get('/orders/:id/amendments', requireAuth, requirePermission('manage_orders'), asyncHandler(amendmentController.index));
app.post('/orders/:id/amendments', requireAuth, requirePermission('manage_orders'), checkOrderLock, verifyCsrf, asyncHandler(amendmentController.create));
// Owner decision D-342: the "Products & prices" amendment and the re-issue checklist's Buyer PO tick.
app.get('/orders/:id/amendments/products/new', requireAuth, requirePermission('manage_orders'), asyncHandler(amendmentController.newProducts));
app.post('/orders/:id/amendments/products', requireAuth, requirePermission('manage_orders'), checkOrderLock, verifyCsrf, asyncHandler(amendmentController.createProducts));
app.post('/orders/:id/amendments/:amendmentId/buyer-po-amended', requireAuth, requirePermission('manage_orders'), checkOrderLock, verifyCsrf, asyncHandler(amendmentController.buyerPoAmended));
app.post('/amendments/:amendmentId/md-approve', requireAuth, requirePermission('approve_documents'), verifyCsrf, asyncHandler(amendmentController.mdApprove));
app.post('/amendments/:amendmentId/reject', requireAuth, requirePermission('approve_documents'), verifyCsrf, asyncHandler(amendmentController.reject));
app.post('/amendments/:amendmentId/generate-document', requireAuth, requirePermission('generate_documents'), verifyCsrf, asyncHandler(amendmentController.generateDocument));
app.post('/amendments/:amendmentId/signed-copy', requireAuth, requirePermission('manage_orders'), uploadLarge.single('signed_copy'), verifyCsrf, asyncHandler(amendmentController.uploadSignedCopy));
app.post('/amendments/:amendmentId/override-reference', requireAuth, requirePermission('edit_locked_data'), verifyCsrf, asyncHandler(amendmentController.overrideReference));

// manage_disputes replaces manage_orders here (docs/schema.sql Section AO)
// — view/raise/status/evidence/enable are privileged-only by default;
// respond_to_disputes is the separate, more broadly grantable permission
// for posting a reply.
app.get('/disputes', requireAuth, requirePermissionAny(['manage_disputes', 'respond_to_disputes']), asyncHandler(disputeController.index));
app.get('/orders/:id/disputes', requireAuth, requirePermissionAny(['manage_disputes', 'respond_to_disputes']), asyncHandler(disputeController.forOrder));
app.post('/orders/:id/disputes', requireAuth, requirePermission('manage_disputes'), verifyCsrf, asyncHandler(disputeController.create));
app.post('/disputes/:disputeId/status', requireAuth, requirePermission('manage_disputes'), verifyCsrf, asyncHandler(disputeController.updateStatus));
app.post('/disputes/:disputeId/documents', requireAuth, requirePermission('manage_disputes'), uploadLarge.single('document'), verifyCsrf, asyncHandler(disputeController.uploadDocument));
app.post('/disputes/:disputeId/replies', requireAuth, requirePermission('respond_to_disputes'), verifyCsrf, asyncHandler(disputeController.postReply));

// Complaint / Process Issue management (docs/schema.sql Section BX) — a
// separate feature from Disputes: always available on any order (never
// gated by dispute_button_visible_to_client), and a two-way conversation
// rather than a staff-only resolution log.
app.get('/complaints', requireAuth, requirePermissionAny(['manage_complaints', 'respond_to_complaints']), asyncHandler(complaintController.index));
app.get('/orders/:id/complaints', requireAuth, requirePermissionAny(['manage_complaints', 'respond_to_complaints']), asyncHandler(complaintController.forOrder));
app.post('/orders/:id/complaints', requireAuth, requirePermission('manage_complaints'), verifyCsrf, asyncHandler(complaintController.create));
app.post('/complaints/:complaintId/status', requireAuth, requirePermission('manage_complaints'), verifyCsrf, asyncHandler(complaintController.updateStatus));
app.post('/complaints/:complaintId/replies', requireAuth, requirePermission('respond_to_complaints'), verifyCsrf, asyncHandler(complaintController.postReply));

app.get('/audit-log', requireAuth, requirePermission('view_audit_log'), requireReport('audit_log'), asyncHandler(auditLogController.index));
app.get('/orders/:id/audit-log', requireAuth, requirePermission('view_audit_log'), asyncHandler(auditLogController.forOrder));
app.get('/orders/:id/dossier', requireAuth, requirePermission('manage_orders'), asyncHandler(ordersController.downloadDossier));
app.post('/orders/:id/pi-form-link', requireAuth, requirePermission('manage_orders'), checkOrderLock, verifyCsrf, asyncHandler(ordersController.generatePiFormLink));
app.post('/orders/:id/pi-form/skip', requireAuth, requirePermission('manage_orders'), checkOrderLock, verifyCsrf, asyncHandler(ordersController.skipPiForm));
app.post('/orders/:id/buyer-action-link', requireAuth, requirePermission('manage_orders'), checkOrderLock, verifyCsrf, asyncHandler(ordersController.generateBuyerActionLink));
app.post('/orders/:id/payment-action-link', requireAuth, requirePermission('manage_orders'), checkOrderLock, verifyCsrf, asyncHandler(ordersController.generatePaymentActionLink));

app.get('/notifications', requireAuth, asyncHandler(notificationController.index));

// --- Phase E: dashboard/reports, admin field-override system, user management, sample data ---
// D-379: /reports opens when at least one report is open to the person (no longer view_reports itself).
app.get('/reports', requireAuth, requireAnyReport(), asyncHandler(reportController.index));
app.get('/reports/client/:clientId', requireAuth, requirePermission('view_reports'), requireReport('per_client'), asyncHandler(reportController.client));
app.get('/reports/order/:orderId', requireAuth, requirePermission('view_reports'), asyncHandler(reportController.order));
app.get('/reports/aggregate', requireAuth, requirePermission('view_reports'), requireReport('aggregate'), asyncHandler(reportController.aggregate));
app.get('/reports/queues', requireAuth, requirePermission('view_reports'), requireReport('queues'), asyncHandler(reportController.queues));
app.get('/reports/payments', requireAuth, requirePermission('view_reports'), requireReport('payments'), asyncHandler(reportController.payments));
app.get('/reports/todays-payments', requireAuth, requirePermission('view_reports'), requireReport('todays_payments'), asyncHandler(reportController.todaysPayments));
app.get('/reports/disputes', requireAuth, requirePermission('view_reports'), requireReport('disputes'), asyncHandler(reportController.disputes));
app.get('/reports/amendments', requireAuth, requirePermission('view_reports'), requireReport('amendments'), asyncHandler(reportController.amendments));
app.get('/reports/trends', requireAuth, requirePermission('view_reports'), requireReport('trends'), asyncHandler(reportController.trends));
app.get('/reports/staff', requireAuth, requirePermission('view_staff_reports'), requireReport('staff_productivity'), asyncHandler(reportController.staff));
app.get('/reports/ageing', requireAuth, requirePermission('view_reports'), requireReport('ageing'), asyncHandler(reportController.ageing));
// Owner decision 1 Nov 2026 (A-7 / A-9): each of these two reports needs only the money it shows.
app.get('/reports/freight-cost', requireAuth, requirePermission('view_logistics_costs'), requireReport('freight_cost'), asyncHandler(reportController.freightCost));
app.get('/reports/products', requireAuth, requirePermission('view_reports'), requireReport('product_sales'), asyncHandler(reportController.products));
app.get('/reports/destination-markets', requireAuth, requirePermission('view_price_buildup'), requireReport('destination_markets'), asyncHandler(reportController.destinationMarkets)); // D-441
app.get('/reports/suppliers', requireAuth, requirePermission('view_purchase_prices'), requireReport('supplier_performance'), asyncHandler(reportController.suppliers));
app.get('/reports/conversion', requireAuth, requirePermission('view_reports'), requireReport('conversion'), asyncHandler(reportController.conversion));
app.get('/reports/performance', requireAuth, requirePermission('view_reports'), requireReport('performance'), asyncHandler(reportController.performance));
app.get('/reports/order-profitability', requireAuth, requirePermission('manage_order_financials'), requireReport('profitability'), asyncHandler(reportController.profitability));
// Owner decision D-245 P5: incentive & commission reports (MD / ED / Accounts — whoever manages or pays incentives or sees the price build-up).
const incentiveReportController = require('./controllers/incentiveReportController');
app.get('/reports/incentives', requireAuth, requirePermissionAny(['manage_incentives', 'pay_incentives', 'view_price_buildup']), requireReport('incentives'), asyncHandler(incentiveReportController.register));
app.get('/reports/incentives/to-pay', requireAuth, requirePermissionAny(['manage_incentives', 'pay_incentives', 'view_price_buildup']), requireReport('incentives'), asyncHandler(incentiveReportController.toPay));
app.get('/reports/incentives/owed', requireAuth, requirePermissionAny(['manage_incentives', 'pay_incentives', 'view_price_buildup']), requireReport('incentives'), asyncHandler(incentiveReportController.owed));
app.get('/reports/incentives/statement', requireAuth, requirePermissionAny(['manage_incentives', 'pay_incentives', 'view_price_buildup']), requireReport('incentives'), asyncHandler(incentiveReportController.statement));
app.post('/reports/save', requireAuth, requirePermission('manage_report_definitions'), requireReport('aggregate'), verifyCsrf, asyncHandler(reportController.saveDefinition));
app.get('/reports/saved/:reportId/run', requireAuth, requirePermission('view_reports'), requireReport('aggregate'), asyncHandler(reportController.runDefinition));
app.post('/reports/saved/:reportId/update', requireAuth, requirePermission('manage_report_definitions'), requireReport('aggregate'), verifyCsrf, asyncHandler(reportController.updateDefinition));
app.post('/reports/saved/:reportId/delete', requireAuth, requirePermission('manage_report_definitions'), requireReport('aggregate'), verifyCsrf, asyncHandler(reportController.deleteDefinition));

app.get('/admin/overrides', requireAuth, requirePermission('edit_locked_data'), asyncHandler(adminOverrideController.index));
app.post('/admin/overrides/document-types', requireAuth, requirePermission('edit_locked_data'), verifyCsrf, asyncHandler(adminOverrideController.updateDocumentTypes));
app.post('/admin/overrides/tc-clauses', requireAuth, requirePermission('edit_locked_data'), verifyCsrf, asyncHandler(adminOverrideController.updateTcClauses));
app.post('/admin/overrides/payment-presets', requireAuth, requirePermission('edit_locked_data'), verifyCsrf, asyncHandler(adminOverrideController.updatePaymentPresets));

app.get('/admin/field-protection', requireAuth, requirePermission('manage_field_protection'), asyncHandler(fieldProtectionController.index));
app.post('/admin/field-protection/request', requireAuth, requirePermission('manage_field_protection'), verifyCsrf, asyncHandler(fieldProtectionController.createRequest));
app.post('/admin/field-protection/:requestId/approve', requireAuth, requirePermission('manage_field_protection'), verifyCsrf, asyncHandler(fieldProtectionController.approve));
app.post('/admin/field-protection/:requestId/reject', requireAuth, requirePermission('manage_field_protection'), verifyCsrf, asyncHandler(fieldProtectionController.reject));

app.get('/admin/data-export', requireAuth, requirePermission('data_export_run'), asyncHandler(dataExportController.index));
// D-260: Admin › Backups — read-only status of the nightly backup jobs.
app.get('/admin/backups', requireAuth, requirePermission('manage_company_settings'), asyncHandler(backupController.index));
app.get('/admin/scheduled-jobs', requireAuth, requirePermission('manage_company_settings'), asyncHandler(backupController.scheduledJobs)); // 2 Dec 2026
app.get('/admin/data-export/schema', requireAuth, requirePermission('data_export_run'), asyncHandler(dataExportController.downloadSchema));
app.get('/admin/data-export/data', requireAuth, requirePermission('data_export_run'), asyncHandler(dataExportController.downloadData));

app.get('/users', requireAuth, requirePermission('manage_users'), asyncHandler(userController.index));
app.post('/users/create', requireAuth, requirePermission('manage_users'), verifyCsrf, asyncHandler(userController.create));
app.get('/users/:id/edit', requireAuth, requirePermission('manage_users'), asyncHandler(require('./controllers/sopAccessController').loadUserExtrasCard), asyncHandler(require('./controllers/reportAccessController').loadUserExtrasCard), asyncHandler(userController.editForm));
app.post('/users/:id/update', requireAuth, requirePermission('manage_users'), verifyCsrf, asyncHandler(userController.update));
app.post('/users/:id/toggle-active', requireAuth, requirePermission('manage_users'), verifyCsrf, asyncHandler(userController.toggleActive));
app.post('/users/:id/archive', requireAuth, requirePermission('manage_users'), verifyCsrf, asyncHandler(userController.archive));
app.post('/users/:id/unarchive', requireAuth, requirePermission('manage_users'), verifyCsrf, asyncHandler(userController.unarchive));
app.post('/users/:id/delete', requireAuth, requirePermission('manage_users'), verifyCsrf, asyncHandler(userController.deleteUser));
app.post('/users/:id/force-reset-password', requireAuth, requirePermission('manage_users'), verifyCsrf, asyncHandler(userController.forceResetPassword));

app.get('/sample-data', requireAuth, requirePermission('manage_sample_data'), asyncHandler(sampleDataController.index));
app.post('/sample-data/load', requireAuth, requirePermission('manage_sample_data'), verifyCsrf, asyncHandler(sampleDataController.load));
app.post('/sample-data/clear', requireAuth, requirePermission('manage_sample_data'), verifyCsrf, asyncHandler(sampleDataController.clear));

// --- Associate portal (owner decision 1 Nov 2026, AS-1): its own login (password + e-mailed code), separate from staff and buyers. ---
const requireAssociateAuth = asyncHandler(associateAuth.required());
app.get('/associate/login', asyncHandler(associatePortalController.showLogin));
app.post('/associate/login', verifyCsrf, asyncHandler(associatePortalController.login));
app.get('/associate/login/code', asyncHandler(associatePortalController.showCode));
app.post('/associate/login/code', verifyCsrf, asyncHandler(associatePortalController.verifyCode));
app.get('/associate/login/:code', asyncHandler(associatePortalController.showBrandLogin)); // D-431: a brand's login address (after /associate/login/code)
app.get('/associate/forgot-password', asyncHandler(associatePortalController.showForgotPassword)); // D-282
app.post('/associate/forgot-password', verifyCsrf, asyncHandler(associatePortalController.forgotPassword)); // D-282
app.post('/associate/keep-alive', requireAssociateAuth, verifyCsrf, asyncHandler(require('./controllers/sessionController').associateKeepAlive)); // D-283
app.get('/associate/set-password/:token', asyncHandler(associatePortalController.showSetPassword));
app.post('/associate/set-password/:token', verifyCsrf, asyncHandler(associatePortalController.setPassword));
app.get('/associate/logout', asyncHandler(associatePortalController.logout));
app.post('/associate/logout', verifyCsrf, asyncHandler(associatePortalController.logout));
app.get('/associate', requireAssociateAuth, asyncHandler(associatePortalController.home));
app.get('/associate/clients', requireAssociateAuth, asyncHandler(associatePortalController.clients));
app.post('/associate/invitations', requireAssociateAuth, verifyCsrf, asyncHandler(associatePortalController.createInvitation));
app.post('/associate/invitations/:id/cancel', requireAssociateAuth, verifyCsrf, asyncHandler(associatePortalController.cancelInvitation));
app.post('/associate/invitations/:id/:action', requireAssociateAuth, verifyCsrf, asyncHandler(associatePortalController.clientHelp)); // D-463: resend-confirmation / buyer-email / new-link / ask
app.get('/associate/orders', requireAssociateAuth, asyncHandler(associatePortalController.orders));
app.get('/associate/orders/:id', requireAssociateAuth, asyncHandler(associatePortalController.order));
app.get('/associate/prices', requireAssociateAuth, asyncHandler(associatePortalController.prices));
// Owner decision D-255 (5 Nov 2026): catalogue with no prices, get a price for chosen options (replaces P3's price range).
app.get('/associate/catalogue', requireAssociateAuth, asyncHandler(associatePortalController.catalogue));
app.get('/associate/catalogue/:id', requireAssociateAuth, asyncHandler(associatePortalController.getPriceForm));
app.post('/associate/catalogue/:id/price', requireAssociateAuth, verifyCsrf, asyncHandler(associatePortalController.requestPrice));
app.get('/associate/price-requests/:id', requireAssociateAuth, asyncHandler(associatePortalController.priceRequest));
app.get('/associate/commission', requireAssociateAuth, asyncHandler(associatePortalController.commission));
// D-410 (8): the associate's payment advices (their own only).
app.get('/associate/payment-advices/:id/:format', requireAssociateAuth, asyncHandler(associatePortalController.paymentAdvice));
app.post('/associate/commission/:id/invoice', requireAssociateAuth, uploadLarge.single('invoice_file'), verifyCsrf, asyncHandler(associatePortalController.uploadInvoice));
app.get('/associate/profile', requireAssociateAuth, asyncHandler(associatePortalController.profile));
app.get('/associate/registration', requireAssociateAuth, asyncHandler(associatePortalController.registration)); // D-504
app.post('/associate/registration', requireAssociateAuth, uploadLarge.fields([{ name: 'id_file', maxCount: 1 }, { name: 'address_file', maxCount: 1 }]), verifyCsrf, asyncHandler(associatePortalController.saveRegistration)); // D-504
app.post('/associate/profile', requireAssociateAuth, verifyCsrf, asyncHandler(associatePortalController.saveProfile));
app.post('/associate/documents', requireAssociateAuth, uploadMedia.single('document_file') /* D-456: a recorded video up to 50 MB; the upload type caps each kind */, verifyCsrf, asyncHandler(associatePortalController.uploadDocument));
app.post('/associate/documents/:id/remove', requireAssociateAuth, verifyCsrf, asyncHandler(associatePortalController.removeDocument)); // D-458
app.get('/associate/documents/:id', requireAssociateAuth, asyncHandler(associatePortalController.downloadDocument));
app.post('/associate/bank', requireAssociateAuth, uploadLarge.single('proof_file'), verifyCsrf, asyncHandler(associatePortalController.requestBank));
// D-293: the associate confirms new bank details (last 4 digits + e-mailed code), or "This is not me — cancel it".
app.get('/associate/bank/confirm', requireAssociateAuth, asyncHandler(associatePortalController.showBankConfirm));
app.post('/associate/bank/confirm/code', requireAssociateAuth, verifyCsrf, asyncHandler(associatePortalController.sendBankCode));
app.post('/associate/bank/confirm', requireAssociateAuth, verifyCsrf, asyncHandler(associatePortalController.confirmBank));
app.post('/associate/bank/not-me', requireAssociateAuth, verifyCsrf, asyncHandler(associatePortalController.bankNotMe));
app.get('/associate/agreement', requireAssociateAuth, asyncHandler(associatePortalController.downloadAgreement));
app.get('/associate/agreement/to-sign', requireAssociateAuth, asyncHandler(associatePortalController.downloadAgreementToSign)); // D-459
app.get('/associate/messages', requireAssociateAuth, asyncHandler(associatePortalController.messages));
app.post('/associate/messages', requireAssociateAuth, verifyCsrf, asyncHandler(associatePortalController.sendMessage));

// --- Client portal (authenticated, structurally separate from staff /
// requireAuth) — gated by clientAuth.required(), a different session key. ---
const requireClientAuth = clientAuth.required();
app.post('/client/keep-alive', requireClientAuth, verifyCsrf, asyncHandler(require('./controllers/sessionController').clientKeepAlive)); // D-283
app.get('/client', requireClientAuth, asyncHandler(clientPortalController.dashboard));
app.get('/client/account', requireClientAuth, asyncHandler(clientPortalController.showAccount));
app.post('/client/account/password', requireClientAuth, verifyCsrf, asyncHandler(clientPortalController.changePassword));
app.post('/client/account/forget-devices', requireClientAuth, verifyCsrf, asyncHandler(clientPortalController.forgetDevices)); // D-471
app.get('/client/orders/:id', requireClientAuth, asyncHandler(clientPortalController.showOrder));
app.get('/client/orders/:id/reorder', requireClientAuth, asyncHandler(clientPortalController.showReorderForm));
app.post('/client/orders/:id/reorder', requireClientAuth, verifyCsrf, asyncHandler(clientPortalController.submitReorder));
app.post('/client/orders/:id/comments', requireClientAuth, orderMessageFiles(), verifyCsrf, asyncHandler(clientPortalController.postComment));
app.get('/client/orders/:id/comment-attachments/:fileId/download', requireClientAuth, asyncHandler(clientPortalController.downloadCommentAttachment));
app.get('/client/orders/:id/payment-reports/:reportId/screenshot', requireClientAuth, asyncHandler(clientPortalController.downloadPaymentScreenshot));
app.post('/client/orders/:id/report-payment', requireClientAuth, uploadLarge.single('screenshot'), verifyCsrf, asyncHandler(clientPortalController.reportPayment));
app.post('/client/orders/:id/buyer-po', requireClientAuth, uploadLarge.single('document'), verifyCsrf, asyncHandler(clientPortalController.uploadBuyerPo));
app.post('/client/orders/:id/acknowledge-oc', requireClientAuth, verifyCsrf, asyncHandler(clientPortalController.acknowledgeOc));
app.post('/client/orders/:id/disputes', requireClientAuth, verifyCsrf, asyncHandler(clientPortalController.raiseDispute));
app.post('/client/orders/:id/complaints', requireClientAuth, verifyCsrf, asyncHandler(clientPortalController.raiseComplaint));
app.post('/client/orders/:id/complaints/:complaintId/replies', requireClientAuth, verifyCsrf, asyncHandler(clientPortalController.postComplaintReply));
app.post('/client/orders/:id/feedback', requireClientAuth, verifyCsrf, asyncHandler(clientPortalController.submitFeedback));
app.get('/client/documents/:id/download', requireClientAuth, asyncHandler(clientPortalController.downloadDocument));

// --- 404 fallback (mirrors the PHP Router's default) ---
app.use((req, res) => {
  res.status(404).send('404 Not Found');
});

// QA-5 UP-03 (PHP names this defect, but Node has its own version of the
// same "oversized upload gives a confusing error" class: multer's own
// middleware throws a MulterError before any route handler runs, which
// otherwise fell straight through to the generic 500 handler below with no
// indication of what actually went wrong — a staff member trying to upload
// a large amendment/dispute document just sees "something went wrong").
app.use((err, req, res, next) => {
  if (err && err.code === 'LIMIT_FILE_SIZE') {
    res.status(413);
    res.renderView('errors/413', { maxLabel: req.uploadLimitLabel || '5 MB', backUrl: safeRedirectBack(req), wrapClass: 'intake-wrap' }, 'layout/bare');
    return;
  }
  // QA Round 5, R5-07: any other upload problem multer rejects (a file
  // under a field name this form doesn't have, too many files, ...) is a
  // bad request, not a server error — nothing has been stored.
  // HNT-007 (QA 13 Nov 2026): a multipart body the parser (busboy) itself cannot read —
  // e.g. a file name holding a NUL byte ("Malformed part header") — is the same kind of
  // bad upload: nothing was stored, so it gets the same answer instead of a 500.
  const busboyError = err && !String(err.name || '').startsWith('Multer') && req.is && req.is('multipart/form-data')
    && /^(Malformed part header|Unexpected end of form|Multipart: Boundary not found|Malformed content-disposition|Part terminated early)/i.test(String(err.message || ''));
  if (err && (err.name === 'MulterError' || busboyError)) {
    // QA Round 6, R6-N03: back to the form with a message (and what was
    // typed so far), the same as PHP, instead of a bare error page.
    const message = 'We could not accept that file, so nothing was saved. Please add the file with the "Choose file" button on this form and try again.';
    if (req.xhr || String(req.get('Accept') || '').includes('application/json')) {
      res.status(400).json({ error: message });
      return;
    }
    flash.set(req, 'error', message);
    if (req.body && typeof req.body === 'object' && Object.keys(req.body).length > 0) {
      flash.setOld(req, req.body);
    }
    res.redirect(safeRedirectBack(req));
    return;
  }
  next(err);
});

// External QA report R-01/R-03/R-04/R-09/R-11/R-12: no form anywhere
// validated a field against what the database would actually accept —
// text longer than its column (R-01/R-12, SQLSTATE 22001), an impossible
// date like 30-Feb or a non-numeric amount (R-03/R-09/R-11, SQLSTATE
// 22007), or an id referencing a row that doesn't exist (R-04, SQLSTATE
// 23000). Each crashed the request as an uncaught mysql2 error: a raw
// HTTP 500, no flash message, every field the user typed lost. Safe to
// treat generically everywhere in this app, since every write here comes
// from a user-submitted form field. This is the single chokepoint every
// affected form's request already passes through (asyncHandler funnels
// every rejected controller promise to next(err), landing here), so one
// fix closes the crash for all of them at once rather than requiring an
// individual check added to every form (a real, separate, much larger
// follow-up — see R-01's own fix direction for the ideal per-field/HTML
// maxlength UX this does not replace).
const MESSAGE_FOR_SQLSTATE = {
  // "String data, right truncated" — a field longer than its column (R-01/R-12).
  22001: 'One of the fields you entered is too long for this form — please shorten it and try again. Nothing was saved.',
  // "Invalid datetime format" — covers both an impossible date like
  // 30-Feb (R-03/R-09/R-11) and a non-numeric amount in a DECIMAL column
  // (R-09) — MySQL uses this same SQLSTATE for both.
  22007: "One of the dates or numbers you entered isn't valid — please check it and try again. Nothing was saved.",
  // "Integrity constraint violation" — either a duplicate value where one
  // must be unique, or an id referring to a row that doesn't exist (R-04).
  23000: "That couldn't be saved — either this already exists, or it refers to something that no longer exists. Please check your input and try again.",
};

// QA Round 6, R6-N16: two saves of one client email at the same moment both
// pass the "already used" check; the unique index uq_clients_email
// (docs/migrations/2026-10-31a) refuses the second. Port of
// Router::CLIENT_EMAIL_TAKEN.
const CLIENT_EMAIL_TAKEN = 'Another client already uses this email — each client needs its own (the client portal logs in by it). Nothing was saved.';

app.use((err, req, res, next) => {
  const message = err && err.sqlState === '23000' && String(err.message || '').includes('uq_clients_email')
    ? CLIENT_EMAIL_TAKEN
    : (err ? MESSAGE_FOR_SQLSTATE[err.sqlState] : undefined);
  if (!message) {
    next(err);
    return;
  }
  const wantsJson = req.xhr || String(req.get('Accept') || '').includes('application/json');
  if (wantsJson) {
    res.status(422).json({ error: message });
    return;
  }
  flash.set(req, 'error', message);
  if (req.body && Object.keys(req.body).length > 0) {
    flash.setOld(req, req.body);
  }
  res.redirect(safeRedirectBack(req));
});

// External QA report R-05: a form body over Express's default 100kb
// limit (a genuine admin editing long T&C/legal text could hit this)
// crashed as an unhandled PayloadTooLargeError before any route handler
// ran — the fuzzer hit this 25 times. The limit itself is raised where
// the body parsers are configured (see express.urlencoded/express.json
// above); this is the friendly fallback for whatever still exceeds it.
app.use((err, req, res, next) => {
  if (!err || err.type !== 'entity.too.large') {
    next(err);
    return;
  }
  const message = 'The data you submitted is too large for this form to accept. Please shorten it and try again.';
  const wantsJson = req.xhr || String(req.get('Accept') || '').includes('application/json');
  if (wantsJson) {
    res.status(413).json({ error: message });
    return;
  }
  res.status(413);
  // The body parsers run before res.renderView is set up, so fall back to
  // plain HTML when it is not there yet.
  if (typeof res.renderView !== 'function') {
    res.send(`<h1>413 — Too much data</h1><p>${message}</p>`);
    return;
  }
  res.renderView('errors/413', { maxLabel: '2 MB', backUrl: safeRedirectBack(req), tooMuchData: true, wrapClass: 'intake-wrap' }, 'layout/bare');
});

/**
 * Only ever redirects back to a same-origin relative path — the Referer
 * header is client-supplied and must never be trusted for an
 * absolute/external redirect target (open-redirect risk).
 */
function safeRedirectBack(req) {
  const referer = req.get('Referer') || '';
  if (referer) {
    try {
      const url = new URL(referer);
      if (url.host === req.get('host')) {
        return url.pathname + url.search;
      }
    } catch (e) {
      // malformed Referer — fall through to the safe default below
    }
  }
  return '/';
}

// --- Error handler (never leak stack traces outside APP_ENV=local, same rule as bootstrap.php's display_errors) ---
app.use((err, req, res, next) => { // eslint-disable-line no-unused-vars
  logger.error('UNHANDLED ERROR', err, { method: req.method, url: req.originalUrl, user: req.user ? req.user.id : null });
  // QA Round 7, R7-N04: the database is briefly unreachable — this request
  // fails with 503 (try again), the site stays up.
  if (isTransientDbError(err)) {
    res.set('Retry-After', '10');
    if (req.xhr || String(req.get('Accept') || '').includes('application/json')) {
      res.status(503).json({ error: UNAVAILABLE_MESSAGE });
    } else {
      res.status(503).send(`<h1>503 — Please try again</h1><p>${UNAVAILABLE_MESSAGE}</p>`);
    }
    return;
  }
  if (env.isLocal()) {
    res.status(500).send(`<pre>${escapeHtml(err.stack || String(err))}</pre>`);
  } else {
    res.status(500).send('<h1>500 — Something went wrong</h1><p>The error has been logged.</p>');
  }
});

function escapeHtml(s) {
  return String(s).replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
}

// HNT-008: every id-like parameter of every route above is validated (registered after the last route).
registerIdParams();
app.routeIdParams = routeIdParams;

const port = env.getInt('PORT', 3000);
app.listen(port, () => {
  console.log(`NexaCrest (Node/MySQL) listening on port ${port} [APP_ENV=${env.get('APP_ENV', 'production')}]`);
});

// --- Background jobs: optional in-process scheduler ---
// Off by default — the deployment guide's default setup uses external
// OS-level cron/systemd timers instead (see src/jobs/scheduler.js's own
// docblock for the tradeoffs of each option; never run both, or alerts
// and deferred emails double-fire). Set RUN_JOBS_IN_PROCESS=true in .env
// to have this same process run them on an internal node-cron schedule
// instead of configuring separate cron entries.
if (env.getBool('RUN_JOBS_IN_PROCESS', false)) {
  require('./jobs/scheduler').start();
}

module.exports = app;
