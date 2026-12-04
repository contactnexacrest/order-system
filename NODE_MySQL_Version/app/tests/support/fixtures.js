'use strict';

const bcrypt = require('bcrypt');
const db = require('../../src/config/db');
const orderAssigneeRepository = require('../../src/repositories/orderAssigneeRepository');
const orderComplianceTaskRepository = require('../../src/repositories/orderComplianceTaskRepository');
const orderExportBenefitSchemeRepository = require('../../src/repositories/orderExportBenefitSchemeRepository');
const orderStageRepository = require('../../src/repositories/orderStageRepository');

/** Minimal valid client row, returns its id. */
async function createTestClient(email = null) {
  const num = `TEST-${Math.random().toString(16).slice(2, 10)}`;
  const result = await db.execute(
    'INSERT INTO clients (client_unique_number, company_legal_name, billing_address, email, created_by) VALUES (:num, :name, :addr, :email, NULL)',
    { num, name: 'Jest Test Buyer Ltd', addr: '1 Test Street, Test City', email: email || `jest-client-${Math.random().toString(16).slice(2, 10)}@nexacrest.test` }
  );
  return result.insertId;
}

/**
 * Minimal valid order + its 9 order_stages rows (via the real
 * orderStageRepository.initializeForOrder(), not hand-crafted), in the
 * exact state a genuine new order is in: Stage 1 in_progress, Stages 2-9
 * locked.
 *
 * 90-item backlog "standalone order": the incoterm_code/currency_code/
 * preset_name/advance_pct/etc. columns below mirror exactly what
 * orderRepository.js's own insertOrderRow()/resolveSnapshot() does in
 * production, so a test-created order behaves identically to a real
 * one — snapshotted once here, never re-joined.
 */
