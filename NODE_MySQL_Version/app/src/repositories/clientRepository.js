'use strict';

const db = require('../config/db');
const companySettingsRepository = require('./companySettingsRepository');

/** Also carries order_count — the card-grid list view (clients/index.njk) shows it per client. */
async function all() {
  return db.query(
    // App audit 5 Dec 2026 (mockup a04): the list's "Open orders" and "Last order" columns.
    `SELECT c.*, (SELECT COUNT(*) FROM orders o WHERE o.client_id = c.id AND o.is_archived = 0${require('../services/divisionService').sql('o.division_id')}) AS order_count,
            (SELECT COUNT(*) FROM orders o WHERE o.client_id = c.id AND o.is_archived = 0 AND o.status = 'active'${require('../services/divisionService').sql('o.division_id')}) AS open_order_count,
            (SELECT MAX(o.created_at) FROM orders o WHERE o.client_id = c.id AND o.is_archived = 0${require('../services/divisionService').sql('o.division_id')}) AS last_order_at
     FROM clients c WHERE c.is_active = 1${require('../services/divisionService').clientSql('c')} ORDER BY c.company_legal_name`
  );
}

async function find(id) {
  return db.queryOne('SELECT * FROM clients WHERE id = :id', { id });
}

/**
 * QA Round 5, R5-02 (owner decision 2026-10-28): every client has its own
 * email — the client portal logs in by email, so two clients sharing one
 * would make that login ambiguous. Case- and space-insensitive.
 *
 * @returns {Promise<object|null>} the other client already using this email, or null
 */
async function findOtherWithEmail(email, exceptClientId = null) {
  const trimmed = String(email ?? '').trim();
  if (trimmed === '') return null;
  return db.queryOne(
    `SELECT id, company_legal_name, client_unique_number FROM clients
     WHERE LOWER(TRIM(email)) = LOWER(:email) AND id <> :except_id ORDER BY id LIMIT 1`,
    { email: trimmed, except_id: exceptClientId ?? 0 }
  );
}

/** The message shown when findOtherWithEmail() finds a client. */
function duplicateEmailMessage(email, other) {
  return `Another client already uses the email "${email}" — ${other.company_legal_name} (Buyer Inquiry Ref ${other.client_unique_number}). `
    + 'Each client needs its own email, because the client portal logs in by email.';
}

/** CA / Accounting module (Phase 3) — caches the Zoho Books contact_id created for this client on first sync. */
async function setZohoContactId(id, zohoContactId) {
  await db.execute('UPDATE clients SET zoho_contact_id = :zoho_contact_id WHERE id = :id', { zoho_contact_id: zohoContactId, id });
}

/** 90-item backlog Phase 6: records that clientId was created as a "Duplicate" of sourceClientId — see clientsController.duplicateStore(). */
async function markDuplicateOf(clientId, sourceClientId) {
  await db.execute('UPDATE clients SET duplicate_of_client_id = :source WHERE id = :id', { source: sourceClientId, id: clientId });
}

/** @returns {Promise<Array>} every client created as a "Duplicate" of this one, newest first. */
async function findDuplicatesOf(clientId) {
  return db.query('SELECT * FROM clients WHERE duplicate_of_client_id = :id ORDER BY created_at DESC', { id: clientId });
}

async function allInactive() {
  return db.query(`SELECT * FROM clients c WHERE is_active = 0${require('../services/divisionService').clientSql('c')} ORDER BY company_legal_name`);
}

