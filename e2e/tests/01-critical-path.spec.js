'use strict';

const path = require('path');
const { test, expect } = require('@playwright/test');
const { login, ROLES } = require('./support/auth');
const { assignSecondPersonAndApprove } = require('./support/review');
const ADMIN_NAME = ROLES.admin.name;

/**
 * Critical-path UI smoke test: one real CIF order, created and walked
 * through all 9 pipeline stage gates exactly as staff would in the
 * browser, through to status = 'complete'. CIF (not FOB) is deliberately
 * chosen so Stage 6 (Freight Payment) is exercised rather than
 * auto-skipped — genuine 9-of-9 stage coverage.
 *
 * The order page is a vertical sequence of native <details>/<summary>
 * step-cards (views/orders/show.php) — each one collapsed/expanded
 * independently, no single-active-panel JS. The top stage stepper
 * (`.process-step[data-stage=N]`) still exists and opens (and scrolls
 * to) whichever card covers that DB stage — used for each document
 * type's own Generate action. Review/approve is different: every
 * document type's reviewer-assignment/approve widget lives inside the
 * single `#document-review-approval` reference card (reachable from
 * anywhere, not tied to any one stage), which — like every other
 * reference card — renders collapsed unless it happens to be the
 * order's current step, so reaching it needs its own explicit open.
 *
 * A stage's gate only passes once that stage's own document is approved
 * (mail sending is off on the dev servers, so approval is enough) — each
 * stage step below generates and approves its document before the gate.
 *
 * This only drives the actions that actually pass each stage's gate
 * (confirmed against each controller method, not assumed from the
 * TEST_PLAN's one-line summaries) — it deliberately skips every
 * non-gating optional step (FIRC/INR-actual recording, exchange-rate
 * entry, "Mark Scanned BL Copy Sent", the Stage 9 original-BL
 * record-keeping steps) to stay a lean smoke test rather than an
 * exhaustive one.
 */

const DUMMY_FILE = path.join(__dirname, 'fixtures', 'dummy-signed-copy.pdf');
const UNIQUE = Date.now();

// Clicks a stage stepper dot, which opens (and scrolls to) whichever
// step-card(s) cover that DB stage — the Advance Payment form lives in
// the Stage 3 "PI & Advance Payment" step-card, reached the same way as
// every other stage's own primary action.
async function openStage(page, stageNumber) {
  await page.locator(`.process-step[data-stage="${stageNumber}"]`).click();
}

function docForm(page, orderId, typeCode) {
  return page.locator(
    `form[action="/orders/${orderId}/documents/generate"]:has(input[name="document_type"][value="${typeCode}"])`
  );
}

// Every document type's Generate button lives in its own stage panel,
// not uniformly in a single "Documents & Approvals" panel — only QT
// and ANNEXA actually sit in data-stage="1". External QA report TI-10:
// this map had drifted (missing SUPPO/CI entirely, both silently
// defaulting to the now-wrong ?? 1 below; OC also moved to Stage 4
// after the order page's stage re-sequencing) — re-derived directly
// from views/orders/show.php's own data-stage sections rather than
// assumed from the TEST_PLAN's simplified summary.
const DOC_GENERATE_STAGE = { BUYERPO: 2, PI: 3, OC: 4, SUPPO: 5, FDN: 6, PL: 7, BLI: 7, CI: 8, COOPREP: 9 };

/**
 * Owner decisions (2026-10-28 / 2026-10-28): downloads the newest generated
 * document of a type from the order page's document list — PDF and Word —
 * the way staff do, and returns each one's text (whitespace-flattened).
 */