async function createTestOrder(clientId, incotermCode = 'FOB', presetName = 'Standard — New Buyer', currencyCode = 'USD', portOfLoadingId = null, portOfDischargeId = null, assignedTo = null) {
  const assigneeIds = assignedTo === null ? [] : Array.isArray(assignedTo) ? assignedTo : [assignedTo];
  const incoterm = await db.queryOne('SELECT id, code FROM incoterms WHERE code = :code', { code: incotermCode });
  const currency = await db.queryOne('SELECT id, code FROM currencies WHERE code = :code', { code: currencyCode });
  const preset = await db.queryOne(
    `SELECT id, preset_name, advance_pct, advance_trigger_text, payment_method, balance_pct, balance_trigger_option,
            balance_days, balance_trigger_wording, show_bl_instructions
     FROM payment_presets WHERE preset_name = :preset_name`,
    { preset_name: presetName }
  );

  let portOfLoadingName = null;
  let portOfLoadingCity = null;
  if (portOfLoadingId) {
    const port = await db.queryOne('SELECT name, city FROM ports WHERE id = :id', { id: portOfLoadingId });
    portOfLoadingName = port ? port.name : null;
    portOfLoadingCity = port ? port.city : null;
  }
  let portOfDischargeName = null;
  let portOfDischargeCity = null;
  if (portOfDischargeId) {
    const port = await db.queryOne('SELECT name, city FROM ports WHERE id = :id', { id: portOfDischargeId });
    portOfDischargeName = port ? port.name : null;
    portOfDischargeCity = port ? port.city : null;
  }

  // 90-item backlog "standalone order" follow-on: mirrors
  // orderRepository.js's own resolveClientSnapshot().
  const client = (await db.queryOne(
    `SELECT company_legal_name, billing_address, billing_address_line1, billing_address_line2,
            billing_city, billing_postcode, billing_country, vat_eori_tax_no, contact_person,
            email, phone, country_of_destination,
            consignee_same_as_buyer, consignee_name, consignee_address, consignee_address_line1,
            consignee_address_line2, consignee_city, consignee_postcode, consignee_country,
            consignee_vat_eori_tax_no, consignee_contact_person, consignee_phone, consignee_email,
            notify_party_same_as_consignee, notify_party, notify_party_address_line1,
            notify_party_address_line2, notify_party_city, notify_party_postcode, notify_party_country,
            notify_party_contact_person, notify_party_phone, notify_party_email
     FROM clients WHERE id = :id`,
    { id: clientId }
  )) || {};

  const ref = `JEST-TEST-${Math.random().toString(16).slice(2, 10)}`;
  // Each order of a client gets its own sequence number (uq_client_sequence), so a test can give one client several orders.
  const sequenceNo = Number((await db.queryOne('SELECT COALESCE(MAX(sequence_no), 0) + 1 AS n FROM orders WHERE client_id = :id', { id: clientId })).n);
  const inquiryRef = `JEST-${Math.random().toString(16).slice(2, 8)}`;
  const result = await db.execute(
    `INSERT INTO orders
        (order_reference, client_id, sequence_no, buyer_inquiry_ref, payment_preset_id, incoterm_id,
         currency_id, coo_type, buyers_po_ref, quotation_date, quotation_valid_until, status,
         port_of_loading_id, port_of_discharge_id,
         incoterm_code, currency_code, preset_name, advance_pct, advance_trigger_text, payment_method,
         balance_pct, balance_trigger_option, balance_days, balance_trigger_wording, show_bl_instructions,
         port_of_loading_name, port_of_loading_city, port_of_discharge_name, port_of_discharge_city,
         company_legal_name, billing_address, billing_address_line1, billing_address_line2,
         billing_city, billing_postcode, billing_country, vat_eori_tax_no, contact_person,
         client_email, client_phone, country_of_destination,
         consignee_same_as_buyer, consignee_name, consignee_address, consignee_address_line1,
         consignee_address_line2, consignee_city, consignee_postcode, consignee_country,
         consignee_vat_eori_tax_no, consignee_contact_person, consignee_phone, consignee_email,
         notify_party_same_as_consignee, notify_party, notify_party_address_line1,
         notify_party_address_line2, notify_party_city, notify_party_postcode, notify_party_country,
         notify_party_contact_person, notify_party_phone, notify_party_email)
     VALUES
        (:ref, :client_id, :sequence_no, :inquiry_ref, :preset_id, :incoterm_id, :currency_id, 'TBC', 'NIL',
         CURDATE(), DATE_ADD(CURDATE(), INTERVAL 30 DAY), 'active',
         :port_of_loading_id, :port_of_discharge_id,
         :incoterm_code, :currency_code, :preset_name, :advance_pct, :advance_trigger_text, :payment_method,
         :balance_pct, :balance_trigger_option, :balance_days, :balance_trigger_wording, :show_bl_instructions,
         :port_of_loading_name, :port_of_loading_city, :port_of_discharge_name, :port_of_discharge_city,
         :company_legal_name, :billing_address, :billing_address_line1, :billing_address_line2,
         :billing_city, :billing_postcode, :billing_country, :vat_eori_tax_no, :contact_person,
         :client_email, :client_phone, :country_of_destination,
         :consignee_same_as_buyer, :consignee_name, :consignee_address, :consignee_address_line1,
         :consignee_address_line2, :consignee_city, :consignee_postcode, :consignee_country,
         :consignee_vat_eori_tax_no, :consignee_contact_person, :consignee_phone, :consignee_email,
         :notify_party_same_as_consignee, :notify_party, :notify_party_address_line1,
         :notify_party_address_line2, :notify_party_city, :notify_party_postcode, :notify_party_country,
         :notify_party_contact_person, :notify_party_phone, :notify_party_email)`,
    {
      ref, client_id: clientId, sequence_no: sequenceNo, inquiry_ref: inquiryRef,
      preset_id: preset.id, incoterm_id: incoterm.id, currency_id: currency.id,
      port_of_loading_id: portOfLoadingId, port_of_discharge_id: portOfDischargeId,
      incoterm_code: incoterm.code,
      currency_code: currency.code,
      preset_name: preset.preset_name,
      advance_pct: preset.advance_pct,
      advance_trigger_text: preset.advance_trigger_text,
      payment_method: preset.payment_method,
      balance_pct: preset.balance_pct,
      balance_trigger_option: preset.balance_trigger_option,
      balance_days: preset.balance_days,
      balance_trigger_wording: preset.balance_trigger_wording,
      show_bl_instructions: preset.show_bl_instructions,
      port_of_loading_name: portOfLoadingName,
      port_of_loading_city: portOfLoadingCity,
      port_of_discharge_name: portOfDischargeName,
      port_of_discharge_city: portOfDischargeCity,
      company_legal_name: client.company_legal_name ?? null,
      billing_address: client.billing_address ?? null,
      billing_address_line1: client.billing_address_line1 ?? null,
      billing_address_line2: client.billing_address_line2 ?? null,
      billing_city: client.billing_city ?? null,
      billing_postcode: client.billing_postcode ?? null,
      billing_country: client.billing_country ?? null,
      vat_eori_tax_no: client.vat_eori_tax_no ?? null,
      contact_person: client.contact_person ?? null,
      client_email: client.email ?? null,
      client_phone: client.phone ?? null,
      country_of_destination: client.country_of_destination ?? null,
      consignee_same_as_buyer: client.consignee_same_as_buyer ?? 1,
      consignee_name: client.consignee_name ?? null,
      consignee_address: client.consignee_address ?? null,
      consignee_address_line1: client.consignee_address_line1 ?? null,
      consignee_address_line2: client.consignee_address_line2 ?? null,
      consignee_city: client.consignee_city ?? null,
      consignee_postcode: client.consignee_postcode ?? null,
      consignee_country: client.consignee_country ?? null,
      consignee_vat_eori_tax_no: client.consignee_vat_eori_tax_no ?? null,
      consignee_contact_person: client.consignee_contact_person ?? null,
      consignee_phone: client.consignee_phone ?? null,
      consignee_email: client.consignee_email ?? null,
      notify_party_same_as_consignee: client.notify_party_same_as_consignee ?? 1,
      notify_party: client.notify_party ?? null,
      notify_party_address_line1: client.notify_party_address_line1 ?? null,
      notify_party_address_line2: client.notify_party_address_line2 ?? null,
      notify_party_city: client.notify_party_city ?? null,
      notify_party_postcode: client.notify_party_postcode ?? null,
      notify_party_country: client.notify_party_country ?? null,
      notify_party_contact_person: client.notify_party_contact_person ?? null,
      notify_party_phone: client.notify_party_phone ?? null,
      notify_party_email: client.notify_party_email ?? null,
    }
  );
  const orderId = result.insertId;
  // Owner decision D-339: the tests written before it pin the classic product table (as every
  // order that existed before migration 2026-11-12g); a test of the detailed table sets 'detailed'.
  await db.execute("UPDATE orders SET line_table_layout = 'classic' WHERE id = :id", { id: orderId });
  await orderStageRepository.initializeForOrder(orderId);
  await orderComplianceTaskRepository.initializeForOrder(orderId);
  await orderExportBenefitSchemeRepository.initializeForOrder(orderId);
  for (const assigneeId of assigneeIds) {
    await orderAssigneeRepository.add(orderId, assigneeId, assigneeId);
  }
  return orderId;
}