async function create(data, createdBy, clientUniqueNumber) {
  const consigneeSameAsBuyer = data.consignee_same_as_buyer ?? 1;
  const result = await db.execute(
    `INSERT INTO clients
        (client_unique_number, company_legal_name, billing_address,
         billing_address_line1, billing_address_line2, billing_city, billing_postcode, billing_country,
         consignee_name, consignee_address, consignee_same_as_buyer,
         consignee_address_line1, consignee_address_line2, consignee_city, consignee_postcode,
         consignee_country, consignee_vat_eori_tax_no, consignee_contact_person, consignee_phone, consignee_email,
         vat_eori_tax_no, contact_person, email, phone, country_of_destination, coo_type,
         notify_party, notify_party_same_as_consignee,
         notify_party_address_line1, notify_party_address_line2, notify_party_city, notify_party_postcode,
         notify_party_country, notify_party_contact_person, notify_party_phone, notify_party_email,
         created_by)
     VALUES
        (:client_unique_number, :company_legal_name, :billing_address,
         :billing_address_line1, :billing_address_line2, :billing_city, :billing_postcode, :billing_country,
         :consignee_name, :consignee_address, :consignee_same_as_buyer,
         :consignee_address_line1, :consignee_address_line2, :consignee_city, :consignee_postcode,
         :consignee_country, :consignee_vat_eori_tax_no, :consignee_contact_person, :consignee_phone, :consignee_email,
         :vat_eori_tax_no, :contact_person, :email, :phone, :country_of_destination, :coo_type,
         :notify_party, :notify_party_same_as_consignee,
         :notify_party_address_line1, :notify_party_address_line2, :notify_party_city, :notify_party_postcode,
         :notify_party_country, :notify_party_contact_person, :notify_party_phone, :notify_party_email,
         :created_by)`,
    {
      client_unique_number: clientUniqueNumber,
      company_legal_name: data.company_legal_name,
      billing_address: data.billing_address,
      billing_address_line1: data.billing_address_line1 ?? null,
      billing_address_line2: data.billing_address_line2 ?? null,
      billing_city: data.billing_city ?? null,
      billing_postcode: data.billing_postcode ?? null,
      billing_country: data.billing_country ?? null,
      consignee_name: data.consignee_name || (parseInt(consigneeSameAsBuyer, 10) === 1 ? null : 'SAME'),
      consignee_address: data.consignee_address ?? null,
      consignee_same_as_buyer: parseInt(consigneeSameAsBuyer, 10),
      consignee_address_line1: data.consignee_address_line1 ?? null,
      consignee_address_line2: data.consignee_address_line2 ?? null,
      consignee_city: data.consignee_city ?? null,
      consignee_postcode: data.consignee_postcode ?? null,
      consignee_country: data.consignee_country ?? null,
      consignee_vat_eori_tax_no: data.consignee_vat_eori_tax_no ?? null,
      consignee_contact_person: data.consignee_contact_person ?? null,
      consignee_phone: data.consignee_phone ?? null,
      consignee_email: data.consignee_email ?? null,
      vat_eori_tax_no: data.vat_eori_tax_no ?? null,
      contact_person: data.contact_person ?? null,
      email: String(data.email ?? '').trim() || null, // QA Round 6, R6-N16: blank = no email (clients.email is unique)
      phone: data.phone ?? null,
      country_of_destination: data.country_of_destination ?? null,
      coo_type: data.coo_type ?? 'To Be Confirmed',
      notify_party: data.notify_party ?? null,
      notify_party_same_as_consignee: parseInt(data.notify_party_same_as_consignee ?? 1, 10),
      notify_party_address_line1: data.notify_party_address_line1 ?? null,
      notify_party_address_line2: data.notify_party_address_line2 ?? null,
      notify_party_city: data.notify_party_city ?? null,
      notify_party_postcode: data.notify_party_postcode ?? null,
      notify_party_country: data.notify_party_country ?? null,
      notify_party_contact_person: data.notify_party_contact_person ?? null,
      notify_party_phone: data.notify_party_phone ?? null,
      notify_party_email: data.notify_party_email ?? null,
      created_by: createdBy,
    }
  );
  // D-257: one shared client record; it buys from the division that created it.
  const divisionService = require('../services/divisionService');
  await divisionService.linkClient(result.insertId, await divisionService.forNewRecord());
  return result.insertId;
}