async function downloadedDocumentTexts(page, typeCode) {
  const fs = require('fs');
  const os = require('os');
  const { execFileSync } = require('child_process');
  const row = page.locator('tr', { hasText: `/${typeCode}/` }).filter({ has: page.locator('a[href*="format=pdf"]') }).first();
  const flat = (s) => s.replace(/&amp;/g, '&').replace(/&quot;/g, '"').replace(/&#39;|&apos;/g, "'").replace(/ /g, ' ').replace(/\s+/g, ' ').trim();
  const texts = {};
  for (const [kind, format] of [['PDF', 'pdf'], ['Word', 'docx']]) {
    const href = await row.locator(`a[href*="format=${format}"]`).first().getAttribute('href');
    const response = await page.request.get(href);
    expect(response.ok(), `${typeCode} ${kind} download`).toBeTruthy();
    const file = path.join(os.tmpdir(), `e2e-${typeCode}-${Date.now()}.${format}`);
    fs.writeFileSync(file, await response.body());
    try {
      texts[kind] = format === 'pdf'
        ? flat(execFileSync('pdftotext', [file, '-']).toString('utf8'))
        : flat(execFileSync('unzip', ['-p', file, 'word/document.xml']).toString('utf8').replace(/<w:br\/>|<\/w:p>/g, ' ').replace(/<[^>]+>/g, ''));
    } finally {
      fs.unlinkSync(file);
    }
  }
  return texts;
}

const BANK_CHARGES = 'All bank charges outside India are for the Buyer\'s account — please remit the full amount (charges option "OUR").';

async function generateDocument(page, orderId, typeCode, expectedBannerSubstring, { docx = false } = {}) {
  await openStage(page, DOC_GENERATE_STAGE[typeCode] ?? 1);
  if (docx) await docForm(page, orderId, typeCode).locator('input[name="generate_docx"]').check();
  await docForm(page, orderId, typeCode).locator('button[type="submit"]').click();
  await expect(page.locator('.alert')).toContainText(expectedBannerSubstring);
}

function documentPanel(page, typeCode) {
  // The order-detail-page rebuild wraps the whole "Documents & Approvals"
  // section in its own outer <details class="step-card">, which itself
  // "has" a matching nested summary descendant (the document-specific
  // review widget this is actually looking for) — excluding .step-card
  // keeps this matching only the innermost, document-specific <details>,
  // not the step-card wrapper around all of them.
  return page
    .locator('details:not(.step-card)')
    .filter({ has: page.locator('summary', { hasText: new RegExp('^\\s*' + typeCode + '\\s') }) })
    .first();
}

// #document-review-approval is a reference card (same bucket as Payment
// Overview/Compliance Checklist/Amendments) — it renders collapsed by
// default, not tied to any stage stepper dot, so every document's
// review/approve widget needs this opened explicitly first.
async function openDocumentReviewCard(page) {
  await page.locator('#document-review-approval').evaluate((el) => { const p = el.closest('[data-page-tab-panel]'); if (p && p.hidden) { document.querySelector('[data-tab-target="' + p.id + '"]').click(); } el.open = true; }) /* app audit 5 Dec 2026: it sits in the order page's Documents tab */;
}

/** Owner decision 1 Nov 2026 (A-2): a second person (the ED) reviews and approves. */
async function assignSelfAndApprove(page, typeCode) {
  await assignSecondPersonAndApprove(page, typeCode);
}

// Opens a card by id and every ancestor <details> above it (e.g.
// #compliance-checklist nests inside Step 8's .step-group) — a closed
// ancestor hides a nested card regardless of its own `open` state.
async function openCardAndAncestors(page, selector) {
  await page.locator(selector).evaluate((el) => {
    for (let node = el; node; node = node.parentElement ? node.parentElement.closest('details') : null) {
      node.open = true;
    }
  });
}

// Order closure now blocks (OrderController::markFullySettled) while any
// compliance-task or export-benefit-scheme row is unresolved — both are
// always materialized at order creation, never left as a missing row.
// The checklist is split in two (Step 7: with the Supplier PO; Step 10:
// before shipment), each card with its own "Mark All N/A".
async function resolveComplianceChecklistIfNeeded(page, orderId) {
  for (const cardId of ['#compliance-checklist', '#compliance-checklist-shipment']) {
    if (await page.locator(cardId).count() === 0) { continue; }
    await openCardAndAncestors(page, cardId);
    const markAllNaForm = page.locator(`${cardId} form[action="/orders/${orderId}/compliance-tasks/mark-all-na"]`);
    if (await markAllNaForm.count() === 0) { continue; }
    await markAllNaForm.locator('input[name="skip_reason"]').fill('Not applicable to this smoke-test order');
    await markAllNaForm.getByRole('button', { name: 'Mark All N/A' }).click();
    await expect(page.locator('.alert')).toBeVisible();
  }
}

// Owner rule (2026-10-26): every sub-step waits for the one before it, so
// the walk below goes card by card. Submits the one form posting to
// `action` (its card must already be unlocked), filling `fields` first.
async function submitStepForm(page, stageNumber, action, fields, buttonName, scope = '') {
  await openStage(page, stageNumber);
  const form = page.locator(`${scope} form[action="${action}"]`.trim());
  for (const [name, value] of Object.entries(fields || {})) {
    await form.locator(`[name="${name}"]`).fill(value);
  }
  // Wait for the real page reload — a submit the browser refused (a
  // required field left empty) then fails here instead of passing on an
  // older banner.
  await Promise.all([page.waitForEvent('load'), form.getByRole('button', { name: buttonName }).click()]);
  await expect(page.locator('.alert')).toBeVisible();
}

// Owner decisions (2026-10-27): bill first, then pay — add a vendor bill in
// the card `cardSelector`, then record the payment against it.
async function addAndPayBill(page, stageNumber, cardSelector, fields, billNo, amount) {
  await openStage(page, stageNumber);
  const card = page.locator(cardSelector);
  const addForm = card.locator('form[action*="/vendor-bills/"]').first();
  for (const [name, value] of Object.entries(fields)) {
    await addForm.locator(`select[name="${name}"]`).selectOption(value);
  }
  await addForm.locator('input[name="bill_no"]').fill(billNo);
  await addForm.locator('input[name="bill_date"]').fill(new Date().toISOString().slice(0, 10));
  await addForm.locator('input[name="taxable_inr"]').fill(amount);
  // UI-013 (13 Nov 2026): required drop-downs start at "Choose…" — pick Final and a GST rate when not given.
  if ((await addForm.locator('select[name="payment_kind"]').count()) && (await addForm.locator('select[name="payment_kind"]').inputValue()) === '') {
    await addForm.locator('select[name="payment_kind"]').selectOption('final');
  }
  if ((await addForm.locator('select[name="gst_rate_pct"]').inputValue()) === '') {
    await addForm.locator('select[name="gst_rate_pct"]').selectOption({ index: 1 });
  }
  // GST is a rate (%) from the dropdown; the amount and total fill themselves.
  const rate = Number(await addForm.locator('select[name="gst_rate_pct"]').inputValue());
  const gst = Math.round(Number(amount) * rate) / 100;
  await expect(addForm.locator('[data-gst-amount]')).toHaveValue(gst.toFixed(2));
  await expect(addForm.locator('[data-gst-total]')).toHaveValue((Number(amount) + gst).toFixed(2));
  await addForm.locator('input[name="bill_file"]').setInputFiles(DUMMY_FILE);
  await Promise.all([page.waitForEvent('load'), addForm.getByRole('button', { name: 'Add Bill' }).click()]);
  await expect(page.locator('.alert')).toContainText(billNo);

  await openStage(page, stageNumber);
  const row = page.locator(cardSelector).locator('tr', { hasText: billNo });
  await row.locator('details.vendor-bill-pay > summary').click();
  await row.locator('select[name="payment_mode"]').selectOption({ index: 1 }); // UI-013: "Choose…" first
  await row.locator('input[name="payment_ref"]').fill(`UTR-${billNo}`);
  await Promise.all([page.waitForEvent('load'), row.getByRole('button', { name: 'Save Payment' }).click()]);
  await expect(page.locator('.alert')).toContainText(`against bill ${billNo} recorded`);
}

// Step 5c (Generate PI) stays locked until the client's PI-stage form is
// applied — this smoke order's client never uses it, so staff skip it.
async function skipPiForm(page, orderId) {
  await openStage(page, 3);
  const skip = page.locator('details.pi-form-skip').first();
  await skip.locator('summary').click();
  await skip.locator('input[name="skip_reason"]').fill('Smoke-test client — details unchanged from the Quotation');
  await skip.getByRole('button', { name: /Skip PI Form/ }).click();
  await expect(page.locator('.alert')).toContainText('PI-stage form skipped');
}

async function resolveExportBenefitSchemes(page, orderId) {
  // Owner decision (2026-10-26): eligibility is Step 12b (#financials-12b).
  await page.goto(`/orders/${orderId}#financials-12b`);
  await openCardAndAncestors(page, '#financials-12b');
  // One form, every scheme at once (owner request 2026-10-26).
  const form = page.locator(`form[action="/orders/${orderId}/export-benefit-schemes"]`);
  const pendingRows = form.locator('tr').filter({ has: page.locator('select[data-scheme-status] option[value="pending"][selected]') });
  const count = await pendingRows.count();
  if (count === 0) { return; }
  for (let i = 0; i < count; i++) {
    const row = pendingRows.nth(i);
    await row.locator('input[data-scheme-reason]').fill('Not applicable to this smoke-test order');
    await row.locator('select[data-scheme-status]').selectOption('not_eligible');
  }
  await form.getByRole('button', { name: 'Save All Schemes' }).click();
  await expect(page.locator('.alert')).toContainText('eligibility saved');
}


// Owner request (2026-10-27): Step 9a picks the freight forwarder from the
// Logistics Partners directory (manage_logistics_partners — Admin/MD/ED).
async function addLogisticsPartner(page, name) {
  await page.goto('/logistics-partners/create');
  await page.locator('input[name="partner_name"]').fill(name);
  await page.locator('select[name="service_type"]').selectOption('freight_forwarder');
  await page.locator('form[action="/logistics-partners"] button[type="submit"]').click();
  await expect(page.locator('.alert')).toContainText('added to the logistics partners directory');
}

// Suppliers live in the Suppliers directory (manage_suppliers — Admin/MD/
// ED), not an inline form on the order page; adding one lands on its
// edit page with a success banner.
async function addSupplierInDirectory(page, name, types) {
  await page.goto('/suppliers/create');
  await page.locator('input[name="supplier_legal_name"]').fill(name);
  for (const type of types) {
    await page.locator(`input[name="types[]"][value="${type}"]`).check();
  }
  await page.getByRole('button', { name: 'Add Supplier' }).click();
  await expect(page.locator('.alert')).toContainText('added to the suppliers directory');
}

test('staff can create a CIF order and walk it through all 9 stage gates to completion', async ({ page }) => {
  // Every stage now generates and approves its own document before its
  // gate — well past the suite's 60s default.
  test.setTimeout(240_000);

  // Several gate-confirming actions (advance/freight/balance clear, etc.)
  // use a native onsubmit confirm() as a last-are-you-sure check — accept
  // it automatically so the suite proceeds as a confident operator would.
  page.on('dialog', (dialog) => dialog.accept());

  await login(page);

  let orderId;

  await test.step('Create a fresh client', async () => {
    await page.goto('/clients/create');
    await page.locator('input[name="company_legal_name"]').fill(`Playwright Smoke Buyer ${UNIQUE}`);
    await page.locator('input[name="billing_address_line1"]').fill('1 Smoke Test Street');
    await page.locator('input[name="billing_city"]').fill('Test City');
    await page.locator('input[name="billing_country"]').fill('Test Country');
    await page.locator('input[name="email"]').fill(`smoke-buyer-${UNIQUE}@nexacrest.test`);
    await page.locator('select[name="country_of_destination"]').selectOption('Netherlands'); // D-441: chosen from the list
    await page.getByRole('button', { name: 'Create Client' }).click();
    await expect(page).toHaveURL(/\/clients\/\d+$/);
  });

  const clientId = Number(page.url().match(/\/clients\/(\d+)$/)[1]);

  await test.step('Create a CIF order for that client', async () => {
    await page.goto('/orders/create');
    await page.locator('select[name="client_id"]').selectOption(String(clientId));
    await page.locator('select[name="incoterm_id"]').selectOption({ label: 'CIF' });
    await page.locator('select[name="container_type"]').selectOption({ label: '20ft Standard' }); // D-376: required
    const eurValue = await page
      .locator('select[name="currency_id"] option', { hasText: 'EUR' })
      .first()
      .getAttribute('value');
    await page.locator('select[name="currency_id"]').selectOption(eurValue);
    const presetValue = await page
      .locator('select[name="payment_preset_id"] option', { hasText: 'Standard' })
      .first()
      .getAttribute('value');
    await page.locator('select[name="payment_preset_id"]').selectOption(presetValue);
    await page.locator('input[name="port_of_discharge_text"]').fill('Rotterdam, Netherlands');
    await page.locator('input[name="indicative_freight_amount"]').fill('950');
    await page.locator('input[name="indicative_insurance_amount"]').fill('120');

    await page.locator('input[name="product_description[]"]').first().fill('Granite Memorial Headstone');
    await page.locator('input[name="product_quantity[]"]').first().fill('100');
    await page.locator('input[name="product_unit_price[]"]').first().fill('45.00');
    await page.locator('input[name="product_hs_code[]"]').first().fill('68022310');

    await page.getByRole('button', { name: 'Create Order' }).click();
    await expect(page).toHaveURL(/\/orders\/\d+$/);
  });

  orderId = Number(page.url().match(/\/orders\/(\d+)$/)[1]);

  await test.step('Stage 1 — Enquiry & Quotation: generate QT and get it approved', async () => {
    await generateDocument(page, orderId, 'QT', 'generated');
    await assignSelfAndApprove(page, 'QT');
  });

  await test.step('Stage 2 — Buyer PO: generate + approve, then the buyer signs it through the Buyer PO Action Link (4b)', async () => {
    await generateDocument(page, orderId, 'BUYERPO', 'generated');
    await assignSelfAndApprove(page, 'BUYERPO');

    // Owner request (2026-10-26): staff send the link (4b); the buyer
    // downloads the Buyer PO, uploads it signed with their PO number, and
    // Step 4 completes by itself — no staff attach/confirm needed.
    await submitStepForm(page, 2, `/orders/${orderId}/buyer-action-link`, {}, /Generate Buyer Action Link/, '#step-4b-buyer-po-link');
    await openStage(page, 2);
    const link = await page.locator('#step-4b-buyer-po-link input[aria-label="Buyer Action Link"]').inputValue();

    const buyer = await page.context().browser().newPage();
    // Open the link's path on the server under test (APP_URL can differ locally).
    await buyer.goto(new URL(page.url()).origin + new URL(link).pathname);
    await expect(buyer.locator('h1')).toContainText('Your Order');
    const [download] = await Promise.all([
      buyer.waitForEvent('download'),
      buyer.getByRole('link', { name: /Download Purchase Order/ }).click(),
    ]);
    expect(download.suggestedFilename()).toMatch(/\.pdf$/i);
    await buyer.locator('input[name="buyers_po_ref"]').fill(`PO-SMOKE-${UNIQUE}`);
    await buyer.locator('form[action$="/buyer-po"] input[type="file"]').setInputFiles(DUMMY_FILE);
    await buyer.getByRole('button', { name: 'Upload Signed PO' }).click();
    await expect(buyer.locator('.alert')).toContainText(`(PO-SMOKE-${UNIQUE}) has been received`);
    // One step at a time: the PO is ticked off and the page waits for the PI.
    await expect(buyer.locator('.action-progress li.done')).toContainText('Purchase Order');
    await expect(buyer.locator('.action-wait')).toContainText("preparing your proforma invoice") // D-330 plain wording;
    await expect(buyer.locator('input[name="buyers_po_ref"]')).toHaveCount(0);
    await buyer.close();

    await page.reload();
    await openStage(page, 2);
    await expect(page.locator('#step-4d-buyer-po-confirm')).toContainText(`Buyer PO recorded: PO-SMOKE-${UNIQUE}`);
  });

  await test.step('Stage 3 — PI & Advance Payment: PI approved, record then clear', async () => {
    await skipPiForm(page, orderId);
    await generateDocument(page, orderId, 'PI', 'generated', { docx: true });
    await assignSelfAndApprove(page, 'PI');

    // The downloaded PI (PDF and Word) says what to pay now: the advance
    // box with the amount and due date, the balance not payable now, the
    // freight & insurance Debit Note, bank charges and cleared funds.
    for (const [kind, text] of Object.entries(await downloadedDocumentTexts(page, 'PI'))) {
      expect(text, `PI ${kind}`).toMatch(/ADVANCE PAYABLE NOW: [A-Z]{3} [\d,]+\.\d{2} \(40% of FOB value\) — due by/);
      expect(text, `PI ${kind}`).toMatch(/Balance [A-Z]{3} [\d,]+\.\d{2} — not payable now\. Payable before shipment — within 3 Calendar Days/);
      expect(text, `PI ${kind}`).toContain('Freight & insurance are paid separately against our Debit Note.');
      expect(text, `PI ${kind}`).toContain(`Bank charges: ${BANK_CHARGES}`);
      expect(text, `PI ${kind}`).toContain('only once the advance is received in our account as cleared funds.');
      if (kind === 'Word') expect(text, 'PI Word').not.toContain('3 working days');
    }

    // 5d: the client sends their payment details through the Payment
    // Action Link — payment only, never the Buyer PO.
    await submitStepForm(page, 3, `/orders/${orderId}/payment-action-link`, {}, /Generate & Email Payment Link/, '#step-5d-payment-record');
    await openStage(page, 3);
    const payLink = await page.locator('#step-5d-payment-record input[aria-label="Payment Action Link"]').inputValue();
    const client = await page.context().browser().newPage();
    await client.goto(new URL(page.url()).origin + new URL(payLink).pathname);
    await expect(client.locator('h1')).toContainText('Payment Details');
    await expect(client.locator('.action-step legend')).toContainText('Advance Payment');
    await expect(client.locator('input[name="buyers_po_ref"]')).toHaveCount(0);
    await expect(client.locator('input[name="amount"]')).toHaveValue('1800.00');
    await client.locator('input[name="transaction_ref"]').fill(`UTR-${UNIQUE}`);
    await client.locator('input[name="screenshot"]').setInputFiles(DUMMY_FILE);
    await client.getByRole('button', { name: 'Send Payment Details' }).click();
    await expect(client.locator('.alert')).toContainText('we have your payment details');
    await expect(client.locator('.action-wait')).toContainText("checking your advance payment");
    await client.close();

    await page.reload();
    await openStage(page, 3);
    const recordForm = page.locator(`form[action="/orders/${orderId}/payment/advance"]`);
    await recordForm.locator('input[name="advance_amount"]').fill('1800.00');
    // D-244 (4 Nov 2026): the INR the bank credited is entered; the rate is worked out from it.
    await recordForm.locator('input[name="advance_inr_credited"]').fill('162222.12');
    await expect(recordForm.locator('[data-remit-rate-derived]')).toHaveText('₹90.1234');
    await recordForm.locator('input[name="advance_bank_rate"]').fill('90.1234');
    await expect(recordForm.locator('[data-remit-gap]')).toBeHidden();
    await recordForm.locator('input[name="advance_bank_reference"]').fill('E2E-UTR-ADVANCE-0001');
    await expect(recordForm.locator('[data-remit-statement]')).toContainText('credited by the bank');
    await recordForm.getByRole('button', { name: 'Record Advance Remittance' }).click();
    await expect(page.locator('.alert')).toContainText('Received EUR 1,800.00; ₹1,62,222.12 credited by the bank — exchange rate worked out ₹90.1234');

    await openStage(page, 3);
    const clearForm = page.locator(`form[action="/orders/${orderId}/payment/advance/clear"]`);
    await clearForm.getByRole('button', { name: 'Mark Advance Cleared' }).click();
    await expect(page.locator('.alert')).toContainText('unlocked');
  });

  await test.step('Stage 4 — Order Confirmation: generate OC, record acknowledgement', async () => {
    await generateDocument(page, orderId, 'OC', 'generated');
    await assignSelfAndApprove(page, 'OC');

    // 6b: send the buyer their action link; 6c: record their acknowledgement.
    await submitStepForm(page, 4, `/orders/${orderId}/buyer-action-link`, {}, /(Generate|Regenerate) OC Confirmation Link/, '#step-6b-buyer-action-link');

    await openStage(page, 4);
    const ackForm = page.locator(`form[action="/orders/${orderId}/oc-acknowledgment"]`);
    await ackForm
      .locator('textarea[name="acknowledged_note"]')
      .fill('Buyer confirmed by email reply, quoted verbatim in our records.');
    await ackForm.getByRole('button', { name: /Record Buyer's (Email )?Acknowledgement/ }).click();
    await expect(page.locator('.alert')).toContainText('unlocked');
  });

  await test.step('Stage 5 — Supplier PO: add supplier, save terms, generate doc, sign', async () => {
    // Two types, so the Supplier PO form asks which applies to this order.
    await addSupplierInDirectory(page, `Smoke Test Quarry ${UNIQUE}`, ['Quarry Owner', 'Factory Owner']);
    // Step 9a picks the freight forwarder from the Logistics Partners directory.
    await addLogisticsPartner(page, `Smoke Test Forwarder ${UNIQUE}`);
    await page.goto(`/orders/${orderId}`);

    await openStage(page, 5);
    const spoForm = page.locator('form#supplier-po-form');
    const supplierValue = await spoForm
      .locator('select[name="supplier_id"] option', { hasText: `Smoke Test Quarry ${UNIQUE}` })
      .first()
      .getAttribute('value');
    await spoForm.locator('select[name="supplier_id"]').selectOption(supplierValue);
    await spoForm.locator('select[name="supplier_type"]').selectOption('Quarry Owner');
    await spoForm.locator('input[name="quantity"]').fill('100');
    await spoForm.locator('input[name="unit_price_inr"]').fill('450.00');
    await spoForm.getByRole('button', { name: 'Save Supplier PO Terms' }).click();
    await expect(page.locator('.alert')).toBeVisible();

    await generateDocument(page, orderId, 'SUPPO', 'generated');
    await assignSelfAndApprove(page, 'SUPPO');

    await openStage(page, 5);
    const ackUploadForm = page.locator(`form[action="/orders/${orderId}/supplier-po/documents"]`);
    await ackUploadForm.locator('input[type="file"]').setInputFiles(DUMMY_FILE);
    await ackUploadForm.getByRole('button', { name: 'Attach Supplier PO Acknowledgment' }).click();
    await expect(page.locator('.alert')).toBeVisible();

    await openStage(page, 5);
    const signedForm = page.locator(`form[action="/orders/${orderId}/supplier-po/signed"]`);
    await signedForm.getByRole('button', { name: /Confirm Supplier Signed/ }).click();
    await expect(page.locator('.alert')).toBeVisible();

    // Owner report (2026-10-27): confirming the supplier signed (7d) does
    // not tick Step 8 or open Group C — Step 8 is done only once production
    // status / estimated shipment is actually entered.
    await expect(page.locator('#step-group-stage-production > summary .step-card-icon.done')).toHaveCount(0);
    await expect(page.locator('#phase-shipment')).not.toHaveAttribute('open', '');
    await openStage(page, 5);
    const productionForm = page.locator(`form[action="/orders/${orderId}/production-status"]`);
    await productionForm.locator('input[name="production_status_text"]').fill('Cutting and finishing in progress');
    await Promise.all([page.waitForEvent('load'), productionForm.getByRole('button', { name: 'Update' }).click()]);
    await expect(page.locator('.alert')).toContainText('Production status updated');
    await expect(page.locator('#step-group-stage-production > summary .step-card-icon.done')).toHaveCount(1);
  });

  await test.step('Stage 6 — Freight Payment: terms, record, clear', async () => {
    await openStage(page, 6);
    const termsForm = page.locator(`form[action="/orders/${orderId}/freight-terms"]`);
    await termsForm.locator('input[name="confirmed_freight_rate"]').fill('950');
    await termsForm.locator('input[name="insurance_amount"]').fill('120');
    await termsForm.locator('select[name="freight_forwarder_partner_id"]').selectOption({ label: `Smoke Test Forwarder ${UNIQUE} (Freight Forwarder)` });
    await termsForm.getByRole('button', { name: 'Save Freight Terms' }).click();
    await expect(page.locator('.alert')).toBeVisible();

    await generateDocument(page, orderId, 'FDN', 'generated');
    await assignSelfAndApprove(page, 'FDN');

    await openStage(page, 6);
    const recordForm = page.locator(`form[action="/orders/${orderId}/payment/freight"]`);
    await recordForm.locator('input[name="freight_amount"]').fill('1070.00');
    // D-244: the bank's rate says ₹96,835.00; ₹96,335.00 arrived — more than ₹1 apart, so the form asks why.
    await recordForm.locator('input[name="freight_inr_credited"]').fill('96335.00');
    await recordForm.locator('input[name="freight_bank_rate"]').fill('90.5');
    await recordForm.locator('input[name="freight_bank_reference"]').fill('E2E-UTR-FREIGHT-0001');
    await expect(recordForm.locator('[data-remit-gap]')).toBeVisible();
    await recordForm.getByRole('button', { name: 'Record Freight Remittance' }).click();
    await expect(recordForm.locator('select[name="rate_gap_choice"]')).toHaveClass(/field-invalid/);
    await recordForm.locator('select[name="rate_gap_choice"]').selectOption('bank_charges');
    await recordForm.getByRole('button', { name: 'Record Freight Remittance' }).click();
    await expect(page.locator('.alert')).toContainText('₹500.00 the bank kept (at its rate of ₹90.5000) is recorded as an order cost "Bank Charges".');

    await openStage(page, 6);
    const clearForm = page.locator(`form[action="/orders/${orderId}/payment/freight/clear"]`);
    await clearForm.getByRole('button', { name: 'Mark Freight Cleared' }).click();
    await expect(page.locator('.alert')).toContainText('unlocked');

    // Owner decisions (2026-10-27): the CHA's bill — on this CIF order it can
    // be paid now that the buyer's Debit Note payment has cleared (9d).
    await page.goto(`/orders/${orderId}`);
    const chaPartner = await page.locator('#logistics-bills select[name="logistics_partner_id"] option', { hasText: `Smoke Test Forwarder ${UNIQUE}` }).first().getAttribute('value');
    await addAndPayBill(page, 6, '#logistics-bills', { logistics_partner_id: chaPartner, bill_for: 'cha' }, 'CHA-INV-118', '18500');
  });

  await test.step('Stage 7 — Packing & BL Instruction: supplier balance, pack, PL, ship, BLI, confirm BL', async () => {
    // 10a: the supplier's balance is paid before packing starts.
    await addAndPayBill(page, 7, '#step-10a-supplier-balance-paid', {}, 'SUP-TI-201', '45000');

    await openStage(page, 7);
    const packingForm = page.locator(`form[action="/orders/${orderId}/packing"]`);
    await packingForm.locator('input[name="actual_quantity_packed"]').fill('100');
    await packingForm.locator('input[name="crate_count"]').fill('5');
    await packingForm.locator('input[name="total_net_weight_kg"]').fill('2000');
    await packingForm.locator('input[name="total_gross_weight_kg"]').fill('2400');
    await packingForm.locator('input[name="total_cbm"]').fill('12.5');
    await packingForm.getByRole('button', { name: 'Save Packing & Crates' }).click();
    await expect(page.locator('.alert')).toBeVisible();

    await generateDocument(page, orderId, 'PL', 'generated');
    await assignSelfAndApprove(page, 'PL');

    await openStage(page, 7);
    const shippingForm = page.locator(`form[action="/orders/${orderId}/shipping"]`);
    await shippingForm.locator('input[name="shipping_line"]').fill('Smoke Test Shipping Line');
    await shippingForm.locator('input[name="vessel_name"]').fill('MV Smoke Tester');
    await shippingForm.locator('input[name="voyage_number"]').fill('ST-2026-01');
    await shippingForm.locator('input[name="container_count"]').fill('1');
    await shippingForm.locator('input[name="container_no"]').fill('SMKU1234567');
    await shippingForm.getByRole('button', { name: 'Save Shipping Details' }).click();
    await expect(page.locator('.alert')).toBeVisible();

    await generateDocument(page, orderId, 'BLI', 'generated');
    await assignSelfAndApprove(page, 'BLI');

    // Gap list G-3: this order has no pre-shipment inspection — the checklist says so before the BL.
    await page.goto(`/orders/${orderId}`);
    await resolveComplianceChecklistIfNeeded(page, orderId);

    // Gap list G-1 (owner, 1 Nov 2026): a "before shipment" balance is recorded and cleared
    // before the Bill of Lading — against the PI, no Commercial Invoice yet.
    await page.goto(`/orders/${orderId}?open=balance-record#step-balance-record`);
    const earlyRecord = page.locator(`form[action="/orders/${orderId}/payment/balance"]`);
    // D-244: "INR not known yet" brings back the typed rate.
    await earlyRecord.locator('input[name="balance_inr_unknown"]').check();
    await earlyRecord.locator('input[name="balance_exchange_rate"]').fill('91');
    await earlyRecord.locator('input[name="balance_bank_reference"]').fill('E2E-UTR-BALANCE-0001');
    await Promise.all([page.waitForEvent('load'), earlyRecord.getByRole('button', { name: 'Record Balance Remittance' }).click()]);
    await expect(page.locator('.alert')).toBeVisible();
    await page.goto(`/orders/${orderId}?open=balance-clear#step-balance-clear`);
    await Promise.all([page.waitForEvent('load'), page.locator(`form[action="/orders/${orderId}/payment/balance/clear"]`).getByRole('button', { name: 'Mark Balance Cleared (before shipment)' }).click()]);
    await expect(page.locator('.alert')).toContainText('Balance payment cleared before shipment');

    await openStage(page, 7);
    const blForm = page.locator(`form[action="/orders/${orderId}/bl-issued"]`);
    await blForm.locator('input[name="bl_number"]').fill(`SMOKE-BL-${UNIQUE}`);
    // D-441 (2 Dec 2026): the destination as on the Bill of Lading (a different country is only a warning).
    await blForm.locator('select[name="bl_discharge_country"]').selectOption('Netherlands');
    await blForm.locator('input[name="bl_discharge_port"]').fill('Rotterdam');
    await blForm.locator('select[name="bl_consignee_country"]').selectOption('Netherlands');
    await blForm.getByRole('button', { name: /Confirm BL Issued/ }).click();
    await expect(page.locator('.alert')).toContainText('unlocked');
  });

  await test.step('Stage 8 — Commercial Invoice: generate CI, complete Step 11 (balance cleared before shipment)', async () => {
    await generateDocument(page, orderId, 'CI', 'generated', { docx: true });
    await assignSelfAndApprove(page, 'CI');

    // The downloaded CI (PDF and Word): the same bank-charges sentence as
    // the PI, and the balance on the order's own (before-shipment) terms.
    for (const [kind, text] of Object.entries(await downloadedDocumentTexts(page, 'CI'))) {
      // The label and the sentence sit in two table cells, which a PDF's
      // text can list apart — check both are there.
      expect(text, `CI ${kind}`).toContain('Bank Charges');
      expect(text, `CI ${kind}`).toContain(BANK_CHARGES);
      expect(text, `CI ${kind}`).toContain('Payable before shipment — within 3 Calendar Days of receiving Shipment Readiness Confirmation');
      if (kind === 'Word') expect(text, 'CI Word').not.toContain('days of BL date');
    }

    // 11b: the scanned BL copy goes to the buyer before the balance comes in.
    await submitStepForm(page, 8, `/orders/${orderId}/scanned-bl-sent`, {}, /Mark Scanned BL Copy Sent/);

    // Gap list G-1: the balance was cleared before shipment — Step 11 completes now the CI is approved.
    await page.goto(`/orders/${orderId}?open=balance-clear#step-balance-clear`);
    const completeForm = page.locator(`form[action="/orders/${orderId}/payment/balance/clear"]`);
    await Promise.all([page.waitForEvent('load'), completeForm.getByRole('button', { name: 'Complete Step 11 (unlocks Stage 9)' }).click()]);
    await expect(page.locator('.alert')).toContainText('unlocked');
  });

  await test.step('Stage 9 — Document Despatch & Closure: COO Prep approved, then close', async () => {
    await generateDocument(page, orderId, 'COOPREP', 'generated');
    await assignSelfAndApprove(page, 'COOPREP');

    // 13b–13e: original BLs received, endorsement details saved, printed, originals endorsed.
    await submitStepForm(page, 9, `/orders/${orderId}/bl-originals-received`, {}, /Record Original BLs Received/);
    await submitStepForm(page, 9, `/orders/${orderId}/bl-endorsement`, { bl_number: `SMOKE-BL-${UNIQUE}` }, /Save BL Endorsement Details/);
    await submitStepForm(page, 9, `/orders/${orderId}/bl-endorsement/generate`, {}, /Generate \/ Print BL Endorsement/);
    await submitStepForm(page, 9, `/orders/${orderId}/bl-endorsed`, {}, /Mark Original BLs Endorsed/);

    await openStage(page, 9);
    const closeForm = page.locator(`form[action="/orders/${orderId}/close"]`);
    await closeForm.locator('input[name="courier_tracking_number"]').fill(`SMOKE-COURIER-${UNIQUE}`);
    await closeForm.getByRole('button', { name: /Close Order/ }).click();
    // External QA report TI-10: closeOrder() is now phase 1 of the
    // two-phase closure (Phase 1d) — it moves the order to
    // 'shipped_docs_sent', not 'complete' directly, so the flash is no
    // longer "Order closed".
    await expect(page.locator('.alert')).toContainText('Documents sent to buyer');
  });

  await test.step('Mark Fully Settled — phase 2 of closure, the real completion', async () => {
    await resolveComplianceChecklistIfNeeded(page, orderId);
    await resolveExportBenefitSchemes(page, orderId);

    // Owner decision (2026-10-26): Step 12 is guided — 12a costs marked
    // complete, 12b answered above, then 12c completes Step 12. Benefits
    // are recorded at Step 13g (owner decision 2026-10-27).
    await page.goto(`/orders/${orderId}#financials-12a`);
    await openCardAndAncestors(page, '#financials-12a');
    await page.locator('#financials-12a').getByRole('button', { name: /Costs are complete/ }).click();
    await expect(page.locator('.alert')).toContainText('Costs marked complete');
    await openCardAndAncestors(page, '#financials-12c');
    await page.locator('#financials-12c').getByRole('button', { name: 'Mark Step 12 complete', exact: true }).click();
    await expect(page.locator('.alert')).toContainText('Step 12 complete');

    // 13g: no scheme is eligible on this order, so nothing is left to claim.
    await expect(page.locator('#step-13g-benefits > summary')).toContainText('all received or skipped');

    await openStage(page, 9);
    const settleForm = page.locator(`form[action="/orders/${orderId}/mark-fully-settled"]`);
    await settleForm.getByRole('button', { name: 'Mark Fully Settled' }).click();
    await expect(page.locator('.alert', { hasText: 'Order fully settled and closed' })).toBeVisible();
    // Owner decision (2026-10-28): the final CAFIN is generated automatically at settlement.
    await expect(page.locator('.alert', { hasText: 'Final internal financial annexure generated automatically' })).toBeVisible();
  });

  await test.step('Order is genuinely complete — all 9 stages resolved', async () => {
    await expect(page.locator('.badge-complete')).toHaveText('complete');
    await expect(page.locator('body')).toContainText('Complete — all 9 stages resolved');
  });
});