/** A real client_logins row with a known plaintext password, force_password_change off so login lands cleanly. */
async function createTestClientLogin(clientId, password) {
  const hash = await bcrypt.hash(password, 10);
  await db.execute(
    'INSERT INTO client_logins (client_id, password_hash, is_active, force_password_change) VALUES (:client_id, :hash, 1, 0)',
    { client_id: clientId, hash }
  );
}

/** A minimal real file_store row, returns its id. */
async function createTestFile(orderId, clientId) {
  const result = await db.execute(
    `INSERT INTO file_store (client_id, order_id, file_origin, server_path, uuid_filename, original_filename, file_size_bytes, mime_type)
     VALUES (:client_id, :order_id, 'RECEIVED', :path, :uuid, 'test-file.pdf', 1024, 'application/pdf')`,
    {
      client_id: clientId,
      order_id: orderId,
      path: `/tmp/jest-test-file-${Math.random().toString(16).slice(2, 10)}.pdf`,
      uuid: `${Math.random().toString(16).slice(2)}.pdf`,
    }
  );
  return result.insertId;
}

// A stage gate only passes once its document is complete (approved, or sent
// to the buyer while mail sending is on) — tests driving a gate create one.
// 'sent' is complete whichever way mail_sending_enabled is set, which
// matters because suites share one test DB and some flip that setting.
async function createTestDocument(orderId, typeCode, status = 'sent') {
  const type = await db.queryOne('SELECT id FROM document_types WHERE code = :code', { code: typeCode });
  const result = await db.execute(
    `INSERT INTO documents (order_id, document_type_id, document_reference, status)
     VALUES (:order_id, :type_id, :ref, :status)`,
    { order_id: orderId, type_id: type.id, ref: `JEST-DOC-${Math.random().toString(16).slice(2, 10)}`, status }
  );
  return result.insertId;
}