async function update(id, data) {
  await db.execute(
    `UPDATE clients SET
        company_legal_name = :company_legal_name,
        billing_address = :billing_address,
        billing_address_line1 = :billing_address_line1,
        billing_address_line2 = :billing_address_line2,
        billing_city = :billing_city,
        billing_postcode = :billing_postcode,
        billing_country = :billing_country,
        consignee_name = :consignee_name,
        consignee_address = :consignee_address,
        consignee_same_as_buyer = :consignee_same_as_buyer,
        consignee_address_line1 = :consignee_address_line1,
        consignee_address_line2 = :consignee_address_line2,
        consignee_city = :consignee_city,
        consignee_postcode = :consignee_postcode,
        consignee_country = :consignee_country,
        consignee_vat_eori_tax_no = :consignee_vat_eori_tax_no,
        consignee_contact_person = :consignee_contact_person,
        consignee_phone = :consignee_phone,
        consignee_email = :consignee_email,
        vat_eori_tax_no = :vat_eori_tax_no,
        contact_person = :contact_person,
        email = :email,
        phone = :phone,
        country_of_destination = :country_of_destination,
        coo_type = :coo_type,
        notify_party = :notify_party,
        notify_party_same_as_consignee = :notify_party_same_as_consignee,
        notify_party_address_line1 = :notify_party_address_line1,
        notify_party_address_line2 = :notify_party_address_line2,
        notify_party_city = :notify_party_city,
        notify_party_postcode = :notify_party_postcode,
        notify_party_country = :notify_party_country,
        notify_party_contact_person = :notify_party_contact_person,
        notify_party_phone = :notify_party_phone,
        notify_party_email = :notify_party_email
     WHERE id = :id`,
    {
      company_legal_name: data.company_legal_name,
      billing_address: data.billing_address,
      billing_address_line1: data.billing_address_line1 ?? null,
      billing_address_line2: data.billing_address_line2 ?? null,
      billing_city: data.billing_city ?? null,
      billing_postcode: data.billing_postcode ?? null,
      billing_country: data.billing_country ?? null,
      consignee_name: data.consignee_name || null,
      consignee_address: data.consignee_address ?? null,
      consignee_same_as_buyer: parseInt(data.consignee_same_as_buyer ?? 1, 10),
      consignee_address_line1: data.consignee_address_line1 ?? null,
      consignee_address_line2: data.consignee_address_line2 ?? null,
      consignee_city: data.consignee_city ?? null,
      consignee_postcode: data.consignee_postcode ?? null,
      consignee_country: data.consignee_country ?? null,
      consignee_vat_eori_tax_no: data.consignee_vat_eori_tax_no ?? null,
      consignee_contact_person: data.consignee_contact_person ?? null,
      consignee_phone: data.consignee_phone ?? null,
      consignee_email: data.consignee_email ?? null,
      vat_eori_tax_no: data.vat_eori_tax_no ?? null,
      contact_person: data.contact_person ?? null,
      email: String(data.email ?? '').trim() || null, // QA Round 6, R6-N16: blank = no email (clients.email is unique)
      phone: data.phone ?? null,
      country_of_destination: data.country_of_destination ?? null,
      coo_type: data.coo_type ?? null,
      notify_party: data.notify_party ?? null,
      notify_party_same_as_consignee: parseInt(data.notify_party_same_as_consignee ?? 1, 10),
      notify_party_address_line1: data.notify_party_address_line1 ?? null,
      notify_party_address_line2: data.notify_party_address_line2 ?? null,
      notify_party_city: data.notify_party_city ?? null,
      notify_party_postcode: data.notify_party_postcode ?? null,
      notify_party_country: data.notify_party_country ?? null,
      notify_party_contact_person: data.notify_party_contact_person ?? null,
      notify_party_phone: data.notify_party_phone ?? null,
      notify_party_email: data.notify_party_email ?? null,
      id,
    }
  );
}

// Batch 3 #12 — deliberately its own function/endpoint, never routed through
// update() above: a client-level agreement T&C footer is a staff-authored
// annotation of an externally-negotiated term, not a client-submitted
// identity detail, so it must stay editable even after is_data_locked.
async function updateAgreementFooterText(id, text) {
  await db.execute('UPDATE clients SET agreement_footer_text = :agreement_footer_text WHERE id = :id', {
    agreement_footer_text: text ?? null,
    id,
  });
}

// Item 2 — uploading a new agreement file resets the agreement to a fresh
// "active" state: force_expired is always cleared (a newly uploaded file
// is never force-expired on arrival), and the expiry date is set from
// whatever staff entered (null means no automatic expiry — only Force
// Expire can end it then).
async function setAgreementFile(id, filePath, originalFilename, expiryDate) {
  await db.execute(
    `UPDATE clients SET
        agreement_file_path = :path, agreement_file_original_name = :original_name,
        agreement_uploaded_at = NOW(), agreement_expiry_date = :expiry_date, agreement_force_expired = 0
     WHERE id = :id`,
    { path: filePath, original_name: originalFilename, expiry_date: expiryDate, id }
  );
}

async function setAgreementForceExpired(id, forced) {
  await db.execute('UPDATE clients SET agreement_force_expired = :forced WHERE id = :id', { forced: forced ? 1 : 0, id });
}

// Resets the expiry date and clears force_expired; optionally also
// replaces the file itself (staff may renew with just a new date, if the
// underlying signed document hasn't actually changed).
async function renewAgreement(id, expiryDate, filePath = null, originalFilename = null) {
  if (filePath !== null) {
    await db.execute(
      `UPDATE clients SET
          agreement_file_path = :path, agreement_file_original_name = :original_name,
          agreement_uploaded_at = NOW(), agreement_expiry_date = :expiry_date, agreement_force_expired = 0
       WHERE id = :id`,
      { path: filePath, original_name: originalFilename, expiry_date: expiryDate, id }
    );
    return;
  }
  await db.execute('UPDATE clients SET agreement_expiry_date = :expiry_date, agreement_force_expired = 0 WHERE id = :id', { expiry_date: expiryDate, id });
}

async function setActive(id, active) {
  await db.execute('UPDATE clients SET is_active = :active WHERE id = :id', { active: active ? 1 : 0, id });
}

/** docs/schema.sql Section AV — per-client gate on staff impersonation, independent of the global company_settings switch. */
async function setAllowStaffImpersonation(id, allow) {
  await db.execute('UPDATE clients SET allow_staff_impersonation = :allow WHERE id = :id', { allow: allow ? 1 : 0, id });
}

/**
 * 90-item backlog Phase 6 Item B: resolves whether $client's full order
 * history (including completed/lost orders) shows in the client portal,
 * vs. active/disputed orders only. A null override on the client's own
 * row means "inherit the global default" (company_settings
 * client_portal_show_order_history).
 */
async function orderHistoryVisible(client) {
  if (client.order_history_visibility_override !== null && client.order_history_visibility_override !== undefined) {
    return Boolean(client.order_history_visibility_override);
  }
  return (await companySettingsRepository.get('client_portal_show_order_history')) !== '0';
}

/** null = inherit the global switch; true/false = force this client's own setting regardless of the global one. */
async function setOrderHistoryVisibilityOverride(id, value) {
  const dbValue = value === null || value === undefined ? null : (value ? 1 : 0);
  await db.execute('UPDATE clients SET order_history_visibility_override = :value WHERE id = :id', { value: dbValue, id });
}

/**
 * External QA report M-02: "Portal visibility of history/downloads
 * configurable globally and per client, independently." Same null-
 * means-inherit pattern as orderHistoryVisible() above, for a client's
 * ability to download their own order's documents from the portal
 * (company_settings client_portal_show_document_downloads).
 */
async function documentDownloadsVisible(client) {
  if (client.document_downloads_visibility_override !== null && client.document_downloads_visibility_override !== undefined) {
    return Boolean(client.document_downloads_visibility_override);
  }
  return (await companySettingsRepository.get('client_portal_show_document_downloads')) !== '0';
}

/** null = inherit the global switch; true/false = force this client's own setting regardless of the global one. */
async function setDocumentDownloadsVisibilityOverride(id, value) {
  const dbValue = value === null || value === undefined ? null : (value ? 1 : 0);
  await db.execute('UPDATE clients SET document_downloads_visibility_override = :value WHERE id = :id', { value: dbValue, id });
}

async function markSample(id) {
  await db.execute('UPDATE clients SET is_sample_data = 1 WHERE id = :id', { id });
}

/** Test Mode (docs/schema.sql Section V) — mirrors markSample()'s pattern. */
async function markTest(id) {
  await db.execute('UPDATE clients SET is_test_data = 1 WHERE id = :id', { id });
}

/**
 * docs/schema.sql Section AC — fires from either of the two trigger
 * points (PI-details client consent, or the fallback advance-remittance
 * trigger), whichever happens first. Only ever fires once — idempotent
 * so both trigger points can safely call it without checking who got
 * there first.
 */
async function lockData(id, reason) {
  await db.execute(
    `UPDATE clients SET is_data_locked = 1, data_locked_at = NOW(), data_locked_reason = :reason
     WHERE id = :id AND is_data_locked = 0`,
    { id, reason }
  );
}

module.exports = {
  findOtherWithEmail, duplicateEmailMessage,
  all, find, allInactive, create, update, setActive, setAllowStaffImpersonation, markSample, markTest, lockData, setZohoContactId,
  updateAgreementFooterText, setAgreementFile, setAgreementForceExpired, renewAgreement,
  markDuplicateOf, findDuplicatesOf,
  orderHistoryVisible, setOrderHistoryVisibilityOverride,
  documentDownloadsVisible, setDocumentDownloadsVisibilityOverride,
};