/**
 * Owner decision D-245 P2: for a test file about something else that types goods lines by hand
 * on a USD order — switches "Goods lines must be picked from Products" off for this file
 * (tests/support/pricingRuleReset.js switches it back on for the next file).
 */
async function allowHandTypedGoodsLines() {
  await db.execute("UPDATE pricing_settings SET setting_value = '0' WHERE setting_key = 'require_product_pick'");
}

/**
 * Owner decision D-252 (4 Nov 2026): commission is paid only once the associate's KYC
 * is complete. Tests about something else mark every required document accepted.
 */
async function completeAssociateKyc(associateId) {
  const a = await require('../../src/repositories/associateRepository').find(Number(associateId));
  for (const item of require('../../src/services/associateKyc').requiredItems(a)) {
    if (item.kinds.length === 0) { // D-417: the live video KYC is recorded by staff, not a document
      await db.execute("UPDATE associates SET video_kyc_at = NOW(), video_kyc_note = 'TEST video seen' WHERE id = :a", { a: Number(associateId) });
      continue;
    }
    const fileId = await createTestFile(null, null);
    await db.execute("INSERT INTO associate_documents (associate_id, kind, file_id, uploaded_by_associate, status) VALUES (:a, :k, :f, 1, 'accepted')",
      { a: Number(associateId), k: item.kinds[0], f: fileId });
  }
  // D-459: the signed agreement is no longer a KYC item, but payouts (and Active) still need it.
  await db.execute("INSERT INTO associate_documents (associate_id, kind, file_id, uploaded_by_associate, status) VALUES (:a, 'agreement', :f, 1, 'accepted')",
    { a: Number(associateId), f: await createTestFile(null, null) });
  // D-462: bank proof is no longer a KYC item, but payouts still need it.
  await db.execute("INSERT INTO associate_documents (associate_id, kind, file_id, uploaded_by_associate, status) VALUES (:a, 'bank_proof', :f, 1, 'accepted')",
    { a: Number(associateId), f: await createTestFile(null, null) });
}

/**
 * QA final run (parity with DbTestCase::clearDivisionTradeData): the new-division tests leave their
 * records in the shared test database, which made list/board tests that expect "none" depend on run
 * order. Called once after each such test file.
 */
async function clearDivisionTradeData() {
  const db = require('../../src/config/db');
  for (const table of ['merchant_alerts_sent', 'merchant_deal_documents', 'merchant_payments', 'merchant_deal_lines', 'merchant_deals',
    'stock_movements', 'stock_balances', 'import_payments', 'import_shipment_lines', 'import_shipments',
    'domestic_payments', 'domestic_documents', 'domestic_order_lines', 'domestic_orders']) {
    await db.pool.query(`DELETE FROM ${table}`);
  }
  await db.pool.query("UPDATE orders SET status = 'cancelled', division_id = 1 WHERE division_id <> 1");
  await db.pool.query("UPDATE divisions SET status = 'planned' WHERE id <> 1");
}

/**
 * Runs fn with buyer document e-mails held (Testing mode on), then puts back the value found.
 * "Approved but never e-mailed" counts as issued only while those e-mails are held. Before D-280
 * that was the seed default (mail sending off); now Testing mode is off when installed, so a test
 * written for the held case switches it on itself (PHP twin: DbTestCase::withDocumentMailsHeld).
 */
async function withDocumentMailsHeld(fn) {
  const companySettingsRepository = require('../../src/repositories/companySettingsRepository');
  const before = await companySettingsRepository.get('email_testing_mode');
  await companySettingsRepository.set('email_testing_mode', '1', null);
  try {
    return await fn();
  } finally {
    await companySettingsRepository.set('email_testing_mode', String(before ?? '0'), null);
  }
}

/**
 * QA 13 Nov 2026 (stale-test fixes): the D-245 worked examples (cost 1,000.00 / minimum 1,250.00 /
 * staff floor 1,287.50 / quote 1,326.13 from a ₹80,000 supplier price) were worked out with margin
 * 20 % and other costs 2.5 %; D-347 made the installed values 15 % / 5.5 %. A test that relies on
 * those figures pins EVERY pricing setting it depends on, so its result never depends on what an
 * earlier test left behind. PHP twin: tests/Support/PricingFixtures.php.
 */
async function pinWorkedExamplePricing(overrides = {}) {
  const { DEFAULTS } = require('../../src/services/pricingService');
  const values = { ...DEFAULTS, margin_pct: '20.00', other_cost_pct: '2.50', ...overrides };
  for (const [k, v] of Object.entries(values)) {
    await db.execute('UPDATE pricing_settings SET setting_value = :v WHERE setting_key = :k', { k, v });
  }
  // The worked examples price without the team-incentive allowance; the seed has the program on
  // since D-347, so pin it off here too (otherwise the result depends on which test ran before).
  await db.execute("UPDATE incentive_settings SET setting_value = '0' WHERE setting_key = 'program_enabled'");
}

/** Every pricing setting back at the code fallbacks (the installed values, D-347). PHP twin: PricingFixtures::resetPricingSettings(). */
async function resetPricingSettings() {
  const { DEFAULTS } = require('../../src/services/pricingService');
  for (const [k, v] of Object.entries(DEFAULTS)) {
    await db.execute('UPDATE pricing_settings SET setting_value = :v WHERE setting_key = :k', { k, v });
  }
  await db.execute("UPDATE incentive_settings SET setting_value = '1' WHERE setting_key = 'program_enabled'"); // seed value (D-347)
}

/**
 * D-361: only a CONFIGURED product with an active supplier offer is quotable (offered on orders).
 * Fixes the product's base price at the supplier price "used for pricing" (so every figure stays
 * the same) and keeps it Active (with activate false the Active flag is left as it is).
 * PHP twin: PricingFixtures::configureProductForQuoting().
 */
async function configureProductForQuoting(productId, userId, activate = true) {
  const productRepository = require('../../src/repositories/productRepository');
  const supplierOffers = require('../../src/services/supplierOffers');
  const product = await productRepository.find(Number(productId));
  const base = await supplierOffers.configuredBase(product);
  if (base.inr === null) throw new Error(`Product ${productId} has no usable supplier price to configure from.`);
  await supplierOffers.setConfiguredBase(Number(productId), base.inr, base.mm, String(base.unit), userId);
  if (activate) await productRepository.setActive(Number(productId), true, userId);
}

/**
 * D-348: a goods line picked from Products must have its "Thickness" / "Size / format" chosen.
 * The spec_json an order-line form posts with every offered specification on its base option
 * (or its first option), so the price is the product's base price. PHP twin: PricingFixtures::baseSpecJson().
 */
async function baseSpecJson(productId) {
  const productRepository = require('../../src/repositories/productRepository');
  const productSpecs = require('../../src/services/productSpecs');
  const selection = {};
  for (const s of await productSpecs.offered(await productRepository.find(Number(productId)))) {
    const base = s.options.find((o) => o.is_base) || s.options[0];
    selection[String(s.id)] = Number(base.id);
  }
  return JSON.stringify(selection);
}

/**
 * D-385 (18 Nov 2026): a goods line picked from Products on a USD order has a "Sold as" — the
 * seeded specification of that name and the HS code it sets, as the line form posts them.
 * Spread it last ({ ...post, ...await soldAs() }) so its HS code wins over a typed one.
 * PHP twin: PricingFixtures::soldAs().
 */
async function soldAs(name = 'Gangsaw slab') {
  const row = await require('../../src/config/db').queryOne('SELECT id, hs_code FROM hs_specifications WHERE name = :n', { n: name });
  if (!row) throw new Error(`No seeded specification "${name}".`);
  return { hs_spec_id: String(row.id), hs_code: String(row.hs_code) };
}

module.exports = { createTestClient, createTestOrder, createTestClientLogin, createTestFile, createTestDocument, allowHandTypedGoodsLines, completeAssociateKyc, clearDivisionTradeData, withDocumentMailsHeld,
  pinWorkedExamplePricing, resetPricingSettings, configureProductForQuoting, baseSpecJson, soldAs };
