-- ================================================================
-- NEXACREST EXPORT OPERATIONS WEBAPP — MySQL SCHEMA
-- Version: 1.0 (go-live) — the complete database for a fresh install, loaded with seed.sql; no migrations (D-241)
-- Engine: InnoDB throughout (FK support, transactions)
-- Charset: utf8mb4 (handles diacritics in buyer names/addresses,
--          the ⬛/⬜/☐ style markers, and multi-currency symbols)
-- ================================================================
-- Conventions:
--   - Every table: id BIGINT UNSIGNED AUTO_INCREMENT PK
--   - created_at / updated_at on every mutable table
--   - *_by columns reference users.id (nullable where system-generated)
--   - Soft delete via is_active, never hard delete (spec: files, client
--     contact data, audit log all explicitly non-deletable)
--   - Money stored as DECIMAL(14,2); percentages as DECIMAL(5,2)
-- ================================================================

SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 0;

-- ================================================================
-- SECTION A — CONFIGURATION / COMPANY (Spec Section 1, 12, "everything
-- from DB" rule). company_settings is a key-value table on purpose:
-- new config values can be added by Admin without a schema change,
-- matching "if Admin changes any value in DB, behaviour changes
-- immediately without any code change."
-- ================================================================

CREATE TABLE company_settings (
  id                BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  setting_key       VARCHAR(100) NOT NULL UNIQUE,
  setting_value     TEXT NULL,
  value_type        ENUM('string','number','boolean','date','json') NOT NULL DEFAULT 'string',
  category          VARCHAR(50) NOT NULL,     -- e.g. 'company','bank','lut','security','tolerances','formats'
  description       TEXT NULL,       -- widened from VARCHAR(255): several seeded settings carry a longer
                                      -- explanatory note (e.g. why a value is a placeholder, or why a key
                                      -- was added beyond the spec's named list) that runs past 255 chars
  is_sensitive      TINYINT(1) NOT NULL DEFAULT 0,  -- true for bank/RBI fields -> extra confirm on edit
  is_protected      TINYINT(1) NOT NULL DEFAULT 0,  -- true = cannot be edited without the unlock gesture
                                                     -- (reason + unlock + confirm) and cannot be blanked;
                                                     -- flipping this flag itself requires a peer-approved
                                                     -- request (see field_protection_requests, Section L)
  updated_by        BIGINT UNSIGNED NULL,
  updated_at        TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  INDEX idx_cs_category (category)
) ENGINE=InnoDB;
-- Seed keys (see seed.sql): legal_name, registered_office, corporate_office,
-- gstin, iec_pan, md_name, md_title, director_name, director_title, phone,
-- email, bank_name, bank_branch (added Phase B — the source PI template
-- shows Branch as its own row, separate from bank_address), bank_account_no, swift_bic, ifsc, bank_address,
-- bank_pincode, lut_number, lut_valid_fy, lut_expiry_date,
-- rbi_purpose_code_advance, rbi_purpose_code_balance, rbi_purpose_code_freight,
-- default_currency, storage_base_path, quantity_shortfall_tolerance_pct,
-- lut_alert_days_x, lut_escalation_days_y, rcmc_alert_days_a,
-- rcmc_escalation_days_b, fdn_overdue_days_c, session_timeout_staff_minutes / _client_ / _associate_ (D-283),
-- failed_login_lockout_count, password_min_length, password_complexity_json,
-- password_expiry_days, non_usd_price_buffer_pct, revision_start_number,
-- master_tracking_ref_format, order_ref_format,
-- dispute_response_days_n, weekly_off_days, show_generated_document_disclaimer,
-- generated_document_disclaimer_text, wet_signature_required_buyer_po,
-- wet_signature_required_supplier_po

CREATE TABLE ports (
  id            BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name          VARCHAR(150) NOT NULL,         -- the specific terminal/port name, e.g. "Nhava Sheva (JNPT)"
  city          VARCHAR(100) NULL,             -- 90-item backlog "ports city field": the city alone, e.g.
                                                -- "Mumbai" — Incoterms convention prints the CITY
                                                -- ("FOB Mumbai"), not the formal terminal name, so this is
                                                -- what DocumentDataAssembler's incoterm_label/port_of_loading/
                                                -- port_of_discharge now read, falling back to `name` when a
                                                -- port has none (so an older row with no city filled in yet
                                                -- renders identically to before this column existed).
  country       VARCHAR(100) NULL,
  port_role     ENUM('loading','discharge','both') NOT NULL DEFAULT 'both',
  is_default    TINYINT(1) NOT NULL DEFAULT 0,
  is_active     TINYINT(1) NOT NULL DEFAULT 1,
  sort_order    INT NOT NULL DEFAULT 0
) ENGINE=InnoDB;

-- 90-item backlog item 15: a reference document of known port-to-port
-- sailing times, so a route's sailing lead time can be looked up (and
-- offered to auto-fill the order's own sailing_lead_time_min/max_days)
-- instead of staff re-estimating it from memory for every order. Kept as
-- its own reference table, never hard-deleted (same convention as
-- `ports` itself) since nothing here is tied to a specific order.
CREATE TABLE port_routes (
  id                      BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  port_of_loading_id      BIGINT UNSIGNED NOT NULL,
  port_of_discharge_id    BIGINT UNSIGNED NOT NULL,
  sailing_days_min        INT UNSIGNED NOT NULL,
  sailing_days_max        INT UNSIGNED NOT NULL,
  notes                   VARCHAR(255) NULL,
  is_active               TINYINT(1) NOT NULL DEFAULT 1,
  UNIQUE KEY uq_port_routes_pair (port_of_loading_id, port_of_discharge_id),
  FOREIGN KEY (port_of_loading_id) REFERENCES ports(id),
  FOREIGN KEY (port_of_discharge_id) REFERENCES ports(id)
) ENGINE=InnoDB;

CREATE TABLE incoterms (
  id                  BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  code                VARCHAR(10) NOT NULL,        -- FOB / CFR / CIF
  label_template       VARCHAR(255) NOT NULL,       -- "{code} {port} — Incoterms® 2020"
  requires_port_role   ENUM('loading','discharge') NOT NULL,
  is_default           TINYINT(1) NOT NULL DEFAULT 0,
  is_active            TINYINT(1) NOT NULL DEFAULT 1,
  sort_order           INT NOT NULL DEFAULT 0
) ENGINE=InnoDB;

CREATE TABLE currencies (
  id            BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  code          VARCHAR(10) NOT NULL UNIQUE,   -- USD, EUR, GBP...
  name          VARCHAR(50) NOT NULL,
  is_default    TINYINT(1) NOT NULL DEFAULT 0,
  is_active     TINYINT(1) NOT NULL DEFAULT 1
) ENGINE=InnoDB;

-- Payment presets: this table is the fix for the Tier1/Tier2 template
-- contamination found in the source document set. There is ONE OC
-- template and ONE CI template; each order carries a preset_id, and
-- the preset's balance_trigger_option (A = before shipment / B =
-- against BL) drives which wording and which day-count renders on
-- every document. No more copy-pasted terms that can drift.
CREATE TABLE payment_presets (
  id                      BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  preset_name             VARCHAR(100) NOT NULL,     -- "Standard — New Buyer", "Established Buyer — Post-BL"
  is_default              TINYINT(1) NOT NULL DEFAULT 0,
  advance_pct             DECIMAL(5,2) NOT NULL DEFAULT 40.00,
  advance_trigger_text    VARCHAR(255) NOT NULL DEFAULT 'against Proforma Invoice before production commences',
  payment_method          ENUM('CASH_ADVANCE','LC') NOT NULL DEFAULT 'CASH_ADVANCE',  -- how the advance leg of
                                                           -- this preset is actually settled. CASH_ADVANCE: the
                                                           -- buyer wires the advance_pct directly (Record Advance
                                                           -- Remittance / Mark Advance Cleared). LC: the buyer
                                                           -- opens a Letter of Credit instead — replaces the cash
                                                           -- advance entirely (Record LC Details / Confirm LC
                                                           -- Usable, order_lc_details). The order-detail page's
                                                           -- Step 5 renders exactly one of these two leg UIs,
                                                           -- never both, based on the order's own preset.
  balance_pct             DECIMAL(5,2) NOT NULL DEFAULT 60.00,
  balance_trigger_option  ENUM('A_BEFORE_SHIPMENT','B_AGAINST_BL') NOT NULL DEFAULT 'A_BEFORE_SHIPMENT',
  balance_days            INT NOT NULL DEFAULT 3,    -- 3 for option A, 7 for option B (both configurable)
  balance_trigger_wording TEXT NULL,                 -- the actual sentence printed as financial.balance_terms_text
                                                       -- on QT/PI/BUYERPO (the only 3 documents whose balance
                                                       -- clause the Developer Spec allows to vary by preset).
                                                       -- Contains the literal token {days}, substituted with
                                                       -- balance_days at render time. NULL falls back to a
                                                       -- built-in default sentence for the preset's
                                                       -- balance_trigger_option (DocumentDataAssembler::
                                                       -- balanceTriggerSentence()), so older rows need no backfill.
  currency_id             BIGINT UNSIGNED NOT NULL,
  requires_md_approval    TINYINT(1) NOT NULL DEFAULT 0,  -- true for "established buyer" style presets
  show_bl_instructions    TINYINT(1) NOT NULL DEFAULT 1,  -- 90-item backlog #32: whether the generated
                                                           -- BL Instruction Sheet includes the BL Type and
                                                           -- BL Consignee Instruction rows (company_settings
                                                           -- bl_type_instruction/bl_consignee_instruction) for
                                                           -- orders on this preset — some payment terms (e.g.
                                                           -- balance paid before shipment, no BL leverage
                                                           -- needed) don't need NexaCrest's BL-retention
                                                           -- instruction. Defaults to 1 (include) so existing
                                                           -- presets/orders render identically to before this
                                                           -- column existed.
  allow_zero_advance      TINYINT(1) NOT NULL DEFAULT 0,  -- owner decision 1 Nov 2026 (C-4, D-074): 0% advance only with this switch, on for Letter of Credit presets only
  is_active               TINYINT(1) NOT NULL DEFAULT 1,
  is_protected            TINYINT(1) NOT NULL DEFAULT 0,  -- true = cannot be edited/deactivated without
                                                           -- the unlock gesture; flag itself needs a
                                                           -- peer-approved request (Section L)
  created_by              BIGINT UNSIGNED NULL,
  created_at              TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (currency_id) REFERENCES currencies(id)
) ENGINE=InnoDB;

CREATE TABLE document_types (
  id                    BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  code                  VARCHAR(20) NOT NULL UNIQUE,  -- QT, PI, OC, PL, CI, FDN, BLI, BUYERPO, SUPPO, ANNEXA,
                                                       -- COOPREP, CHECKLIST, CHECKLIST_2_FINANCE,
                                                       -- CHECKLIST_3_PACKING, CHECKLIST_4_SHIPPING, AMD,
                                                       -- SOP_A_SALES, SOP_B_SALES, STAGEGATE, WALLREF
  name                  VARCHAR(150) NOT NULL,
  category              ENUM('customer_facing','internal','procurement') NOT NULL,
  ref_format            VARCHAR(100) NULL,            -- e.g. 'SC/QT/{YY}/{DDMM}{NNN}' ; NULL for AMD-style internal-only or no-ref docs
  never_shown_to_buyer  TINYINT(1) NOT NULL DEFAULT 0, -- hard flag for AMD (Business Rule #20)
  revision_enabled      TINYINT(1) NOT NULL DEFAULT 1,
  min_reviewers_default INT NOT NULL DEFAULT 1,
  is_active             TINYINT(1) NOT NULL DEFAULT 1
) ENGINE=InnoDB;

CREATE TABLE document_sections (
  id                BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  document_type_id  BIGINT UNSIGNED NOT NULL,
  section_key       VARCHAR(100) NOT NULL,
  section_name      VARCHAR(150) NOT NULL,
  section_order     INT NOT NULL DEFAULT 0,
  is_active         TINYINT(1) NOT NULL DEFAULT 1,
  FOREIGN KEY (document_type_id) REFERENCES document_types(id),
  UNIQUE KEY uq_doc_section (document_type_id, section_key)
) ENGINE=InnoDB;

CREATE TABLE tc_clauses (
  id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  clause_number   VARCHAR(20) NULL,
  clause_order    INT NOT NULL DEFAULT 0,
  clause_title    VARCHAR(255) NOT NULL,
  clause_text     TEXT NOT NULL,
  status          ENUM('active','inactive') NOT NULL DEFAULT 'active',
  is_locked       TINYINT(1) NOT NULL DEFAULT 0,  -- legacy flag, superseded by is_protected below
                                                   -- (kept, unused by app logic, for historical reference)
  is_protected    TINYINT(1) NOT NULL DEFAULT 0,  -- true = cannot be edited/deactivated/deleted without
                                                   -- the unlock gesture (reason + unlock + confirm), and
                                                   -- cannot be blanked; flag itself needs a peer-approved
                                                   -- request (see field_protection_requests, Section L)
  created_at      TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  modified_at     TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  modified_by     BIGINT UNSIGNED NULL
) ENGINE=InnoDB;

CREATE TABLE tc_clause_documents (
  id                BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  clause_id         BIGINT UNSIGNED NOT NULL,
  document_type_id  BIGINT UNSIGNED NOT NULL,
  FOREIGN KEY (clause_id) REFERENCES tc_clauses(id),
  FOREIGN KEY (document_type_id) REFERENCES document_types(id),
  UNIQUE KEY uq_clause_doc (clause_id, document_type_id)
) ENGINE=InnoDB;

CREATE TABLE email_templates (
  id            BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  template_key  VARCHAR(100) NOT NULL UNIQUE, -- 'send_qt','send_pi','send_oc','send_ci','send_fdn',
                                               -- 'send_buyerpo','send_annexa','send_pl','send_ble',
                                               -- 'payment_followup','shipment_readiness','bl_copy_sent',
                                               -- 'balance_receipt_confirmation'
  subject       VARCHAR(255) NOT NULL,
  body          TEXT NOT NULL,
  footer        TEXT NULL,
  updated_by    BIGINT UNSIGNED NULL,
  updated_at    TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB;

CREATE TABLE watermark_settings (
  id                BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  scope             ENUM('global','document_type','document') NOT NULL,
  document_type_id  BIGINT UNSIGNED NULL,
  document_id       BIGINT UNSIGNED NULL,      -- FK added after documents table (below) via ALTER
  is_draft_mode      TINYINT(1) NOT NULL DEFAULT 0, -- DRAFT watermark vs final client watermark
  mode              ENUM('text','image','both') NOT NULL DEFAULT 'text',
  text_content      VARCHAR(255) NULL,
  font              VARCHAR(100) NULL,
  font_size         INT NULL,
  color             VARCHAR(20) NULL,
  opacity           DECIMAL(4,2) NULL,          -- 0.00 - 1.00
  angle             INT NULL,                   -- degrees
  image_asset_id    BIGINT UNSIGNED NULL,       -- FK added after assets table
  image_opacity     DECIMAL(4,2) NULL,
  image_position    VARCHAR(30) NULL DEFAULT 'center',
  created_by        BIGINT UNSIGNED NULL,
  updated_at        TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  FOREIGN KEY (document_type_id) REFERENCES document_types(id)
) ENGINE=InnoDB;

CREATE TABLE docx_generation_settings (
  id                BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  document_type_id  BIGINT UNSIGNED NOT NULL UNIQUE,
  is_enabled        TINYINT(1) NOT NULL DEFAULT 1,
  updated_by        BIGINT UNSIGNED NULL,
  updated_at        TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  FOREIGN KEY (document_type_id) REFERENCES document_types(id)
) ENGINE=InnoDB;

CREATE TABLE file_upload_contexts (
  id                    BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  context_key           VARCHAR(100) NOT NULL UNIQUE, -- 'received_remittance','draft_bl','fumigation_cert','product_image','signature_asset',...
  allowed_extensions    VARCHAR(255) NOT NULL,          -- csv e.g. 'pdf,jpg,png'
  max_size_bytes        BIGINT UNSIGNED NOT NULL,
  description           VARCHAR(255) NULL
) ENGINE=InnoDB;

CREATE TABLE dropdown_options (
  -- generic small-option-list table for every "options from DB, Admin can
  -- add/edit" dropdown that isn't already its own table (COO type,
  -- container type, supplier type, dispute status, upload document-type
  -- labels, "received from" list, etc.) — avoids 15 near-identical
  -- one-column tables.
  id            BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  list_key      VARCHAR(100) NOT NULL,   -- 'coo_type','container_type','supplier_type','dispute_status',
                                          -- 'upload_doc_type_generated','upload_doc_type_received',
                                          -- 'received_from','freight_terms'
  option_value  VARCHAR(150) NOT NULL,
  sort_order    INT NOT NULL DEFAULT 0,
  is_default    TINYINT(1) NOT NULL DEFAULT 0,
  is_active     TINYINT(1) NOT NULL DEFAULT 1,
  INDEX idx_list_key (list_key)
) ENGINE=InnoDB;

-- ================================================================
-- SECTION B — AUTH / RBAC (Spec Section 5, 14)
-- ================================================================

CREATE TABLE roles (
  id            BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name          VARCHAR(100) NOT NULL UNIQUE,
  description   VARCHAR(255) NULL,
  is_system_role TINYINT(1) NOT NULL DEFAULT 0,  -- true for ADMIN — cannot be deleted
  created_at    TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

CREATE TABLE permissions (
  id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  permission_key  VARCHAR(100) NOT NULL UNIQUE,  -- 'view_client_email_full','download_pdf','edit_locked_data',...
  name            VARCHAR(150) NOT NULL,
  description     VARCHAR(255) NULL,
  category        VARCHAR(50) NULL
) ENGINE=InnoDB;

CREATE TABLE role_permissions (
  id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  role_id         BIGINT UNSIGNED NOT NULL,
  permission_id   BIGINT UNSIGNED NOT NULL,
  is_enabled      TINYINT(1) NOT NULL DEFAULT 1,
  FOREIGN KEY (role_id) REFERENCES roles(id),
  FOREIGN KEY (permission_id) REFERENCES permissions(id),
  UNIQUE KEY uq_role_perm (role_id, permission_id)
) ENGINE=InnoDB;

CREATE TABLE users (
  id                    BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name                  VARCHAR(150) NOT NULL,
  email                 VARCHAR(190) NOT NULL UNIQUE,
  phone                 VARCHAR(30) NULL,
  password_hash         VARCHAR(255) NOT NULL,
  role_id               BIGINT UNSIGNED NULL,
  is_active             TINYINT(1) NOT NULL DEFAULT 1,
  force_password_change TINYINT(1) NOT NULL DEFAULT 1,
  two_fa_enabled        TINYINT(1) NOT NULL DEFAULT 0,
  two_fa_method         ENUM('email','sms') NULL,   -- user's chosen 2FA delivery method; NULL when two_fa_enabled = 0.
                                                     -- 'sms' is only offered by the app when an SMS gateway API key exists in .env —
                                                     -- SMS is optional/pluggable, never a hard dependency; email 2FA always works.
  two_fa_secret         VARCHAR(255) NULL,          -- OTP/session secret used to validate the emailed or texted code
  failed_login_count    INT NOT NULL DEFAULT 0,
  locked_until          TIMESTAMP NULL,
  last_login_at         TIMESTAMP NULL,
  password_changed_at   TIMESTAMP NULL,
  -- External QA report L-26: incremented on every password change
  -- (self-service, forgot-password, or admin force-reset). Stored in
  -- the session at login time; SessionAuth compares the two on every
  -- request and logs out any session whose stored value no longer
  -- matches — the only way, with PHP's file-based sessions, to kill
  -- every OTHER session for this user (a stolen one included) without
  -- a server-side session store keyed by user id.
  session_version       INT UNSIGNED NOT NULL DEFAULT 0,
  created_at            TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (role_id) REFERENCES roles(id)
) ENGINE=InnoDB;

CREATE TABLE user_permissions (
  id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id         BIGINT UNSIGNED NOT NULL,
  permission_id   BIGINT UNSIGNED NOT NULL,
  is_enabled      TINYINT(1) NOT NULL,   -- individual override: 1 = force-enable, 0 = force-disable
  granted_by      BIGINT UNSIGNED NULL,
  granted_at      TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  reason          VARCHAR(255) NULL,
  FOREIGN KEY (user_id) REFERENCES users(id),
  FOREIGN KEY (permission_id) REFERENCES permissions(id),
  UNIQUE KEY uq_user_perm (user_id, permission_id)
) ENGINE=InnoDB;

-- Phase E follow-up — self-service "forgot password" (Section 14). Only
-- the SHA-256 hash of the reset token is ever stored, never the raw token
-- itself (mirrors password_hash — a DB leak alone must never be enough to
-- hand out a working reset link). expires_at is short-lived (45 minutes,
-- set by the application) and used_at is set the moment a token is
-- consumed, so it can never be replayed even inside its expiry window.
CREATE TABLE password_reset_tokens (
  id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id         BIGINT UNSIGNED NOT NULL,
  token_hash      CHAR(64) NOT NULL,     -- SHA-256 hex digest of the raw token mailed to the user
  requested_ip    VARCHAR(45) NULL,
  expires_at      TIMESTAMP NOT NULL,
  used_at         TIMESTAMP NULL,
  created_at      TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (user_id) REFERENCES users(id),
  UNIQUE KEY uq_token_hash (token_hash),
  INDEX idx_user_active (user_id, used_at)
) ENGINE=InnoDB;

CREATE TABLE login_attempts (
  id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id         BIGINT UNSIGNED NULL,
  email_attempted VARCHAR(190) NULL,
  ip_address      VARCHAR(45) NULL,
  success         TINYINT(1) NOT NULL,
  attempted_at    TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_la_user (user_id),
  INDEX idx_la_time (attempted_at)
) ENGINE=InnoDB;

-- QA-5 INT-05: generic sitewide rate-limit ledger, one row per hit. Not
-- login_attempts-specific — bucket_key names the thing being limited (e.g.
-- 'quotation_intake_submit') so this same table backs any public,
-- unauthenticated endpoint that later needs the same throttling, without a
-- new table per endpoint. A row is inserted on every attempt (accepted or
-- rejected) and RateLimiter counts rows in the trailing window itself
-- rather than maintaining a running counter column, so there's nothing to
-- reset or get out of sync — old rows simply age out of the window.
CREATE TABLE rate_limit_hits (
  id           BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  bucket_key   VARCHAR(100) NOT NULL,
  ip_address   VARCHAR(45) NOT NULL,
  created_at   TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_rlh_bucket_ip_time (bucket_key, ip_address, created_at)
) ENGINE=InnoDB;

-- ================================================================
-- SECTION C — ASSETS & FILES (Spec Section 3, 12)
-- ================================================================

CREATE TABLE assets (
  id            BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  asset_type    ENUM('logo','signature','seal','watermark') NOT NULL,
  name          VARCHAR(150) NOT NULL,
  server_path   VARCHAR(500) NOT NULL,
  mime_type     VARCHAR(100) NULL,
  is_active     TINYINT(1) NOT NULL DEFAULT 1,
  uploaded_by   BIGINT UNSIGNED NULL,
  uploaded_at   TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

ALTER TABLE watermark_settings
  ADD CONSTRAINT fk_ws_image_asset FOREIGN KEY (image_asset_id) REFERENCES assets(id);

CREATE TABLE clients (
  id                    BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  client_unique_number  VARCHAR(50) NOT NULL UNIQUE,   -- NC/SC/YYYY/DDMMNNN
  company_legal_name    VARCHAR(255) NOT NULL,
  billing_address       TEXT NOT NULL,
  consignee_name        VARCHAR(255) NULL,             -- 'SAME' or explicit
  consignee_address     TEXT NULL,
  vat_eori_tax_no       VARCHAR(100) NULL,
  contact_person        VARCHAR(150) NULL,
  email                 VARCHAR(190) NULL,
  phone                 VARCHAR(30) NULL,
  country_of_destination VARCHAR(100) NULL,
  coo_type              VARCHAR(50) NULL,               -- from dropdown_options('coo_type')
  notify_party          VARCHAR(255) NULL,
  zoho_contact_id       VARCHAR(50) NULL,               -- CA / Accounting module (Phase 3) — cached Zoho Books contact_id once this client is first pushed, so every later sync is a lookup, not a re-create
  zoho_contact_id_inr   VARCHAR(50) NULL,               -- D-257 Zoho (ZOH-6/7): the client's separate INR, GST-registered Books customer for Domestic Trade / local sales (the export customer above is overseas, in a foreign currency)
  duplicate_of_client_id BIGINT UNSIGNED NULL,
  order_history_visibility_override TINYINT(1) NULL,    -- 90-item backlog Phase 6 Item B: NULL = inherit company_settings
                                                         -- client_portal_show_order_history; 1 = always show this client's
                                                         -- full order history incl. completed/lost; 0 = active/disputed only
  document_downloads_visibility_override TINYINT(1) NULL, -- External QA report M-02: NULL = inherit company_settings
                                                         -- client_portal_show_document_downloads; 1 = always allow this
                                                         -- client to download documents; 0 = never, regardless of the global switch
  is_active             TINYINT(1) NOT NULL DEFAULT 1,  -- contact fields never hard-deleted; this soft-flags whole record
  is_sample_data        TINYINT(1) NOT NULL DEFAULT 0,  -- Phase E follow-up: 1 = Sample Data Playground record, hard-deletable via /sample-data — never set on a real client
  created_by            BIGINT UNSIGNED NULL,
  created_at            TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  modified_by           BIGINT UNSIGNED NULL,
  modified_at           TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  FOREIGN KEY (duplicate_of_client_id) REFERENCES clients(id),
  -- QA Round 6, R6-N16: one email per client (D-129), race-safe. NULL = none.
  UNIQUE KEY uq_clients_email (email)
) ENGINE=InnoDB;

CREATE TABLE suppliers (
  id                  BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  supplier_legal_name VARCHAR(255) NOT NULL,
  address             TEXT NULL,
  gstin               VARCHAR(20) NULL,
  pan                 VARCHAR(20) NULL,
  contact_person      VARCHAR(150) NULL,
  phone               VARCHAR(30) NULL,
  supplier_type       VARCHAR(50) NULL,    -- from dropdown_options('supplier_type')
  is_active           TINYINT(1) NOT NULL DEFAULT 1,
  created_at          TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

CREATE TABLE products (
  id                    BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  product_code          VARCHAR(50) NOT NULL UNIQUE,   -- e.g. SCI-AB-MS-001
  name                  VARCHAR(255) NOT NULL,
  product_type          VARCHAR(100) NULL,
  standard_finish       VARCHAR(150) NULL,
  standard_dimensions   VARCHAR(150) NULL,
  description           TEXT NULL,
  hs_code               VARCHAR(20) NULL,
  is_active             TINYINT(1) NOT NULL DEFAULT 1,
  created_at            TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

-- ================================================================
-- SECTION D — STAGES MASTER (Spec Section 6)
-- ================================================================

CREATE TABLE stages_master (
  id            BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  stage_number  INT NOT NULL UNIQUE,
  stage_slug    VARCHAR(50) NOT NULL UNIQUE,   -- 'quotation','pi','oc_production','packing','freight',
                                                -- 'bl_instruction','commercial_invoice','balance_bl_endorsement','closure'
  stage_name    VARCHAR(150) NOT NULL,
  sequence      INT NOT NULL,
  is_active     TINYINT(1) NOT NULL DEFAULT 1
) ENGINE=InnoDB;

-- ================================================================
-- SECTION E — ORDERS (Spec Section 6, 7)
-- ================================================================

CREATE TABLE orders (
  id                      BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  order_reference         VARCHAR(60) NOT NULL UNIQUE,  -- NC-SC-2026-0409001-001 (display form uses /)
  client_id               BIGINT UNSIGNED NOT NULL,       -- traceability only — see the buyer/consignee/notify-party
                                                           -- snapshot columns below
  sequence_no             INT NOT NULL,                  -- per-client order sequence
  buyer_inquiry_ref        VARCHAR(50) NOT NULL,          -- NC/SC/YYYY/DDMMNNN — master tracking ref
  payment_preset_id       BIGINT UNSIGNED NOT NULL,       -- 90-item backlog "standalone order": kept for admin
                                                           -- traceability/reporting ("which orders used preset X")
                                                           -- only — never read for display or document content.
                                                           -- The actual terms live in the snapshot columns below.
  incoterm_id             BIGINT UNSIGNED NOT NULL,       -- traceability only — see incoterm_code below
  port_of_loading_id      BIGINT UNSIGNED NULL,           -- traceability only — see port_of_loading_name/_city below
  port_of_discharge_id    BIGINT UNSIGNED NULL,           -- traceability only — see port_of_discharge_name/_city below
  port_of_discharge_text  VARCHAR(150) NULL,             -- free-text fallback if Admin allows non-dropdown
  currency_id             BIGINT UNSIGNED NOT NULL,       -- traceability only — see currency_code below
  coo_type                VARCHAR(50) NULL,               -- can be 'TBC' — blocks stage 1 gate until confirmed

  -- ================================================================
  -- "Standalone order" snapshot columns (90-item backlog). Resolved ONCE
  -- at order creation (OrderRepository::insertRow()) from whatever the
  -- *_id columns above pointed to AT THAT MOMENT, then never re-read from
  -- those lookup tables again. This is the whole point: incoterms,
  -- currencies, ports, and payment_presets rows are all admin-editable
  -- (PaymentPresetController, PortController) after orders already
  -- reference them — without a snapshot, editing or retiring a lookup
  -- row would silently rewrite the displayed/printed terms of every past
  -- order that ever pointed at it, even one closed years ago. The *_id
  -- columns above stay, but only for admin traceability/reporting —
  -- OrderRepository::find()/all() and every document/report read these
  -- columns directly instead of joining. Duplicating an order
  -- (OrderDuplicationService) re-resolves these fresh from today's
  -- current lookup-table values (a duplicate is a new commercial
  -- decision made today, not a continuation of the original order's
  -- possibly years-old terms) — see insertRow()'s own docblock.
  -- ================================================================
  incoterm_code           VARCHAR(10) NULL,               -- incoterms.code at creation time
  currency_code           VARCHAR(10) NULL,               -- currencies.code at creation time
  port_of_loading_name    VARCHAR(150) NULL,              -- ports.name at creation time
  port_of_loading_city    VARCHAR(100) NULL,              -- ports.city at creation time
  port_of_discharge_name  VARCHAR(150) NULL,              -- ports.name at creation time
  port_of_discharge_city  VARCHAR(100) NULL,              -- ports.city at creation time
  preset_name             VARCHAR(100) NULL,              -- payment_presets.preset_name at creation time
  advance_pct             DECIMAL(5,2) NULL,               -- payment_presets.advance_pct at creation time —
                                                           -- an activated Amendment updates this column directly
                                                           -- (OrderRepository::applyAmendmentOverride()), so it is
                                                           -- always this order's own current effective value
  advance_trigger_text    VARCHAR(255) NULL,              -- payment_presets.advance_trigger_text at creation time —
                                                           -- never changed by an Amendment (see payment_presets)
  payment_method          ENUM('CASH_ADVANCE','LC') NOT NULL DEFAULT 'CASH_ADVANCE',  -- payment_presets.payment_method
                                                           -- at creation time — never changed by an Amendment, same
                                                           -- as advance_trigger_text above. Drives which Step 5
                                                           -- leg the order-detail page renders.
  balance_pct             DECIMAL(5,2) NULL,               -- payment_presets.balance_pct — Amendment-updatable, as above
  balance_trigger_option  ENUM('A_BEFORE_SHIPMENT','B_AGAINST_BL') NULL,  -- payment_presets.balance_trigger_option —
                                                           -- Amendment-updatable, as above
  balance_days            INT NULL,                       -- payment_presets.balance_days — Amendment-updatable, as above
  balance_trigger_wording TEXT NULL,                       -- payment_presets.balance_trigger_wording at creation time
  show_bl_instructions    TINYINT(1) NOT NULL DEFAULT 1,  -- payment_presets.show_bl_instructions at creation time

  -- ================================================================
  -- "Standalone order" snapshot columns, part 2 (90-item backlog
  -- follow-on): the buyer/billing/consignee/notify-party details every
  -- document reads. Resolved ONCE at order creation (OrderRepository::
  -- insertRow()) from whatever `clients` said at that moment, then never
  -- re-read from `clients` again — `clients` is fully admin-editable
  -- (ClientRepository::update()) and, in the ordinary PI-intake workflow
  -- (PiIntakeReviewController::accept()), is actually overwritten as a
  -- matter of routine, every time a buyer confirms/corrects their own
  -- details — without a snapshot, that correction on ANY order for this
  -- client would silently rewrite what every OTHER order for the same
  -- client — including ones closed years ago — displays and prints.
  -- accept() now ALSO writes the correction onto THIS order's own
  -- snapshot columns directly (OrderRepository::applyClientSnapshot()),
  -- since the buyer's confirmation is this order's own current truth;
  -- every other existing order is untouched. client_id above stays for
  -- admin traceability only. Duplicating an order (OrderDuplicationService)
  -- re-resolves these fresh from the client's current record, same
  -- "a duplicate is a new commercial decision made today" rule as every
  -- other snapshot column. Deliberately NOT included here:
  -- client_unique_number (immutable after creation, and load-bearing for
  -- the real current file-storage path — must stay a live lookup) and
  -- agreement_footer_text/agreement_expiry_date/agreement_force_expired
  -- (by design always reflect whether the client's OVERARCHING agreement
  -- is active right now when a document is generated, not a point-in-time
  -- fact about this one order — see DocumentDataAssembler::
  -- resolveAgreementFooter()'s own docblock).
  -- ================================================================
  company_legal_name      VARCHAR(255) NULL,              -- clients.company_legal_name at creation time
  billing_address         TEXT NULL,                       -- clients.billing_address (legacy single-field) at creation time
  billing_address_line1   VARCHAR(255) NULL,
  billing_address_line2   VARCHAR(255) NULL,
  billing_city            VARCHAR(100) NULL,
  billing_postcode        VARCHAR(30) NULL,
  billing_country         VARCHAR(100) NULL,
  vat_eori_tax_no         VARCHAR(100) NULL,
  contact_person          VARCHAR(150) NULL,
  client_email            VARCHAR(190) NULL,
  client_phone            VARCHAR(30) NULL,
  country_of_destination VARCHAR(100) NULL,
  consignee_same_as_buyer TINYINT(1) NOT NULL DEFAULT 1,
  consignee_name          VARCHAR(255) NULL,
  consignee_address       TEXT NULL,                       -- legacy single-field fallback, same convention as billing_address
  consignee_address_line1 VARCHAR(255) NULL,
  consignee_address_line2 VARCHAR(255) NULL,
  consignee_city          VARCHAR(100) NULL,
  consignee_postcode      VARCHAR(30) NULL,
  consignee_country       VARCHAR(100) NULL,
  consignee_vat_eori_tax_no VARCHAR(100) NULL,
  consignee_contact_person VARCHAR(150) NULL,
  consignee_phone         VARCHAR(30) NULL,
  consignee_email         VARCHAR(190) NULL,
  notify_party_same_as_consignee TINYINT(1) NOT NULL DEFAULT 1,
  notify_party            VARCHAR(255) NULL,
  notify_party_address_line1 VARCHAR(255) NULL,
  notify_party_address_line2 VARCHAR(255) NULL,
  notify_party_city       VARCHAR(100) NULL,
  notify_party_postcode   VARCHAR(30) NULL,
  notify_party_country    VARCHAR(100) NULL,
  notify_party_contact_person VARCHAR(150) NULL,
  notify_party_phone      VARCHAR(30) NULL,
  notify_party_email      VARCHAR(190) NULL,

  include_annexure_a      TINYINT(1) NOT NULL DEFAULT 0,
  special_requirements    TEXT NULL,

  -- Added during Phase B, reading the actual QT/PI/OC templates: the
  -- "Weight & Volume (Estimated)" and shipping-estimate fields those
  -- documents show at Stage 1-4 have no home in the spec's 28-table
  -- minimum or the 51-table schema built in Phase A — order_packing (Stage
  -- 7) only holds the FINAL confirmed figures, not the earlier estimate.
  -- Nullable throughout — "TBD at packing" is a valid, expected state.
  container_type          VARCHAR(50) NULL,               -- from dropdown_options('container_type')
  estimated_total_cbm      DECIMAL(10,3) NULL,
  estimated_gross_weight_kg DECIMAL(14,2) NULL,
  estimated_net_weight_kg  DECIMAL(14,2) NULL,
  estimated_package_count  VARCHAR(50) NULL,               -- e.g. '4' or 'TBD at packing'
  estimated_package_type   VARCHAR(100) NULL DEFAULT 'Wooden Crates',
  est_lead_time_text       VARCHAR(255) NULL,              -- e.g. '4-6 weeks from advance payment receipt'
  lead_time_min_days       INT UNSIGNED NULL,              -- 90-item backlog "dual lead-time fields in days":
  lead_time_max_days       INT UNSIGNED NULL,              -- structured min/max in days, alongside (never replacing)
                                                            -- est_lead_time_text above — internal reporting/sorting
                                                            -- only, not shown on any customer-facing document
                                                            -- ("Production Lead Time" in the UI) —
  sailing_lead_time_min_days INT UNSIGNED NULL,            -- 90-item backlog item 15: a SEPARATE lead-time pair for
  sailing_lead_time_max_days INT UNSIGNED NULL,            -- the sea transit itself, auto-suggested from port_routes
                                                            -- once both ports are picked (still freely editable) —
                                                            -- same "internal only" scope as the pair above
  indicative_freight_low   DECIMAL(14,2) NULL,             -- CFR/CIF only
  indicative_freight_high  DECIMAL(14,2) NULL,
  indicative_insurance_amount DECIMAL(14,2) NULL,
  buyers_po_ref            VARCHAR(100) NULL,              -- buyer's own internal PO/ref — 'NIL' if none
  buyer_po_received_on     DATE NULL,                      -- the day the buyer's PO arrived (Step 4d) — the associate
                                                            -- agreement's Day 1; docs/migrations/2026-10-30d

  -- Per-document dates/refs the QT/PI/OC templates show explicitly.
  quotation_date           DATE NULL,
  quotation_valid_until    DATE NULL,                      -- quotation_date + 30 days (company_settings-driven span)
  pi_date                  DATE NULL,
  pi_valid_until           DATE NULL,                       -- pi_date + 15 days
  production_status_text   VARCHAR(255) NULL DEFAULT 'Not yet commenced',
  est_shipment_date_text   VARCHAR(255) NULL,

  status                  ENUM('active','complete','disputed','lost') NOT NULL DEFAULT 'active',
  current_stage_id        BIGINT UNSIGNED NULL,
  is_locked               TINYINT(1) NOT NULL DEFAULT 0,   -- true once status IN ('complete','lost') (Business Rule #17, extended for reporting — added 2026-09-19)

  -- Added 2026-09-19 — reporting could not distinguish "still in play" from
  -- "buyer walked away" (no such state existed at all before this). Reason
  -- is mandatory at the controller level, matching every other override
  -- action in this app; lost_by/lost_at give the audit trail its own quick
  -- columns instead of forcing every report to join audit_log.
  lost_reason             VARCHAR(500) NULL,
  lost_at                 TIMESTAMP NULL,
  lost_by                 BIGINT UNSIGNED NULL,

  -- Added in Phase D (Section 8 — Payment Terms Amendment System).
  -- Originally four separate *_override columns COALESCEd against the
  -- live preset join in OrderRepository::find() — superseded by the
  -- "standalone order" snapshot columns above (90-item backlog): an
  -- ACTIVATED amendment now updates advance_pct/balance_pct/
  -- balance_trigger_option/balance_days directly (OrderRepository::
  -- applyAmendmentOverride()), since those are now the order's own base
  -- values, not a preset-derived default with a separate override floor.
  -- active_amendment_id remains, purely for traceability (which
  -- amendment is currently in force) — the FK is added by ALTER TABLE
  -- after the amendments table exists, below, since amendments itself
  -- references orders(id).
  active_amendment_id     BIGINT UNSIGNED NULL,

  -- Owner request (2026-10-26, t4): Step 12 skipped with a reason — no amounts written.
  financials_skipped_at   DATETIME NULL,
  financials_skipped_by   BIGINT UNSIGNED NULL,
  financials_skip_reason  VARCHAR(500) NULL,
  -- Owner request (2026-10-26): Step 12 sub-steps — 12a costs marked complete, 12d Step 12 marked complete.
  financials_costs_confirmed_at DATETIME NULL,
  financials_costs_confirmed_by BIGINT UNSIGNED NULL,
  financials_completed_at       DATETIME NULL,
  financials_completed_by       BIGINT UNSIGNED NULL,
  -- Owner request (2026-10-27): no-login Payment Action Link (advance / freight / balance payment details).
  payment_action_token_hash       CHAR(64) NULL,
  payment_action_token_plain      TEXT     NULL,
  payment_action_token_expires_at DATETIME NULL,
  -- QA Round 5, R5-03 (owner decision 2026-10-28, Option A): an order on a
  -- payment preset marked "Requires MD approval" needs MD/ED approval of its
  -- terms before the Quotation can be generated or sent.
  payment_terms_approved_by BIGINT UNSIGNED NULL,
  payment_terms_approved_at DATETIME NULL,

  is_sample_data          TINYINT(1) NOT NULL DEFAULT 0,  -- Phase E follow-up: 1 = Sample Data Playground record, hard-deletable via /sample-data — never set on a real order
  created_by              BIGINT UNSIGNED NULL,
  created_at              TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (client_id) REFERENCES clients(id),
  FOREIGN KEY (payment_preset_id) REFERENCES payment_presets(id),
  FOREIGN KEY (payment_terms_approved_by) REFERENCES users(id),
  FOREIGN KEY (incoterm_id) REFERENCES incoterms(id),
  FOREIGN KEY (port_of_loading_id) REFERENCES ports(id),
  FOREIGN KEY (port_of_discharge_id) REFERENCES ports(id),
  FOREIGN KEY (currency_id) REFERENCES currencies(id),
  FOREIGN KEY (current_stage_id) REFERENCES stages_master(id),
  UNIQUE KEY uq_client_sequence (client_id, sequence_no)
) ENGINE=InnoDB;

-- Added 2026-10-24 (see docs/migrations/2026-10-24c-order-multi-assignee.sql);
-- supersedes an earlier single-column orders.assigned_to (2026-10-24b).
-- Which staff can see an order at all — in the list, Kanban board, and
-- detail page — visibility-only, never consulted by the stage-gate/
-- permission system that decides who may act on a step. An order can
-- have 0, 1, or more assignees (e.g. an Export Executive on office work
-- and a Logistics Executive on CHA/factory work, concurrently, on the
-- SAME order) — deliberately not two fixed role-based slots, so a third
-- specialist type never needs another migration. The creator becomes
-- the order's first assignee at creation; changeable afterward only by
-- a holder of assign_order_owner (Admin/MD/ED). Composite primary key
-- doubles as the uniqueness guard (can't assign the same user twice) —
-- a pure membership table, unlike document_reviews below, which tracks
-- a per-row review status.
CREATE TABLE order_assignees (
  order_id    BIGINT UNSIGNED NOT NULL,
  user_id     BIGINT UNSIGNED NOT NULL,
  assigned_by BIGINT UNSIGNED NULL,
  assigned_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (order_id, user_id),
  FOREIGN KEY (order_id) REFERENCES orders(id),
  FOREIGN KEY (user_id) REFERENCES users(id),
  FOREIGN KEY (assigned_by) REFERENCES users(id)
) ENGINE=InnoDB;

CREATE INDEX idx_order_assignees_user ON order_assignees (user_id);

CREATE TABLE order_stages (
  id                BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  order_id          BIGINT UNSIGNED NOT NULL,
  stage_id          BIGINT UNSIGNED NOT NULL,
  status            ENUM('locked','unlocked','in_progress','gate_passed','skipped') NOT NULL DEFAULT 'locked',
  unlocked_at       TIMESTAMP NULL,
  gate_passed_at    TIMESTAMP NULL,
  gate_passed_by    BIGINT UNSIGNED NULL,
  skip_reason       VARCHAR(255) NULL,   -- e.g. 'FOB — freight stage auto-skipped'
  is_locked_data    TINYINT(1) NOT NULL DEFAULT 0,
  FOREIGN KEY (order_id) REFERENCES orders(id),
  FOREIGN KEY (stage_id) REFERENCES stages_master(id),
  UNIQUE KEY uq_order_stage (order_id, stage_id)
) ENGINE=InnoDB;

CREATE TABLE order_products (
  id            BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  order_id      BIGINT UNSIGNED NOT NULL,
  line_no       INT NOT NULL,
  line_type     ENUM('goods','service','charge') NOT NULL DEFAULT 'goods', -- D-215: a service line has a SAC code and its own Export Service Invoice
  product_id    BIGINT UNSIGNED NULL,
  description   VARCHAR(500) NOT NULL,
  material      VARCHAR(150) NULL,
  finish        VARCHAR(150) NULL,
  dimensions    VARCHAR(150) NULL,
  quantity      DECIMAL(14,3) NULL,          -- nullable/TBC allowed at Stage 1
  quantity_is_tbc TINYINT(1) NOT NULL DEFAULT 0,
  unit          VARCHAR(20) NULL,
  unit_price    DECIMAL(14,2) NULL,
  fob_value     DECIMAL(14,2) NULL,
  hs_code       VARCHAR(20) NOT NULL DEFAULT '68029300', -- D-385 (migration 2026-11-18a): was '6802.93'
  sac_code      VARCHAR(10) NULL,
  category_id   BIGINT UNSIGNED NULL,
  attribute_values TEXT NULL,
  is_active     TINYINT(1) NOT NULL DEFAULT 1,
  FOREIGN KEY (order_id) REFERENCES orders(id),
  FOREIGN KEY (product_id) REFERENCES products(id)
) ENGINE=InnoDB;

CREATE TABLE order_payment_status (
  id                          BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  order_id                    BIGINT UNSIGNED NOT NULL UNIQUE,
  advance_amount              DECIMAL(14,2) NULL,
  advance_remittance_received_at TIMESTAMP NULL,
  advance_cleared_at          TIMESTAMP NULL,
  advance_cleared_by          BIGINT UNSIGNED NULL,
  freight_amount              DECIMAL(14,2) NULL,
  freight_remittance_received_at TIMESTAMP NULL,
  freight_cleared_at          TIMESTAMP NULL,
  freight_cleared_by          BIGINT UNSIGNED NULL,
  balance_amount              DECIMAL(14,2) NULL,
  balance_remittance_received_at TIMESTAMP NULL,
  balance_cleared_at          TIMESTAMP NULL,
  balance_cleared_by          BIGINT UNSIGNED NULL,
  balance_due_date            DATE NULL,     -- computed: BL date + balance_days (option B) or shipment-readiness + balance_days (option A)
  followup_sent_at            TIMESTAMP NULL,
  escalated_to_md_at          TIMESTAMP NULL,

  -- CA / Accounting module (Phase 1) — every order here is quoted and
  -- settled in a foreign currency only; for Indian accounting/GST/RBI
  -- purposes the actual INR amount credited to the bank must also be on
  -- record. Captured as a deliberately separate, permission-gated action
  -- from "Mark Cleared" (which stays gated on manage_orders, since
  -- whoever confirms the bank credit isn't necessarily an accounts
  -- person) rather than a required field on that same form — but the
  -- expectation, per SOP, is that it's entered the same day the leg is
  -- cleared, before the day's exchange rate is forgotten. Recording it
  -- later than that reintroduces exactly the forex-drift mismatch this
  -- column exists to prevent.
  advance_inr_actual              DECIMAL(14,2) NULL,
  advance_inr_actual_recorded_at  TIMESTAMP NULL,
  advance_inr_actual_recorded_by  BIGINT UNSIGNED NULL,
  balance_inr_actual              DECIMAL(14,2) NULL,
  balance_inr_actual_recorded_at  TIMESTAMP NULL,
  balance_inr_actual_recorded_by  BIGINT UNSIGNED NULL,
  freight_inr_actual              DECIMAL(14,2) NULL,
  freight_inr_actual_recorded_at  TIMESTAMP NULL,
  freight_inr_actual_recorded_by  BIGINT UNSIGNED NULL,

  -- CA / Accounting module (Phase 2). assumed_exchange_rate is the
  -- INR-per-unit-foreign-currency rate booked for this order (entered
  -- once, by whoever holds inr_actual_edit — typically at PI/quotation
  -- stage) purely so the register can show a forex gain/loss per leg
  -- (inr_actual - foreign_amount * assumed_exchange_rate) once the real
  -- INR actual is recorded — it is never used to derive the INR actual
  -- itself, which always comes from the bank-confirmed figure. The
  -- *_firc_reference/_firc_received_at pair per leg records the bank's
  -- Foreign Inward Remittance Certificate / RBI eBRC reference for that
  -- settlement, so a CA can see which realizations still lack proof.
  assumed_exchange_rate           DECIMAL(10,4) NULL,
  assumed_exchange_rate_set_at    TIMESTAMP NULL,
  assumed_exchange_rate_set_by    BIGINT UNSIGNED NULL,
  advance_firc_reference          VARCHAR(100) NULL,
  advance_firc_received_at        DATE NULL,
  balance_firc_reference          VARCHAR(100) NULL,
  balance_firc_received_at        DATE NULL,
  freight_firc_reference          VARCHAR(100) NULL,
  freight_firc_received_at        DATE NULL,

  -- CA / Accounting module (Phase 3) — set once a leg's INR actual has
  -- been successfully pushed to Zoho Books as a Customer Payment
  -- (zoho_reference holds that payment's Zoho-side id). NULL means either
  -- never attempted, or attempted and failed — see zoho_sync_log for
  -- which, and why.
  advance_zoho_synced_at          TIMESTAMP NULL,
  advance_zoho_reference          VARCHAR(100) NULL,
  balance_zoho_synced_at          TIMESTAMP NULL,
  balance_zoho_reference          VARCHAR(100) NULL,
  freight_zoho_synced_at          TIMESTAMP NULL,
  freight_zoho_reference          VARCHAR(100) NULL,

  FOREIGN KEY (order_id) REFERENCES orders(id)
) ENGINE=InnoDB;

CREATE TABLE order_production (
  id                                BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  order_id                          BIGINT UNSIGNED NOT NULL UNIQUE,
  supplier_id                       BIGINT UNSIGNED NULL,
  production_start_date             DATE NULL,
  expected_completion_date          DATE NULL,
  production_complete_confirmed_at  TIMESTAMP NULL,
  production_complete_confirmed_by  BIGINT UNSIGNED NULL,
  FOREIGN KEY (order_id) REFERENCES orders(id),
  FOREIGN KEY (supplier_id) REFERENCES suppliers(id)) ENGINE=InnoDB;

CREATE TABLE order_supplier_po (
  id                            BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  order_id                      BIGINT UNSIGNED NOT NULL,
  supplier_id                   BIGINT UNSIGNED NOT NULL,   -- traceability only, see 90-item backlog "standalone order" follow-on below — never read for document content
  -- 90-item backlog "standalone order" follow-on: the supplier's own
  -- identity details, snapshotted once (OrderSupplierPoRepository's
  -- resolveSupplierSnapshot()) when this Supplier PO is created — never
  -- re-read from `suppliers` again, same reasoning as the orders table's
  -- own incoterm/currency/port/preset snapshot above.
  supplier_legal_name           VARCHAR(255) NULL,
  supplier_address               TEXT NULL,
  supplier_gstin                 VARCHAR(20) NULL,
  supplier_pan                   VARCHAR(20) NULL,
  supplier_contact_person        VARCHAR(150) NULL,
  supplier_phone                 VARCHAR(30) NULL,
  supplier_type                  VARCHAR(50) NULL,
  supplier_po_reference         VARCHAR(60) NOT NULL,   -- SC/SPO/YYYY/DDMMNNN
  material_stone_type           VARCHAR(150) NULL,
  grade                         VARCHAR(50) NOT NULL DEFAULT 'Grade A',
  surface_finish                VARCHAR(150) NULL,
  dimensions                    VARCHAR(150) NULL,
  dimensional_tolerance         VARCHAR(100) NULL,
  quantity                      DECIMAL(14,3) NULL,
  unit                          VARCHAR(20) NULL,
  colour_reference              VARCHAR(150) NULL,
  special_requirements          VARCHAR(255) NULL,
  unit_price_inr                DECIMAL(14,2) NULL,
  basic_value_inr               DECIMAL(14,2) NULL,
  gst_rate_pct                  DECIMAL(5,2) NULL,
  gst_amount_inr                DECIMAL(14,2) NULL,
  total_payable_inr             DECIMAL(14,2) NULL,
  advance_pct                   DECIMAL(5,2) NULL,
  advance_amount_inr            DECIMAL(14,2) NULL,
  balance_amount_inr            DECIMAL(14,2) NULL,
  delivery_location              VARCHAR(255) NULL,
  required_delivery_date         DATE NULL,
  delivery_confirmation_due_date DATE NULL,
  packing_requirement            VARCHAR(255) NULL,
  -- Owner request (2026-10-26, t4): Step 7c Supplier Action Link (sha256
  -- hash + encrypted copy, like orders.buyer_action_token_*) and the
  -- "supplier did not acknowledge" skip.
  supplier_action_token_hash       CHAR(64) NULL,
  supplier_action_token_plain      TEXT NULL,
  supplier_action_token_expires_at DATETIME NULL,
  ack_skipped_at                   DATETIME NULL,
  ack_skipped_by                   BIGINT UNSIGNED NULL,
  ack_skip_reason                  VARCHAR(500) NULL,
  status                         ENUM('draft','issued','signed','delivered','rejected','closed') NOT NULL DEFAULT 'draft',
  created_at                     TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (order_id) REFERENCES orders(id),
  FOREIGN KEY (supplier_id) REFERENCES suppliers(id),
  INDEX idx_supplier_po_action_token (supplier_action_token_hash)
) ENGINE=InnoDB;

CREATE TABLE order_packing (
  id                             BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  order_id                       BIGINT UNSIGNED NOT NULL UNIQUE,
  actual_quantity_packed         DECIMAL(14,3) NULL,
  actual_quantity_unit           VARCHAR(50) NULL,   -- from dropdown_options('unit'); defaults to the order's own product unit when comparable, same list PI/product lines use
  crate_count                   INT NULL,
  total_net_weight_kg            DECIMAL(14,2) NULL,
  total_gross_weight_kg          DECIMAL(14,2) NULL,
  total_cbm                     DECIMAL(10,3) NULL,
  fumigation_cert_file_id        BIGINT UNSIGNED NULL,   -- FK added after file_store table
  packing_date                   DATE NULL,
  shortfall_pct                  DECIMAL(5,2) NULL,
  shortfall_notice_recorded_at   TIMESTAMP NULL,          -- buyer notified in writing, recorded
  buyer_approval_file_id         BIGINT UNSIGNED NULL,    -- required if shortfall > tolerance
  packing_complete_confirmed_at  TIMESTAMP NULL,
  packing_complete_confirmed_by  BIGINT UNSIGNED NULL,
  FOREIGN KEY (order_id) REFERENCES orders(id)
) ENGINE=InnoDB;

CREATE TABLE order_crates (
  id                    BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  order_id              BIGINT UNSIGNED NOT NULL,
  crate_no              VARCHAR(20) NOT NULL,   -- 'C-001/010'
  marks_numbers         VARCHAR(500) NULL,
  product_description   VARCHAR(500) NULL,
  dimensions_lwh_cm     VARCHAR(100) NULL,
  pcs                   DECIMAL(10,2) NULL,
  net_weight_kg         DECIMAL(10,2) NULL,
  gross_weight_kg       DECIMAL(10,2) NULL,
  cbm                   DECIMAL(10,4) NULL,
  hs_code               VARCHAR(20) NULL,
  FOREIGN KEY (order_id) REFERENCES orders(id)
) ENGINE=InnoDB;

CREATE TABLE order_freight (
  id                        BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  order_id                  BIGINT UNSIGNED NOT NULL UNIQUE,
  confirmed_freight_rate    DECIMAL(14,2) NULL,
  insurance_amount          DECIMAL(14,2) NULL,
  freight_forwarder_name    VARCHAR(255) NULL,
  freight_forwarder_contact VARCHAR(255) NULL,
  freight_forwarder_partner_id BIGINT UNSIGNED NULL,  -- owner request 2026-10-27: the partner picked from the Logistics Partners directory
  gst_treatment             ENUM('NIL','IGST_18') NULL,
  fdn_document_id           BIGINT UNSIGNED NULL,  -- FK added after documents table
  freight_cleared_at        TIMESTAMP NULL,
  freight_cleared_by        BIGINT UNSIGNED NULL,
  FOREIGN KEY (order_id) REFERENCES orders(id)
) ENGINE=InnoDB;

CREATE TABLE order_shipping (
  id                        BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  order_id                  BIGINT UNSIGNED NOT NULL UNIQUE,
  shipping_line             VARCHAR(150) NULL,
  vessel_name               VARCHAR(150) NULL,
  voyage_number             VARCHAR(50) NULL,
  etd                       DATE NULL,
  eta                       DATE NULL,
  container_type            VARCHAR(50) NULL,
  container_count           INT UNSIGNED NULL,   -- how many containers this shipment uses — distinct from container_no, which may list more than one
  container_no              VARCHAR(50) NULL,
  seal_no                   VARCHAR(50) NULL,
  bl_number                 VARCHAR(60) NULL,
  bl_date                   DATE NULL,
  bl_copy_file_id           BIGINT UNSIGNED NULL,   -- the actual scanned Bill of Lading, uploaded alongside bl_number/bl_date once the shipping line issues it (distinct from draft_bl_file_id below, which is an earlier pre-issuance draft for review)
  draft_bl_file_id          BIGINT UNSIGNED NULL,
  draft_bl_uploaded_at      TIMESTAMP NULL,
  draft_bl_approved_at      TIMESTAMP NULL,
  draft_bl_approved_by      BIGINT UNSIGNED NULL,
  bl_originals_received_at  TIMESTAMP NULL,
  bl_originals_received_count INT NULL,
  bl_endorsed_at            TIMESTAMP NULL,
  bl_endorsed_by            BIGINT UNSIGNED NULL,
  scanned_bl_sent_to_buyer_at   TIMESTAMP NULL,
  scanned_bl_sent_to_accounts_at TIMESTAMP NULL,
  courier_tracking_number   VARCHAR(100) NULL,
  courier_sent_at           TIMESTAMP NULL,
  FOREIGN KEY (order_id) REFERENCES orders(id)
) ENGINE=InnoDB;

CREATE TABLE order_annexure_products (
  id                    BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  order_id              BIGINT UNSIGNED NOT NULL,
  product_id            BIGINT UNSIGNED NULL,
  product_code          VARCHAR(50) NULL,
  name                  VARCHAR(255) NOT NULL,
  description           TEXT NULL,
  dimensions            VARCHAR(150) NULL,
  finish                VARCHAR(150) NULL,
  components            TEXT NULL,
  technical_notes       TEXT NULL,
  sort_order            INT NOT NULL DEFAULT 0,
  FOREIGN KEY (order_id) REFERENCES orders(id),
  FOREIGN KEY (product_id) REFERENCES products(id)
) ENGINE=InnoDB;

CREATE TABLE product_images (
  id            BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  product_id    BIGINT UNSIGNED NOT NULL,
  file_id       BIGINT UNSIGNED NOT NULL,  -- FK added after file_store table
  sort_order    INT NOT NULL DEFAULT 0,
  FOREIGN KEY (product_id) REFERENCES products(id)
) ENGINE=InnoDB;

CREATE TABLE order_annexure_images (
  id                          BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  order_annexure_product_id  BIGINT UNSIGNED NOT NULL,
  file_id                    BIGINT UNSIGNED NOT NULL,
  sort_order                 INT NOT NULL DEFAULT 0,
  FOREIGN KEY (order_annexure_product_id) REFERENCES order_annexure_products(id)
) ENGINE=InnoDB;

-- ================================================================
-- SECTION F — DOCUMENTS (Spec Section 4, 9)
-- ================================================================

CREATE TABLE documents (
  id                    BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  order_id              BIGINT UNSIGNED NULL,          -- NULL for non-order internal docs (SOPs, StageGate, WallRef)
  document_type_id      BIGINT UNSIGNED NOT NULL,
  document_reference    VARCHAR(60) NULL,               -- NULL for ref-less docs (Annexure A, SOPs)
  revision_number       INT NOT NULL DEFAULT 0,
  status                ENUM('draft','in_review','approved','sent','superseded') NOT NULL DEFAULT 'draft',
  generated_at          TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  generated_by          BIGINT UNSIGNED NULL,
  docx_file_id          BIGINT UNSIGNED NULL,
  pdf_file_id           BIGINT UNSIGNED NULL,
  is_locked             TINYINT(1) NOT NULL DEFAULT 0,
  FOREIGN KEY (order_id) REFERENCES orders(id),
  FOREIGN KEY (document_type_id) REFERENCES document_types(id)
) ENGINE=InnoDB;

ALTER TABLE watermark_settings
  ADD CONSTRAINT fk_ws_document FOREIGN KEY (document_id) REFERENCES documents(id);
ALTER TABLE order_freight
  ADD CONSTRAINT fk_of_fdn_doc FOREIGN KEY (fdn_document_id) REFERENCES documents(id);

CREATE TABLE document_revisions (
  id                BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  document_id       BIGINT UNSIGNED NOT NULL,
  revision_number   INT NOT NULL,
  reason_for_revision VARCHAR(500) NULL,
  data_snapshot     JSON NULL,             -- full field values used to generate this revision — immutable history
  docx_file_id      BIGINT UNSIGNED NULL,
  pdf_file_id       BIGINT UNSIGNED NULL,
  created_by        BIGINT UNSIGNED NULL,
  created_at        TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  is_current        TINYINT(1) NOT NULL DEFAULT 1,
  FOREIGN KEY (document_id) REFERENCES documents(id),
  UNIQUE KEY uq_doc_rev (document_id, revision_number)
) ENGINE=InnoDB;

CREATE TABLE document_reviews (
  id            BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  document_id   BIGINT UNSIGNED NOT NULL,
  reviewer_id   BIGINT UNSIGNED NOT NULL,
  status        ENUM('pending','approved','rejected') NOT NULL DEFAULT 'pending',
  comments      TEXT NULL,
  reviewed_at   TIMESTAMP NULL,
  assigned_at   TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (document_id) REFERENCES documents(id),
  FOREIGN KEY (reviewer_id) REFERENCES users(id)
) ENGINE=InnoDB;

CREATE TABLE document_cross_verifications (
  id            BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  document_id   BIGINT UNSIGNED NOT NULL,
  verified_by   BIGINT UNSIGNED NOT NULL,
  result        ENUM('pass','fail') NOT NULL,
  comments      TEXT NULL,
  verified_at   TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (document_id) REFERENCES documents(id),
  FOREIGN KEY (verified_by) REFERENCES users(id)
) ENGINE=InnoDB;

CREATE TABLE amendments (
  id                    BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  amendment_reference   VARCHAR(60) NOT NULL UNIQUE,  -- SC/AMD/YYYY/DDMMNNN — never on buyer-facing docs
  order_id              BIGINT UNSIGNED NOT NULL,
  reason                TEXT NOT NULL,
  requested_by          ENUM('importer','exporter') NOT NULL,
  md_approved_by        BIGINT UNSIGNED NULL,
  md_approved_at        TIMESTAMP NULL,
  original_terms_snapshot JSON NOT NULL,   -- copied character-for-character from the PI at time of amendment
  amended_advance_pct   DECIMAL(5,2) NULL,
  amended_advance_amount DECIMAL(14,2) NULL,
  amended_balance_terms  VARCHAR(500) NULL,   -- free-text prose for the AMD legal document's Section 4 only
  amended_balance_trigger_option ENUM('A_BEFORE_SHIPMENT','B_AGAINST_BL') NULL,  -- structured value that actually drives future PI/CI rendering
  amended_balance_days   INT NULL,
  amended_balance_amount DECIMAL(14,2) NULL,
  effective_from        DATE NULL,
  signed_copy_file_id   BIGINT UNSIGNED NULL,
  document_id           BIGINT UNSIGNED NULL,   -- the generated SC/AMD document record
  status                ENUM('pending','md_approved','signed','active','rejected') NOT NULL DEFAULT 'pending',
  created_by            BIGINT UNSIGNED NULL,   -- QA-5 maker-checker: the staff user who filed this request — approveByMd() refuses to let this same user MD-approve their own request (unless Super Admin / manage_permissions)
  created_at            TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (order_id) REFERENCES orders(id),
  FOREIGN KEY (document_id) REFERENCES documents(id),
  FOREIGN KEY (created_by) REFERENCES users(id)
) ENGINE=InnoDB;

ALTER TABLE orders
  ADD CONSTRAINT fk_orders_active_amendment FOREIGN KEY (active_amendment_id) REFERENCES amendments(id);

-- ================================================================
-- SECTION G — FILES (Spec Section 3)
-- ================================================================

CREATE TABLE file_store (
  id                  BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  client_id           BIGINT UNSIGNED NULL,
  order_id            BIGINT UNSIGNED NULL,
  stage_id            BIGINT UNSIGNED NULL,
  file_origin         ENUM('GENERATED_AUTO','GENERATED_MANUAL','RECEIVED') NOT NULL,
  received_from       VARCHAR(50) NULL,     -- Buyer/CHA/Shipping Line/Supplier/Bank/Government Authority/Internal/Other
  document_type_label VARCHAR(100) NULL,    -- confirmation-popup dropdown value, not FK to document_types
                                             -- (covers "Payment Remittance", "Signed Buyer PO", etc. — non-generated artifacts)
  generation_method   VARCHAR(50) NULL,
  linked_document_id  BIGINT UNSIGNED NULL,
  sent_to_client      TINYINT(1) NOT NULL DEFAULT 0,
  sent_at             TIMESTAMP NULL,
  internal_only       TINYINT(1) NOT NULL DEFAULT 0,
  server_path         VARCHAR(500) NOT NULL,
  uuid_filename       VARCHAR(255) NOT NULL,
  original_filename   VARCHAR(255) NOT NULL,
  file_size_bytes     BIGINT UNSIGNED NOT NULL,
  mime_type           VARCHAR(100) NULL,
  notes               TEXT NULL,
  uploaded_by         BIGINT UNSIGNED NULL,
  uploaded_at         TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  is_active           TINYINT(1) NOT NULL DEFAULT 1,   -- soft delete only — never hard delete
  removed_at          TIMESTAMP NULL,                  -- owner points 5/8/9 (2 Nov 2026): set when Admin → Document copies clean-up deleted the file itself
  removed_reason      VARCHAR(255) NULL,
  FOREIGN KEY (client_id) REFERENCES clients(id),
  FOREIGN KEY (order_id) REFERENCES orders(id),
  FOREIGN KEY (stage_id) REFERENCES stages_master(id),
  FOREIGN KEY (linked_document_id) REFERENCES documents(id)
) ENGINE=InnoDB;

ALTER TABLE documents
  ADD CONSTRAINT fk_doc_docx FOREIGN KEY (docx_file_id) REFERENCES file_store(id),
  ADD CONSTRAINT fk_doc_pdf  FOREIGN KEY (pdf_file_id)  REFERENCES file_store(id);
ALTER TABLE document_revisions
  ADD CONSTRAINT fk_dr_docx FOREIGN KEY (docx_file_id) REFERENCES file_store(id),
  ADD CONSTRAINT fk_dr_pdf  FOREIGN KEY (pdf_file_id)  REFERENCES file_store(id);
ALTER TABLE order_packing
  ADD CONSTRAINT fk_op_fumigation FOREIGN KEY (fumigation_cert_file_id) REFERENCES file_store(id),
  ADD CONSTRAINT fk_op_buyer_approval FOREIGN KEY (buyer_approval_file_id) REFERENCES file_store(id);
ALTER TABLE order_shipping
  ADD CONSTRAINT fk_os_bl_copy FOREIGN KEY (bl_copy_file_id) REFERENCES file_store(id),
  ADD CONSTRAINT fk_os_draft_bl FOREIGN KEY (draft_bl_file_id) REFERENCES file_store(id);
ALTER TABLE amendments
  ADD CONSTRAINT fk_amd_signed FOREIGN KEY (signed_copy_file_id) REFERENCES file_store(id);
ALTER TABLE product_images
  ADD CONSTRAINT fk_pi_file FOREIGN KEY (file_id) REFERENCES file_store(id);
ALTER TABLE order_annexure_images
  ADD CONSTRAINT fk_oai_file FOREIGN KEY (file_id) REFERENCES file_store(id);

-- ================================================================
-- SECTION H — EMAIL / NOTIFICATIONS (Spec Section 10)
-- ================================================================

CREATE TABLE email_log (
  id                BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  order_id          BIGINT UNSIGNED NULL,
  document_id       BIGINT UNSIGNED NULL,
  template_key      VARCHAR(100) NULL,
  recipient_email   VARCHAR(190) NOT NULL,
  subject           VARCHAR(255) NOT NULL,
  body_snapshot     TEXT NOT NULL,
  scheduled_at      TIMESTAMP NULL,
  sent_at           TIMESTAMP NULL,
  status            ENUM('pending_approval','approved','sending','rejected','sent','failed','cancelled') NOT NULL DEFAULT 'pending_approval',  -- 'sending' (QA-5 EML-06): transient atomic-claim state so two overlapping dispatch runs can't both send the same row
  requested_by      BIGINT UNSIGNED NULL,
  approved_by       BIGINT UNSIGNED NULL,
  approved_at       TIMESTAMP NULL,
  rejection_reason  VARCHAR(500) NULL,
  cancelled_by      BIGINT UNSIGNED NULL,
  cancelled_at      TIMESTAMP NULL,
  cancellation_reason VARCHAR(500) NULL,
  created_at        TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (order_id) REFERENCES orders(id),
  FOREIGN KEY (document_id) REFERENCES documents(id)
) ENGINE=InnoDB;

CREATE TABLE notifications (
  id                BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id           BIGINT UNSIGNED NULL,
  role_id           BIGINT UNSIGNED NULL,
  type              VARCHAR(100) NOT NULL,   -- 'review_assigned','balance_overdue','lut_expiry',...
  related_order_id  BIGINT UNSIGNED NULL,
  message           VARCHAR(500) NOT NULL,
  is_read           TINYINT(1) NOT NULL DEFAULT 0,
  created_at        TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (user_id) REFERENCES users(id),
  FOREIGN KEY (role_id) REFERENCES roles(id),
  FOREIGN KEY (related_order_id) REFERENCES orders(id)
) ENGINE=InnoDB;

-- ================================================================
-- SECTION I — DISPUTES (Spec Section 16)
-- ================================================================

CREATE TABLE disputes (
  id                  BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  order_id            BIGINT UNSIGNED NOT NULL,
  notice_date         DATE NOT NULL,
  from_party          VARCHAR(150) NULL,
  description         TEXT NOT NULL,
  assigned_to         BIGINT UNSIGNED NULL,
  response_due_date   DATE NULL,             -- notice_date + N working days (N from company_settings)
  status              VARCHAR(30) NOT NULL DEFAULT 'Open',  -- from dropdown_options('dispute_status')
  resolved_at         TIMESTAMP NULL,
  resolution_notes    TEXT NULL,
  created_at          TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (order_id) REFERENCES orders(id),
  FOREIGN KEY (assigned_to) REFERENCES users(id)
) ENGINE=InnoDB;

CREATE TABLE dispute_documents (
  id            BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  dispute_id    BIGINT UNSIGNED NOT NULL,
  file_id       BIGINT UNSIGNED NOT NULL,
  FOREIGN KEY (dispute_id) REFERENCES disputes(id),
  FOREIGN KEY (file_id) REFERENCES file_store(id)
) ENGINE=InnoDB;

-- ================================================================
-- SECTION J — AUDIT LOG (Spec Section 11, 13, 14 — immutable, no delete)
-- ================================================================

CREATE TABLE audit_log (
  id            BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id       BIGINT UNSIGNED NULL,
  action_type   VARCHAR(100) NOT NULL,   -- 'FIELD_EDIT','LOCK_OVERRIDE','DOCUMENT_GENERATED','LOGIN_FAILED',...
  entity_type   VARCHAR(100) NULL,        -- 'orders','clients','company_settings',...
  entity_id     BIGINT UNSIGNED NULL,
  field_name    VARCHAR(150) NULL,
  old_value     TEXT NULL,
  new_value     TEXT NULL,
  reason        VARCHAR(500) NULL,
  ip_address    VARCHAR(45) NULL,
  created_at    TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (user_id) REFERENCES users(id),
  INDEX idx_audit_entity (entity_type, entity_id),
  INDEX idx_audit_time (created_at)
  -- No update/delete grants at the application DB-user level for this table.
) ENGINE=InnoDB;

-- CA / Accounting module (Phase 3) — Zoho Books sync keeps its own
-- audit/error log, independent of audit_log above, per the module's own
-- brief ("that sync will maintain his own audit/error logs
-- independently"). Every sync attempt (manual button or scheduled cron),
-- success or failure, writes exactly one row here.
CREATE TABLE zoho_sync_log (
  id                    BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  sync_type             VARCHAR(50) NOT NULL,             -- 'revenue_payment' (Phase 3); other sync types land here as later phases add them
  entity_type           VARCHAR(50) NULL,                 -- 'order_payment_status'
  entity_id             BIGINT UNSIGNED NULL,              -- order_id
  leg                   VARCHAR(20) NULL,                  -- 'advance' | 'balance' | 'freight'
  status                ENUM('success','error','skipped') NOT NULL,
  zoho_reference        VARCHAR(100) NULL,                 -- the Zoho-side id created, on success
  message               TEXT NULL,                         -- human-readable outcome or error detail
  triggered_by          ENUM('manual','scheduled') NOT NULL,
  triggered_by_user_id  BIGINT UNSIGNED NULL,               -- set for 'manual', NULL for 'scheduled'
  created_at            TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (triggered_by_user_id) REFERENCES users(id),
  INDEX idx_zoho_sync_entity (entity_type, entity_id),
  INDEX idx_zoho_sync_time (created_at)
) ENGINE=InnoDB;

-- CA / Accounting module (Phase 4) — expenses, imported one-way from Zoho
-- Books (the reverse direction of Phase 3's revenue push, per the module's
-- own brief: "we may give salary to employees, pay to supplier/travel
-- expenses etc... from zoho we will export and in our system, we will
-- import"). No manual expense entry here by design — Zoho Books stays the
-- one place expenses are actually entered; this is a read-only mirror for
-- CA/reconciliation reporting. zoho_expense_id is the dedup key: an
-- import run never re-inserts a row it has already pulled.
CREATE TABLE ca_expenses (
  id                  BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  zoho_expense_id     VARCHAR(50) NOT NULL UNIQUE,
  category            VARCHAR(150) NOT NULL,       -- Zoho Books' own expense account/category name, not a locally re-invented taxonomy
  description         VARCHAR(500) NULL,
  vendor_name         VARCHAR(255) NULL,
  amount              DECIMAL(14,2) NOT NULL,
  currency_code       VARCHAR(10) NOT NULL DEFAULT 'INR',
  expense_date        DATE NOT NULL,
  is_tds_applicable   TINYINT(1) NOT NULL DEFAULT 0,  -- set locally after import (Zoho Books' own TDS fields aren't assumed present) — see ca-04-expenses.md
  tds_amount          DECIMAL(14,2) NULL,
  tds_set_by          BIGINT UNSIGNED NULL,
  tds_set_at          TIMESTAMP NULL,
  imported_at         TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (tds_set_by) REFERENCES users(id),
  INDEX idx_ca_expenses_date (expense_date)
) ENGINE=InnoDB;

-- CA / Accounting module (Phase 5) — bank statement reconciliation
-- (Section 14 of the module brief: revenue + expenses should reconcile
-- against the real bank statement's credit/debit entries). Lines are
-- imported from a CSV/Excel export of the bank statement (chosen over
-- manual entry or a live bank API — see ca-05-bank-reconciliation.md) and
-- then matched, one at a time, to either a settlement leg (revenue) or a
-- ca_expenses row (expense). line_hash de-dupes across repeat uploads of
-- overlapping date ranges — the same statement line uploaded twice is
-- never inserted twice. A line matches at most one of the two pairs
-- below; enforcing "at most one" is the application's job, not a DB
-- constraint, same judgment call as elsewhere in this schema.
CREATE TABLE ca_bank_statement_lines (
  id                  BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  line_hash           CHAR(64) NOT NULL UNIQUE,   -- sha256(date|description|reference|credit|debit)
  transaction_date    DATE NOT NULL,
  description         VARCHAR(500) NULL,
  reference           VARCHAR(200) NULL,
  credit_amount       DECIMAL(14,2) NULL,
  debit_amount        DECIMAL(14,2) NULL,
  matched_order_id    BIGINT UNSIGNED NULL,        -- + matched_leg together = a revenue match
  matched_leg         VARCHAR(20) NULL,             -- 'advance' | 'balance' | 'freight'
  matched_expense_id  BIGINT UNSIGNED NULL,         -- an expense match
  matched_by          BIGINT UNSIGNED NULL,
  matched_at          TIMESTAMP NULL,
  imported_by         BIGINT UNSIGNED NULL,
  imported_at         TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (matched_order_id) REFERENCES orders(id),
  FOREIGN KEY (matched_expense_id) REFERENCES ca_expenses(id),
  FOREIGN KEY (matched_by) REFERENCES users(id),
  FOREIGN KEY (imported_by) REFERENCES users(id),
  INDEX idx_ca_bank_lines_date (transaction_date)
) ENGINE=InnoDB;

-- CA / Accounting module (Phase 6) — year-end financial year lock. A row
-- with unlocked_at IS NULL means that financial_year is currently locked;
-- unlocking stamps this row rather than deleting it, and re-locking the
-- same year inserts a fresh row, so the full lock/unlock history for every
-- year is always on record (append-only, like zoho_sync_log).
CREATE TABLE ca_fy_locks (
  id            BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  financial_year VARCHAR(7) NOT NULL,   -- e.g. '2025-26'
  locked_at     TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  locked_by     BIGINT UNSIGNED NOT NULL,
  unlocked_at   TIMESTAMP NULL,
  unlocked_by   BIGINT UNSIGNED NULL,
  unlock_reason VARCHAR(500) NULL,
  FOREIGN KEY (locked_by) REFERENCES users(id),
  FOREIGN KEY (unlocked_by) REFERENCES users(id),
  INDEX idx_ca_fy_locks_fy (financial_year)
) ENGINE=InnoDB;

-- CA / Accounting module (Phase 8) — government export benefit/incentive
-- claims (RODTEP and any other scheme Admin adds to
-- dropdown_options('export_benefit_scheme') — Duty Drawback, RoSCTL, etc.).
-- Unlike ca_expenses (money going out, imported one-way from Zoho Books),
-- this is money OWED TO the company by the government, entered locally —
-- there is no Zoho Books equivalent to sync from, since these schemes are
-- claimed via ICEGATE/DGFT against a shipping bill, not booked as a normal
-- accounting expense. order_id is nullable: a claim is almost always tied
-- to one export order/shipping bill, but "other benefits" occasionally
-- apply at a consignment level spanning normal business records this app
-- doesn't otherwise track. received_amount is separate from claimed_amount
-- because DGFT/Customs frequently pays out a different (usually lower)
-- amount than what was claimed after their own scrutiny.
CREATE TABLE ca_export_benefits (
  id                BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  order_id          BIGINT UNSIGNED NULL,
  scheme_name       VARCHAR(150) NOT NULL,   -- from dropdown_options('export_benefit_scheme'), e.g. 'RODTEP'
  reference_number  VARCHAR(100) NULL,       -- shipping bill / scroll number the claim is filed against
  claimed_amount    DECIMAL(14,2) NOT NULL,
  claimed_at        DATE NOT NULL,
  received_amount   DECIMAL(14,2) NULL,
  received_at       DATE NULL,
  currency_code     VARCHAR(10) NOT NULL DEFAULT 'INR',
  notes             VARCHAR(500) NULL,
  recorded_by       BIGINT UNSIGNED NOT NULL,
  created_at        TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (order_id) REFERENCES orders(id),
  FOREIGN KEY (recorded_by) REFERENCES users(id),
  INDEX idx_ca_export_benefits_claimed_at (claimed_at)
) ENGINE=InnoDB;

-- Always-materialized eligibility decision per order per scheme —
-- separate from ca_export_benefits above, which represents "a real
-- claim" (NOT NULL amount/date) and is only written once staff actually
-- submit one. A missing ca_export_benefits row is otherwise
-- indistinguishable from "forgotten"; this table exists so "not
-- eligible for this scheme" is always an explicit, real row (added
-- 2026-10-24d — see docs/migrations/2026-10-24d-order-export-benefit-
-- schemes.sql for the backfill of orders that predate this), same
-- pattern as order_compliance_tasks below.
CREATE TABLE order_export_benefit_schemes (
  order_id    BIGINT UNSIGNED NOT NULL,
  scheme_name VARCHAR(150) NOT NULL,   -- matches dropdown_options('export_benefit_scheme')
  status      ENUM('pending','eligible','not_eligible') NOT NULL DEFAULT 'pending',
  reason      VARCHAR(500) NULL,       -- required when status='not_eligible', same rule as order_compliance_tasks.skip_reason
  resolved_at TIMESTAMP NULL,
  resolved_by BIGINT UNSIGNED NULL,
  PRIMARY KEY (order_id, scheme_name),
  FOREIGN KEY (order_id) REFERENCES orders(id),
  FOREIGN KEY (resolved_by) REFERENCES users(id)
) ENGINE=InnoDB;

-- ================================================================
-- SECTION K — 2FA BACKUP CODES & SAVED REPORT DEFINITIONS
-- (Resolved 2026-09-18 — see ARCHITECTURE.md "Open questions", now closed)
-- ================================================================

CREATE TABLE two_fa_backup_codes (
  id            BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id       BIGINT UNSIGNED NOT NULL,
  code_hash     VARCHAR(255) NOT NULL,   -- one-time recovery code, hashed same as password_hash
  used_at       TIMESTAMP NULL,
  created_at    TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (user_id) REFERENCES users(id),
  INDEX idx_2fa_backup_user (user_id)
) ENGINE=InnoDB;

-- Owner decision D-265 (7 Nov 2026): "Remember this browser for N days" for staff
-- (Admin › Settings › Security › login_remember_browser_days, default 7 days since D-369; 0 = off).
-- The cookie carries selector.validator.signature; only a SHA-256 of the validator is
-- kept. A password change or reset bumps users.session_version and deletes the rows.
CREATE TABLE login_remembered_browsers (
  id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id         BIGINT UNSIGNED NOT NULL,
  selector        CHAR(24) NOT NULL,
  validator_hash  CHAR(64) NOT NULL,
  session_version INT NOT NULL DEFAULT 0,
  expires_at      DATETIME NOT NULL,
  created_at      TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  last_used_at    DATETIME NULL,
  UNIQUE KEY uq_login_remembered_selector (selector),
  INDEX idx_login_remembered_user (user_id),
  FOREIGN KEY (user_id) REFERENCES users(id)
) ENGINE=InnoDB;

CREATE TABLE report_definitions (
  id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name            VARCHAR(150) NOT NULL,           -- e.g. "Weekly Overdue — Tier 2"
  report_type     VARCHAR(50) NOT NULL,            -- 'orders','payments','clients','disputes',... (drives which base query runs)
  owner_user_id   BIGINT UNSIGNED NOT NULL,
  visibility      ENUM('private','shared') NOT NULL DEFAULT 'private',
  filters_json    JSON NOT NULL,                    -- saved filter criteria (stage, date range, tier, currency, status, ...)
  columns_json    JSON NOT NULL,                    -- saved column selection + order
  last_run_at     TIMESTAMP NULL,
  created_at      TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at      TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  FOREIGN KEY (owner_user_id) REFERENCES users(id),
  INDEX idx_report_owner (owner_user_id),
  INDEX idx_report_type (report_type)
) ENGINE=InnoDB;

-- ================================================================
-- SECTION L — PROTECTED FIELDS (peer-approved lock/unlock governance)
-- Added 2026-09-19. `is_protected` (see company_settings, tc_clauses,
-- payment_presets above) is one flag/mechanism reused across all three
-- tables: a protected row cannot be edited without the app-layer unlock
-- gesture (reason + explicit unlock + confirmation, all logged to
-- audit_log), and cannot be hard-deleted or blanked even via direct SQL —
-- the triggers below are the DB-level backstop for that second part.
-- Toggling is_protected itself is never done by a single admin acting
-- alone: it goes through this request/approve table, and a second,
-- different privileged user (permission manage_field_protection) must
-- approve before the flag actually flips — enforced in the app layer
-- (fieldProtectionController / FieldProtectionController), because a
-- database trigger cannot distinguish "who" issued a given UPDATE.
-- ================================================================

CREATE TABLE field_protection_requests (
  id                BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  table_name        VARCHAR(50) NOT NULL,    -- 'company_settings' | 'tc_clauses' | 'payment_presets'
  record_id         BIGINT UNSIGNED NOT NULL,
  record_label      VARCHAR(255) NOT NULL,   -- human-readable snapshot (setting_key / clause_title /
                                              -- preset_name) taken at request time, so the request stays
                                              -- readable even if the underlying row is later renamed
  requested_action  ENUM('lock','unlock') NOT NULL,
  reason            VARCHAR(500) NOT NULL,
  requested_by      BIGINT UNSIGNED NOT NULL,
  status            ENUM('pending','approved','rejected') NOT NULL DEFAULT 'pending',
  resolved_by       BIGINT UNSIGNED NULL,
  resolved_reason   VARCHAR(500) NULL,
  created_at        TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  resolved_at       TIMESTAMP NULL,
  FOREIGN KEY (requested_by) REFERENCES users(id),
  FOREIGN KEY (resolved_by) REFERENCES users(id),
  INDEX idx_fpr_status (status),
  INDEX idx_fpr_table_record (table_name, record_id)
) ENGINE=InnoDB;

SET FOREIGN_KEY_CHECKS = 1;

-- ---- DB-level backstop: block hard-delete and blanking of protected rows,
-- ---- independent of and beneath any application-layer bug. These fire
-- ---- regardless of which DB user issues the statement.
DELIMITER $$

CREATE TRIGGER trg_company_settings_bd BEFORE DELETE ON company_settings
FOR EACH ROW
BEGIN
  IF OLD.is_protected = 1 THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Cannot delete a protected company setting.';
  END IF;
END$$

CREATE TRIGGER trg_company_settings_bu BEFORE UPDATE ON company_settings
FOR EACH ROW
BEGIN
  IF OLD.is_protected = 1 AND (NEW.setting_value IS NULL OR NEW.setting_value = '') THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Cannot blank a protected company setting.';
  END IF;
END$$

CREATE TRIGGER trg_tc_clauses_bd BEFORE DELETE ON tc_clauses
FOR EACH ROW
BEGIN
  IF OLD.is_protected = 1 THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Cannot delete a protected T&C clause.';
  END IF;
END$$

CREATE TRIGGER trg_tc_clauses_bu BEFORE UPDATE ON tc_clauses
FOR EACH ROW
BEGIN
  IF OLD.is_protected = 1 AND (NEW.clause_text IS NULL OR NEW.clause_text = '' OR NEW.status = 'inactive') THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Cannot blank or deactivate a protected T&C clause.';
  END IF;
END$$

CREATE TRIGGER trg_payment_presets_bd BEFORE DELETE ON payment_presets
FOR EACH ROW
BEGIN
  IF OLD.is_protected = 1 THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Cannot delete a protected payment preset.';
  END IF;
END$$

CREATE TRIGGER trg_payment_presets_bu BEFORE UPDATE ON payment_presets
FOR EACH ROW
BEGIN
  IF OLD.is_protected = 1 AND NEW.is_active = 0 THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Cannot deactivate a protected payment preset.';
  END IF;
END$$

DELIMITER ;

-- ================================================================
-- SECTION M — SIGNATORIES & DESIGNATIONS (added 2026-09-20)
-- ================================================================
-- The company seal stays exactly as it was: a single shared company asset
-- in the existing `assets` table (asset_type='seal'), unchanged. What's new
-- here is per-signatory identity: more than one Director can exist, each
-- with their own signature image and their own personal designation seal
-- (confirmed real from the source Word documents — both are embossed
-- circular seals reading "DIRECTOR / <name>", distinct from the plain
-- company seal). Kept as a separate table rather than overloading `assets`
-- so the existing single-active-row-per-type semantics in
-- AssetRepository::replace() (logo/watermark/seal) are not
-- touched at all — this is purely additive.

CREATE TABLE designations (
  id          BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  title       VARCHAR(100) NOT NULL UNIQUE,   -- e.g. "Director", "Founder & Managing Director"
  is_active   TINYINT(1) NOT NULL DEFAULT 1,  -- deactivate, never hard-delete — a user/document may still reference it
  created_by  BIGINT UNSIGNED NULL,
  created_at  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

CREATE TABLE user_signature_assets (
  id                      BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id                 BIGINT UNSIGNED NOT NULL,
  asset_kind              ENUM('signature','designation_seal') NOT NULL,
  label                   VARCHAR(100) NOT NULL,   -- e.g. "Default", "Formal", lets one person hold several signature variants
  server_path             VARCHAR(500) NOT NULL,
  mime_type               VARCHAR(100) NULL,
  is_default_for_kind     TINYINT(1) NOT NULL DEFAULT 0,  -- which one of this user's own variants is their default
  is_active                TINYINT(1) NOT NULL DEFAULT 1,
  uploaded_by             BIGINT UNSIGNED NULL,
  uploaded_at             TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (user_id) REFERENCES users(id),
  FOREIGN KEY (uploaded_by) REFERENCES users(id)
) ENGINE=InnoDB;

ALTER TABLE users
  ADD COLUMN designation_id          BIGINT UNSIGNED NULL AFTER role_id,
  ADD COLUMN is_signatory_eligible   TINYINT(1) NOT NULL DEFAULT 0 AFTER designation_id,
  ADD CONSTRAINT fk_users_designation FOREIGN KEY (designation_id) REFERENCES designations(id);

-- Global fallback signatory (Business Rule: lowest-precedence layer).
-- Single row by design — id is always 1.
CREATE TABLE company_default_signatory (
  id          TINYINT UNSIGNED PRIMARY KEY DEFAULT 1,
  user_id     BIGINT UNSIGNED NOT NULL,
  updated_by  BIGINT UNSIGNED NULL,
  updated_at  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  FOREIGN KEY (user_id) REFERENCES users(id),
  CONSTRAINT chk_cds_single_row CHECK (id = 1)
) ENGINE=InnoDB;

-- Per-document-type default (middle-precedence layer). Admin-editable;
-- falls back to company_default_signatory when no row exists for a type.
CREATE TABLE document_type_signatories (
  id                    BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  document_type_id     BIGINT UNSIGNED NOT NULL UNIQUE,
  user_id               BIGINT UNSIGNED NOT NULL,
  use_designation_seal  TINYINT(1) NOT NULL DEFAULT 0,  -- 0 = company seal, 1 = this signatory's own designation seal
  updated_by            BIGINT UNSIGNED NULL,
  updated_at            TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  FOREIGN KEY (document_type_id) REFERENCES document_types(id),
  FOREIGN KEY (user_id) REFERENCES users(id)
) ENGINE=InnoDB;

-- Every generated document snapshots which signatory/seal/signature was
-- actually used (highest-precedence layer is the per-instance override
-- passed at generation time and captured here) — never a live lookup, so
-- changing a default later never alters how a past document reads.
ALTER TABLE documents
  ADD COLUMN signatory_user_id             BIGINT UNSIGNED NULL,
  ADD COLUMN signatory_name_snapshot       VARCHAR(150) NULL,
  ADD COLUMN signatory_designation_snapshot VARCHAR(100) NULL,
  ADD COLUMN signature_asset_id_snapshot   BIGINT UNSIGNED NULL,
  ADD COLUMN seal_asset_id_snapshot        BIGINT UNSIGNED NULL,   -- the signatory's own designation seal (user_signature_assets.id) — used_designation_seal kept for history, no longer branches which seal this is (see company_seal_asset_id_snapshot below)
  ADD COLUMN used_designation_seal         TINYINT(1) NOT NULL DEFAULT 0,
  ADD CONSTRAINT fk_documents_signatory FOREIGN KEY (signatory_user_id) REFERENCES users(id);

-- Every reference document shows BOTH seals side by side — the generic
-- company seal under "For <Company Name>" and the signatory's own
-- designation seal under "Authorised Signatory" next to their signature —
-- never one OR the other. seal_asset_id_snapshot above already pins the
-- signatory's seal; this pins the company seal (assets.id) the same way,
-- so a later company-seal replacement never alters how a past document
-- reads. Added 2026-09-25 fixing a real bug: the signature block had been
-- showing only whichever single seal used_designation_seal picked.
ALTER TABLE documents
  ADD COLUMN company_seal_asset_id_snapshot BIGINT UNSIGNED NULL;

-- ================================================================
-- SECTION N — SUPER ADMIN TIER (added 2026-09-20)
-- ================================================================
-- A tier above Admin/Managing Director: unrestricted everywhere, including
-- self-approval on every gate that otherwise requires a *different*
-- privileged user (Field Protection being the first such gate — see
-- Section L). Deliberately a flag on `users`, not a role: role/permission
-- rows describe a bundle of capabilities; Super Admin is an orthogonal
-- override checked directly by PermissionService::can() and by name at
-- every explicit self-approval gate, not something that composes through
-- role_permissions/user_permissions.
ALTER TABLE users
  ADD COLUMN is_super_admin TINYINT(1) NOT NULL DEFAULT 0;

-- Temporary, revocable delegation: a Super Admin can grant an Admin the
-- ability to *act as* Super Admin for a period, without changing that
-- Admin's actual role_id or is_super_admin flag — a capability loan, not a
-- promotion. SuperAdminService::isEffective() checks both this table and
-- the permanent flag, so every gate only ever needs one call.
CREATE TABLE super_admin_delegations (
  id                BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  delegate_user_id  BIGINT UNSIGNED NOT NULL,
  granted_by        BIGINT UNSIGNED NOT NULL,
  reason            VARCHAR(255) NOT NULL,   -- mandatory, minimum length enforced in the application (Section 13 gap: every reason field needs one)
  granted_at        TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  expires_at        TIMESTAMP NULL,          -- NULL = no fixed expiry; still revocable at any time by any Super Admin
  revoked_at        TIMESTAMP NULL,
  revoked_by        BIGINT UNSIGNED NULL,
  revoked_reason    VARCHAR(255) NULL,
  FOREIGN KEY (delegate_user_id) REFERENCES users(id),
  FOREIGN KEY (granted_by) REFERENCES users(id),
  FOREIGN KEY (revoked_by) REFERENCES users(id),
  INDEX idx_sad_active (delegate_user_id, revoked_at, expires_at)
) ENGINE=InnoDB;

-- DB-level backstop, independent of the application: a Super Admin account
-- can never be deleted, and can never be deactivated (is_active set to 0),
-- full stop — matching the business rule literally ("nobody can delete the
-- Super Admin", "Super Admin never gets deactivated, at any condition").
-- Demoting/promoting the is_super_admin flag itself is a separate, allowed,
-- audited action (App\Controllers\SuperAdminController) — distinct from
-- delete/deactivate, so a genuine handover (e.g. the account's email
-- changes hands) is never permanently blocked, only delete/deactivate is.
DELIMITER $$

CREATE TRIGGER trg_users_super_admin_bd BEFORE DELETE ON users
FOR EACH ROW
BEGIN
  IF OLD.is_super_admin = 1 THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Cannot delete a Super Admin account.';
  END IF;
END$$

CREATE TRIGGER trg_users_super_admin_bu BEFORE UPDATE ON users
FOR EACH ROW
BEGIN
  IF OLD.is_super_admin = 1 AND NEW.is_active = 0 THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Cannot deactivate a Super Admin account.';
  END IF;
END$$

DELIMITER ;

-- ================================================================
-- SECTION O — CLIENT PORTAL (added 2026-09-20)
-- ================================================================
-- Scope, as confirmed: this system starts the moment a Zoho-qualified
-- prospect is sent the quotation-stage form link below — filling it out IS
-- their onboarding into this system, landing in a staff review queue
-- (never auto-creating a client/order). The client gets no login at all
-- until their first order's advance payment is marked CLEARED — at that
-- point client_logins is provisioned automatically and a set-password link
-- is emailed. From then on they see every client-facing document for
-- every one of their orders, retroactively from the Quotation onward,
-- read-only, and can change only their own password.

-- Public, unauthenticated quotation-stage intake. Never auto-creates a
-- client — a member of staff reviews every submission (see
-- ClientIntakeReviewController) and, if accepted, converts it into a real
-- `clients` row using the existing ClientRepository::create() path (same
-- code a manually-entered walk-in client goes through), never a separate
-- fake-data path.
CREATE TABLE client_intake_submissions (
  id                      BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  company_legal_name      VARCHAR(255) NOT NULL,
  billing_address         TEXT NOT NULL,
  vat_eori_tax_no         VARCHAR(100) NULL,
  contact_person          VARCHAR(150) NOT NULL,
  email                   VARCHAR(190) NOT NULL,
  phone                   VARCHAR(30) NULL,
  country_of_destination  VARCHAR(100) NOT NULL,
  port_of_discharge_text  VARCHAR(150) NULL,
  coo_type                VARCHAR(50) NULL,
  incoterm_preference     VARCHAR(100) NULL,   -- free text per source Quotation Form — "if unsure, write FOB"
  container_type_text     VARCHAR(100) NULL,
  buyer_own_reference     VARCHAR(100) NULL,   -- buyer's own internal reference, if any — "write NIL if none"
  notes                   TEXT NULL,
  status                  ENUM('pending','converted','rejected') NOT NULL DEFAULT 'pending',
  reviewed_by             BIGINT UNSIGNED NULL,
  reviewed_at             TIMESTAMP NULL,
  rejection_reason        VARCHAR(500) NULL,
  converted_client_id     BIGINT UNSIGNED NULL,
  submitted_at            TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  submitted_ip            VARCHAR(45) NULL,
  FOREIGN KEY (reviewed_by) REFERENCES users(id),
  FOREIGN KEY (converted_client_id) REFERENCES clients(id)
) ENGINE=InnoDB;

-- One login per client, created ONLY by the Stage 3 advance-cleared gate
-- (OrderController::clearAdvancePayment() / ClientPortalService) — never
-- earlier, never manually. No row here = that client cannot log in, full
-- stop, matching the business rule literally. Login identifier is the
-- client's own clients.email — a separate client-portal auth surface
-- entirely from `users`/staff sessions (structurally separate, per the
-- explicit requirement that client and company-user surfaces never mix).
CREATE TABLE client_logins (
  id                    BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  client_id             BIGINT UNSIGNED NOT NULL UNIQUE,
  password_hash         VARCHAR(255) NOT NULL,
  is_active             TINYINT(1) NOT NULL DEFAULT 1,
  force_password_change TINYINT(1) NOT NULL DEFAULT 1,
  failed_login_count    INT NOT NULL DEFAULT 0,
  locked_until          TIMESTAMP NULL,
  last_login_at         TIMESTAMP NULL,
  password_changed_at   TIMESTAMP NULL,
  created_at            TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  created_by_order_id   BIGINT UNSIGNED NULL,   -- which order's advance-cleared gate triggered creation
  FOREIGN KEY (client_id) REFERENCES clients(id),
  FOREIGN KEY (created_by_order_id) REFERENCES orders(id)
) ENGINE=InnoDB;

-- Single-use "set your password" link, emailed the moment client_logins is
-- first created (never a raw password by email) — mirrors
-- password_reset_tokens exactly: only the SHA-256 hash is ever stored.
CREATE TABLE client_password_reset_tokens (
  id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  client_id       BIGINT UNSIGNED NOT NULL,
  token_hash      CHAR(64) NOT NULL,
  requested_ip    VARCHAR(45) NULL,
  expires_at      TIMESTAMP NOT NULL,
  used_at         TIMESTAMP NULL,
  created_at      TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (client_id) REFERENCES clients(id),
  UNIQUE KEY uq_client_token_hash (token_hash),
  INDEX idx_client_token_active (client_id, used_at)
) ENGINE=InnoDB;

-- ================================================================
-- SECTION P — DOCUMENT DATA-INTEGRITY SNAPSHOT (added 2026-09-21)
-- ================================================================
-- Same reasoning as the signatory snapshot columns above, extended to the
-- rest of what DocumentDataAssembler::companyBlock() reads: company
-- identity (legal name, registered office, GSTIN, IEC/PAN), bank details,
-- LUT/RCMC numbers, and the RBI purpose codes are all company_settings
-- rows that can legitimately change at any time — a bank account switch,
-- an LUT renewal — completely independent of any single order. Real bug
-- this closes: DocumentGenerationService::finalizeApproval() (the
-- draft -> final watermark-swap re-render, which its own docblock
-- correctly assumes is safe because "nothing legitimately changes an
-- order's data" between generation and approval) re-ran
-- DocumentDataAssembler::assemble() from scratch, which re-read
-- companyBlock() LIVE — so if the company's bank account or LUT number
-- changed during the review window, the buyer-facing FINAL PDF would
-- silently show different bank/LUT details than the DRAFT the reviewer
-- actually approved. company_snapshot_json is captured once, at
-- generate() time, and finalizeApproval() renders from it instead of a
-- fresh companyBlock() call — a past document's company/bank/LUT details
-- can never drift after the fact, matching the signatory snapshot's exact
-- guarantee. (document_revisions.data_snapshot, above, was clearly
-- reserved for this same purpose but assumes one `documents` row persists
-- across every revision; the app instead creates a new `documents` row
-- per revision — see DocumentGenerationService::generate() — so a column
-- on `documents` itself, not a second table, is the fix that actually
-- matches how revisions work today.)
ALTER TABLE documents
  ADD COLUMN company_snapshot_json JSON NULL;

-- QA batch 3 DOC-2 (owner confirmed twice, 5 Nov 2026): the full render
-- context a revision was generated with. The FINAL copy (after approval) and
-- the SUPERSEDED copy are re-rendered from this, never from live order data,
-- so they always show exactly what was reviewed / what the buyer received.
-- NULL on rows generated before this column existed (they fall back to the
-- old live re-render).
ALTER TABLE documents
  ADD COLUMN render_context_json LONGTEXT NULL;

-- ================================================================
-- SECTION Q — WORKING-DAYS CALCULATOR & HOLIDAY CALENDAR (added 2026-09-21)
-- ================================================================
-- Real bug this closes: disputes.response_due_date is documented right
-- above (see its column comment) as "notice_date + N working days (N from
-- company_settings)" — and the Dispute Resolution & Public Communications
-- clause seeded into tc_clauses is a legally binding contractual term
-- stating the receiving party "shall respond within ten (10) working days
-- of deemed delivery". DisputeController::create() computed this due date
-- with plain calendar-day arithmetic (DateTimeImmutable::modify("+N
-- days")), silently counting Sundays as if they were business days — a
-- due date printed on a legal notice that doesn't match what "working
-- days" actually means is exactly the kind of inconsistency that
-- undermines the company's credibility in a dispute. There was also no
-- holiday calendar anywhere in the schema, so even a correct weekly-off
-- skip would still have counted national holidays as working days.
--
-- company_holidays is a flat, admin-managed list of specific dates (not a
-- recurring rule engine — a public holiday's date changes every year
-- anyway, e.g. Diwali, so re-entering each year's actual dates is both
-- simpler and more correct than a "same day every year" rule). The weekly
-- off-day(s) are a company_settings row (see seed.sql) rather than a
-- second table, since NexaCrest's Mon-Sat working week is a single fixed
-- fact, not a list that grows over time.
CREATE TABLE company_holidays (
  id           BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  holiday_date DATE NOT NULL,
  description  VARCHAR(255) NOT NULL,
  created_by   BIGINT UNSIGNED NULL,
  created_at   TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (created_by) REFERENCES users(id),
  UNIQUE KEY uq_company_holidays_date (holiday_date)
) ENGINE=InnoDB;

-- ================================================================
-- SECTION R — INTERNAL REFERENCE LIBRARY (added 2026-09-21)
-- ================================================================
-- Gap this closes: document_types already seeded five internal,
-- never_shown_to_buyer reference types — CHECKLIST (Cross-Verification
-- Checklist), SOP_A_SALES / SOP_B_SALES (Sales Process tier reference),
-- STAGEGATE (Stage Gate Reference), WALLREF (Wall Reference) — but
-- nothing anywhere in the app ever generated, stored, or displayed
-- content for any of them; they existed only as rows nobody read. Unlike
-- every other document_types row, these five are not order-scoped and
-- have no revision/review workflow that makes sense for them
-- (revision_enabled=0 on three of the five, min_reviewers_default is
-- meaningless with no order to review against) — they're evergreen,
-- admin-editable staff reference content, closer in shape to
-- tc_clauses than to a generated document. One row per document_type_id
-- (not per-order) holds that content; a plain in-app viewer renders it,
-- and an edit screen (gated the same as company_settings) lets Admin/MD
-- keep it current as the real process changes.
CREATE TABLE internal_reference_docs (
  id                BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  document_type_id  BIGINT UNSIGNED NOT NULL,
  content           LONGTEXT NOT NULL,
  updated_by        BIGINT UNSIGNED NULL,
  updated_at        TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  FOREIGN KEY (document_type_id) REFERENCES document_types(id),
  FOREIGN KEY (updated_by) REFERENCES users(id),
  UNIQUE KEY uq_internal_reference_docs_type (document_type_id)
) ENGINE=InnoDB;

-- ================================================================
-- SECTION S — BUYER PO / SUPPLIER PO ACKNOWLEDGMENT EVIDENCE (added 2026-09-21)
-- ================================================================
-- Gap this closes: recordBuyerPo() (Stage 1->2: "buyer's signed PO
-- received") and confirmSupplierSigned() (Stage 5->6: "supplier PO
-- signature confirmed") each flip a gate on nothing but a text field or a
-- button click — unlike every other counterparty-evidence flow in this
-- app (amendment_signed_copy, dispute_document, buyer_approval), neither
-- ever captures the actual signed document as proof. Two join tables,
-- exactly mirroring dispute_documents' proven shape: file_store already
-- gets a new row per upload (never overwritten), so a plain
-- (parent_id, file_id) join table gives real version history for free —
-- re-uploading a corrected copy adds a row, it never replaces one.
-- order_supplier_po_documents keys off the specific order_supplier_po row
-- (not order_id) since an order can have more than one Supplier PO
-- version (OrderSupplierPoRepository::findLatestForOrder implies exactly
-- that), and the acknowledgment belongs to the PO version it was signed
-- against.
CREATE TABLE order_buyer_po_documents (
  id         BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  order_id   BIGINT UNSIGNED NOT NULL,
  file_id    BIGINT UNSIGNED NOT NULL,
  FOREIGN KEY (order_id) REFERENCES orders(id),
  FOREIGN KEY (file_id) REFERENCES file_store(id)
) ENGINE=InnoDB;

CREATE TABLE order_supplier_po_documents (
  id                    BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  order_supplier_po_id  BIGINT UNSIGNED NOT NULL,
  file_id               BIGINT UNSIGNED NOT NULL,
  FOREIGN KEY (order_supplier_po_id) REFERENCES order_supplier_po(id),
  FOREIGN KEY (file_id) REFERENCES file_store(id)
) ENGINE=InnoDB;

-- ================================================================
-- SECTION T — SUPPLIER SAMPLE-DATA FLAG (added 2026-09-21)
-- ================================================================
-- Task #17 (expanded Sample Data Playground) adds a third sample order
-- that reaches Stage 5 (Supplier PO), which means SampleDataService needs
-- a supplier row to attach it to. clients and orders already have
-- is_sample_data for exactly this — SampleDataRepository::clearAll()
-- hard-deletes by that flag, never by name — but suppliers never needed
-- the same flag before now, since no sample order previously went past
-- Stage 4. Without it, a supplier created for the sample order would
-- leak into the real, global supplier dropdown permanently: clearAll()
-- already deletes every order_supplier_po row before this point (it's
-- one of the order-scoped tables in that method's cleanup loop), so by
-- the time suppliers are deleted here nothing still references them.
ALTER TABLE suppliers
  ADD COLUMN is_sample_data TINYINT(1) NOT NULL DEFAULT 0;

-- ================================================================
-- SECTION U — PRODUCT INTERFACE / INTERNAL PRODUCT CATALOG (added 2026-09-21)
-- ================================================================
-- Internal staff reference catalog (specs, HS code, cost, suppliers) that
-- staff consult while manually preparing quotations. Deliberately and
-- completely independent of the order pipeline — no foreign keys to
-- orders/order_products, and nothing here is ever selected into an order
-- or shown to a client/buyer; it is an internal-only reference tool.
--
-- NAMING NOTE: Section C already defines a `products` table used by the
-- order pipeline (order_products/buyer_po_line_items key off it via
-- product_id -> products(id)). This catalog is a completely separate,
-- unrelated concept (see above) that happens to share the word
-- "product" — so these four tables are prefixed `catalog_` to avoid
-- colliding with that existing table and to make the independence
-- explicit at the schema level, not just in application code.
CREATE TABLE catalog_products (
  id                          BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name                        VARCHAR(255) NOT NULL,
  specifications              TEXT NOT NULL,
  hs_code                     VARCHAR(20) NOT NULL,        -- mandatory, no default
  origin                      VARCHAR(150) NULL,
  default_factory_cost        DECIMAL(14,2) NULL,
  default_transportation_cost DECIMAL(14,2) NULL,
  default_packing_cost        DECIMAL(14,2) NULL,
  default_loading_cost        DECIMAL(14,2) NULL,
  default_cha_cost            DECIMAL(14,2) NULL,
  is_active                   TINYINT(1) NOT NULL DEFAULT 1,
  created_by                  BIGINT UNSIGNED NULL,
  updated_by                  BIGINT UNSIGNED NULL,
  created_at                  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at                  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  FOREIGN KEY (created_by) REFERENCES users(id),
  FOREIGN KEY (updated_by) REFERENCES users(id),
  INDEX idx_catalog_products_hs_code (hs_code),
  INDEX idx_catalog_products_name (name)
) ENGINE=InnoDB;

CREATE TABLE catalog_product_images (
  id            BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  product_id    BIGINT UNSIGNED NOT NULL,
  server_path   VARCHAR(500) NOT NULL,
  mime_type     VARCHAR(100) NULL,
  uploaded_by   BIGINT UNSIGNED NULL,
  uploaded_at   TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (product_id) REFERENCES catalog_products(id) ON DELETE CASCADE,
  FOREIGN KEY (uploaded_by) REFERENCES users(id)
) ENGINE=InnoDB;

-- Same product can be sourced from more than one supplier/location (e.g.
-- Karnataka vs Telangana) at different costs — one row per source.
-- fob_value is only meaningful when fob_source='direct'; for 'computed'
-- suppliers it stays NULL forever and the effective FOB is assembled at
-- read time by ProductService::effectiveFobForSupplier() from the cost
-- component fields below (falling back to the parent product's defaults
-- via PHP's ?? operator — NULL falls back, a real 0 does not) so the
-- number can never go stale the way a persisted computed value could.
-- "only one primary supplier per product" (is_primary) is enforced in
-- ProductService::setPrimarySupplier(), not by a DB constraint, since it
-- requires clearing the other rows for the same product_id in the same
-- transaction before setting the new one.
CREATE TABLE catalog_product_suppliers (
  id                    BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  product_id            BIGINT UNSIGNED NOT NULL,
  supplier_name         VARCHAR(255) NOT NULL,
  location              VARCHAR(150) NULL,       -- e.g. "Karnataka" vs "Telangana" — same product, different source
  contact_person        VARCHAR(150) NULL,
  contact_phone         VARCHAR(50) NULL,
  contact_email         VARCHAR(150) NULL,
  fob_source            ENUM('direct','computed') NOT NULL DEFAULT 'direct',
  fob_value             DECIMAL(14,2) NULL,       -- required/used when fob_source='direct'; NULL when 'computed' (computed dynamically, see above — never store a value here that could go stale)
  factory_cost          DECIMAL(14,2) NULL,       -- overrides catalog_products.default_factory_cost when set; NULL = inherit
  transportation_cost   DECIMAL(14,2) NULL,       -- overrides catalog_products.default_transportation_cost when set; NULL = inherit
  packing_cost          DECIMAL(14,2) NULL,       -- overrides catalog_products.default_packing_cost when set; NULL = inherit
  loading_cost          DECIMAL(14,2) NULL,       -- overrides catalog_products.default_loading_cost when set; NULL = inherit
  cha_cost              DECIMAL(14,2) NULL,       -- overrides catalog_products.default_cha_cost when set; NULL = inherit
  is_primary            TINYINT(1) NOT NULL DEFAULT 0,   -- which supplier's FOB is the headline price in the product list; enforced "only one primary per product" in the SERVICE layer (see above)
  notes                 TEXT NULL,
  created_by            BIGINT UNSIGNED NULL,
  updated_by            BIGINT UNSIGNED NULL,
  created_at            TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at            TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  FOREIGN KEY (product_id) REFERENCES catalog_products(id) ON DELETE CASCADE,
  FOREIGN KEY (created_by) REFERENCES users(id),
  FOREIGN KEY (updated_by) REFERENCES users(id)
) ENGINE=InnoDB;

-- Open-ended list of miscellaneous charges (e.g. "Bank charges", "LC
-- charges", "Exchange rate fluctuation buffer") per explicit requirement
-- that this NOT be a fixed set of columns. Informational reference data
-- only, shown only to roles holding view_product_pricing — NEVER summed
-- into any FOB calculation (see ProductService::effectiveFobForSupplier,
-- which never reads this table at all).
CREATE TABLE catalog_product_misc_charges (
  id            BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  product_id    BIGINT UNSIGNED NOT NULL,
  label         VARCHAR(150) NOT NULL,
  amount        DECIMAL(14,2) NOT NULL,
  notes         VARCHAR(500) NULL,
  created_by    BIGINT UNSIGNED NULL,
  created_at    TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (product_id) REFERENCES catalog_products(id) ON DELETE CASCADE,
  FOREIGN KEY (created_by) REFERENCES users(id)
) ENGINE=InnoDB;

-- ================================================================
-- SECTION V — TEST MODE (added 2026-09-22)
-- ================================================================
-- A global, system-wide switch (single row here, id=1) distinct from the
-- Sample Data Playground (is_sample_data, Section T note): Sample Data is a
-- one-shot canned demo dataset; Test Mode is a live toggle staff flip on to
-- manually walk arbitrary orders through the REAL UI/pipeline — with
-- production access suspended (client portal + quotation-details form) and
-- every business email redirected to test_email — then bulk-delete
-- afterward. The two flags coexist independently on the same tables; a row
-- can never be both, since Sample Data is always loaded with Test Mode off
-- and nothing here forces otherwise, but that's an operational convention,
-- not a constraint.
--
-- is_enabled cannot be flipped 1->0 while any is_test_data=1 row exists
-- anywhere (TestModeService::disable() enforces this in application code,
-- not a DB trigger, matching this codebase's convention of keeping
-- business rules in the service layer). test_email is editable at any
-- time, on or off, so it's ready before the next time Test Mode is
-- enabled.
CREATE TABLE test_mode_settings (
  id           TINYINT UNSIGNED PRIMARY KEY DEFAULT 1,  -- singleton row, same convention would apply if this table ever needed more than one — it never does
  is_enabled   TINYINT(1) NOT NULL DEFAULT 0,
  test_email   VARCHAR(190) NULL,
  enabled_at   TIMESTAMP NULL,
  enabled_by   BIGINT UNSIGNED NULL,
  disabled_at  TIMESTAMP NULL,
  updated_at   TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  FOREIGN KEY (enabled_by) REFERENCES users(id),
  CONSTRAINT chk_test_mode_singleton CHECK (id = 1)
) ENGINE=InnoDB;
-- D-313: the test-mode e-mail defaults to the company e-mail (Admin › Settings › email); change it on the Test Mode page.
INSERT INTO test_mode_settings (id, is_enabled, test_email) VALUES (1, 0, 'info@email.com');

-- Root-aggregate test flag. Everything hanging off an order/client
-- (documents, amendments, disputes, email_log, file_store, client_logins,
-- etc.) derives its test status by joining up to orders.is_test_data /
-- clients.is_test_data — deliberately NOT duplicated onto every child
-- table, so it can never drift out of sync with its parent. suppliers gets
-- its own flag because, like the existing is_sample_data precedent (see
-- Section T), a test Supplier PO can create a brand-new supplier row that
-- isn't hung off any single order. catalog_products/catalog_product_*
-- (Section U) deliberately do NOT get this flag — that catalog is
-- reference data staff use identically in and out of Test Mode.
ALTER TABLE clients ADD COLUMN is_test_data TINYINT(1) NOT NULL DEFAULT 0;
ALTER TABLE orders ADD COLUMN is_test_data TINYINT(1) NOT NULL DEFAULT 0;
ALTER TABLE suppliers ADD COLUMN is_test_data TINYINT(1) NOT NULL DEFAULT 0;
CREATE INDEX idx_clients_is_test_data ON clients (is_test_data);
CREATE INDEX idx_orders_is_test_data ON orders (is_test_data);

-- ================================================================
-- SECTION W — ORDER ARCHIVING (added 2026-09-23)
-- ================================================================
-- Visibility only — never a deletion mechanism. Per explicit user
-- direction: no order data file or folder may ever be deleted by this
-- app, at any point, archived or not — government audits can require
-- production of records up to 7 years back, so retention is unconditional
-- and any space-saving backup/offload is something staff do themselves,
-- outside the app. Archiving just moves an order out of the default
-- /orders listing; nothing referencing it (documents, file_store rows,
-- audit_log, ...) is touched, and it remains fully viewable at its normal
-- URL by anyone with the new view_archived_orders permission (or Super
-- Admin, via the existing blanket bypass) — see OrderRepository::all()
-- (excludes archived) vs. ::allArchived() (archived only).
ALTER TABLE orders ADD COLUMN is_archived TINYINT(1) NOT NULL DEFAULT 0;
ALTER TABLE orders ADD COLUMN archived_at TIMESTAMP NULL;
ALTER TABLE orders ADD COLUMN archived_by BIGINT UNSIGNED NULL;
CREATE INDEX idx_orders_is_archived ON orders (is_archived);

-- ================================================================
-- SECTION X — ROLE & PERMISSION MANAGEMENT (added 2026-09-23)
-- ================================================================
-- Turns roles/permissions from seed-managed-only into a real admin
-- screen (create/edit/delete roles, create/edit/delete permission
-- definitions, and edit which permissions a role has — not just the
-- existing per-user grant-only override in user_permissions).
--
-- is_system_permission mirrors roles.is_system_role: every permission_key
-- that shipped in seed.sql is also a string literal a route/controller
-- checks directly (PermissionCheck::requires('manage_orders') and its
-- ~25 siblings) — deleting one of those would silently lock everyone out
-- of whatever it gates, with no error, since nothing could ever hold that
-- key again. A permission created fresh through this new admin screen is
-- NOT marked system (is_system_permission = 0 by default) since nothing
-- in code depends on its key yet — it's inert until a developer wires a
-- requirePermission()/PermissionCheck::requires() call to it, same as any
-- new permission always has been. permission_key itself is immutable
-- once created, system or not, for the same string-literal reason — only
-- name/description/category can be edited. See
-- PermissionRepository::delete() (blocks system rows, and any row still
-- referenced by role_permissions/user_permissions) and RoleRepository::
-- delete() (blocks is_system_role, and any role still assigned to a user).
ALTER TABLE permissions ADD COLUMN is_system_permission TINYINT(1) NOT NULL DEFAULT 0;
UPDATE permissions SET is_system_permission = 1;

-- ================================================================
-- SECTION Y — CUSTOM REFERENCE LIBRARY ENTRIES (added 2026-09-23)
-- ================================================================
-- The original Reference Library (Section R) is 8 fixed entries tied 1:1
-- to a document_types row each — deliberately not a general-purpose CMS,
-- since those 8 are specific named documents (the checklists, the two SOP
-- tiers, Stage Gate Reference, Wall Reference) that the app itself refers
-- to by code (e.g. WALLREF's placeholder substitution). Real gap this
-- closes: staff have no way to add a NEW reference document (add/delete,
-- not just edit) or attach an actual source file (a PDF/DOCX) rather than
-- typed content — this table is a second, independent, freely add/
-- delete-able list of arbitrary reference material for exactly that,
-- alongside the fixed 8. It never touches document_types.
--
-- file_path is nullable — an entry can be text-only, file-only, or both.
-- Re-uploading a new file only ever changes file_path/file_original_name/
-- file_mime_type to point at the new one; the previous file already on
-- disk under storage/internal/reference_library/ is never deleted (same
-- "nothing gets deleted" rule the rest of the app follows for order data —
-- see Section W's order-archiving note). Deleting the whole row likewise
-- never deletes its file from disk, only the row that pointed to it.
CREATE TABLE reference_library_documents (
  id                  BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  title               VARCHAR(200) NOT NULL,
  content             LONGTEXT NULL,
  file_path           VARCHAR(500) NULL,
  file_original_name  VARCHAR(255) NULL,
  file_mime_type      VARCHAR(100) NULL,
  created_by          BIGINT UNSIGNED NULL,
  updated_by          BIGINT UNSIGNED NULL,
  created_at          TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at          TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  FOREIGN KEY (created_by) REFERENCES users(id),
  FOREIGN KEY (updated_by) REFERENCES users(id)
) ENGINE=InnoDB;

-- ================================================================
-- SECTION Z — PROTECTED FOUNDER ACCOUNTS (added 2026-09-23)
-- ================================================================
-- A stronger tier above the ordinary Super Admin: is_super_admin lets an
-- account act with unrestricted permission, but any Super Admin (including
-- one only temporarily delegated) can still edit or promote/demote any
-- OTHER account, including another Super Admin's identity fields, via the
-- Users and Super Admin screens — nothing before this stopped that.
-- is_protected_account marks the company's founder accounts, whose name,
-- login email, role, designation, signatory eligibility, active/Super
-- Admin status can never change through the application again once set,
-- by anyone — not even another Super Admin, and not even themselves,
-- since there's no self-service profile edit distinct from the admin
-- Users screen. Enforced twice, deliberately: the application layer gives
-- a clean flash-message refusal at each call site that could touch these
-- fields (UserController::update/toggleActive/forceResetPassword,
-- SuperAdminService::setPermanentFlag, SignatoryController::setEligibility)
-- and the trigger below is the real, unbypassable backstop — it fires
-- regardless of which code path or DB user issues the statement, exactly
-- like Section N's trg_users_super_admin_bd/bu.
--
-- Deliberately NOT covered (both by design): password_hash and its
-- sibling columns (force_password_change, password_changed_at,
-- failed_login_count, locked_until, two_fa_*) — the protected person can
-- always recover their own login via the existing self-service
-- /forgot-password email flow, which is what UserController's
-- forceResetPassword refusal message points them to; and
-- user_signature_assets (their uploaded signature/seal image files) —
-- refreshing a scanned signature is a legitimate, expected maintenance
-- action, not an identity change, and stays available to anyone holding
-- manage_signatories.
ALTER TABLE users ADD COLUMN is_protected_account TINYINT(1) NOT NULL DEFAULT 0 AFTER is_super_admin;

DELIMITER $$

CREATE TRIGGER trg_users_protected_bd BEFORE DELETE ON users
FOR EACH ROW
BEGIN
  IF OLD.is_protected_account = 1 THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Cannot delete a protected founder account.';
  END IF;
END$$

CREATE TRIGGER trg_users_protected_bu BEFORE UPDATE ON users
FOR EACH ROW
BEGIN
  IF OLD.is_protected_account = 1 AND (
       NOT (OLD.name <=> NEW.name) OR
       NOT (OLD.email <=> NEW.email) OR
       NOT (OLD.phone <=> NEW.phone) OR
       NOT (OLD.role_id <=> NEW.role_id) OR
       NOT (OLD.designation_id <=> NEW.designation_id) OR
       NOT (OLD.is_signatory_eligible <=> NEW.is_signatory_eligible) OR
       NOT (OLD.is_super_admin <=> NEW.is_super_admin) OR
       NOT (OLD.is_active <=> NEW.is_active) OR
       NOT (OLD.is_protected_account <=> NEW.is_protected_account)
     ) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Cannot change a protected founder account — its identity, role, designation, eligibility and Super Admin/active status can never be edited through the application.';
  END IF;
END$$

DELIMITER ;

-- ================================================================
-- SECTION AA — CLIENT SELF-CORRECTION + PI-STAGE INTAKE (added 2026-09-23)
-- ================================================================
-- Two gaps closed together, both from the same real business need: the
-- client-facing "Client_Forms.xlsx" spec provided directly by the
-- business defines a Quotation Form (the existing /quotation-details
-- intake) and a SEPARATE PI Form the client fills in after accepting the
-- Quotation and before staff issue the Proforma Invoice — confirming
-- details "exactly as they appear on official documents" and adding
-- fields the Quotation stage never asked for (consignee, notify party,
-- payment-terms confirmation, formal acceptance of the quotation number).
--
-- 1. Quotation-stage self-correction: a client who mistyped something on
--    /quotation-details can fix it themselves via a one-time emailed
--    link, but ONLY while their submission is still status='pending' —
--    once staff act on it (converted/rejected) the link stops working,
--    and once a client has portal login (post-advance-payment) further
--    changes go through Amendments, never a self-edit, per explicit
--    instruction. The raw token is never stored — only its SHA-256 hash,
--    exactly like ClientPasswordResetTokenRepository — so a DB leak alone
--    can't be used to edit someone's pending submission.
ALTER TABLE client_intake_submissions
  ADD COLUMN access_token_hash VARCHAR(64) NULL AFTER submitted_ip,
  ADD COLUMN access_token_expires_at DATETIME NULL AFTER access_token_hash;

-- 2. PI-stage intake: staff generate a per-order link (button on the
--    order screen) once the Quotation is out; the client fills this
--    SEPARATE form; it lands in its own staff review queue
--    (pi_intake_submissions), never auto-applied. Accepting copies the
--    client-identity fields (consignee/notify-party/VAT-EORI/phone/
--    confirmed contact+billing) onto the live `clients` row — the PI
--    form is explicitly the "must match exactly as they appear on
--    official documents" checkpoint, so this IS the authoritative
--    correction point for that data — plus buyers_po_ref onto the order.
--    Everything else the sheet asks for (payment-terms confirmation,
--    formal quotation-acceptance reference, confirmed Incoterm/port/COO,
--    changes from quotation, special document requirements) is kept
--    permanently on this row as the record staff actually read before
--    generating the PI, rather than auto-written onto the order's own
--    structured/FK-driven columns (incoterm_id, port_of_discharge_id) —
--    those stay staff-reconciled, the same way quotation-intake data was
--    never auto-written into a client/order row without a staff step.
CREATE TABLE pi_intake_submissions (
  id                              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  order_id                        BIGINT UNSIGNED NOT NULL,
  access_token_hash               VARCHAR(64) NOT NULL,
  -- Kept in plaintext too (added 2026-09-26), specifically so staff can
  -- re-display/copy the live link from the order page at any time without
  -- regenerating it (which would invalidate a copy the client may already
  -- have). access_token_hash remains what the public /pi-details/{token}
  -- route actually validates against; this column is for staff-facing
  -- display only.
  access_token_plain              VARCHAR(64) NOT NULL,
  access_token_expires_at         DATETIME NOT NULL,
  company_legal_name              VARCHAR(255) NULL,
  billing_address                 TEXT NULL,
  consignee_name                  VARCHAR(255) NULL,
  consignee_address               TEXT NULL,
  vat_eori_tax_no                 VARCHAR(100) NULL,
  contact_person                  VARCHAR(150) NULL,
  email                           VARCHAR(190) NULL,
  phone                           VARCHAR(30) NULL,
  notify_party                    VARCHAR(255) NULL,
  port_of_discharge_text          VARCHAR(150) NULL,
  country_of_destination          VARCHAR(100) NULL,
  incoterm_confirmed              VARCHAR(100) NULL,
  container_type_text             VARCHAR(100) NULL,
  payment_terms_confirmation      TEXT NULL,
  quotation_acceptance_reference  TEXT NULL,
  coo_type                        VARCHAR(50) NULL,
  buyer_po_ref                    VARCHAR(100) NULL,
  changes_from_quotation          TEXT NULL,
  special_document_requirements   TEXT NULL,
  status                          ENUM('awaiting_client','pending_review','applied','rejected') NOT NULL DEFAULT 'awaiting_client',
  submitted_at                    TIMESTAMP NULL,
  submitted_ip                    VARCHAR(45) NULL,
  reviewed_by                     BIGINT UNSIGNED NULL,
  reviewed_at                     TIMESTAMP NULL,
  rejection_reason                VARCHAR(500) NULL,
  created_by                      BIGINT UNSIGNED NULL,
  created_at                      TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (order_id) REFERENCES orders(id),
  FOREIGN KEY (reviewed_by) REFERENCES users(id),
  FOREIGN KEY (created_by) REFERENCES users(id)
) ENGINE=InnoDB;
CREATE INDEX idx_pi_intake_order ON pi_intake_submissions(order_id);

-- ================================================================
-- SECTION AB — HS CODE MASTER LIST (added 2026-09-24)
-- Order creation previously let staff type any HS code freehand (even the
-- built-in default, '6802.93', was wrong — real Indian HS codes are 6 or
-- 8 plain digits, no dot). This closes that gap: HS codes now live in one
-- permission-gated master table, and the order-creation form can only
-- pick a code that already exists here — a brand new code has to go
-- through this table first, under a privileged person's eye, so a typo
-- can never silently end up on an order.
-- ================================================================
CREATE TABLE hs_codes (
  id           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  code         VARCHAR(8) NOT NULL UNIQUE,   -- 6 or 8 digits, enforced in the app layer
  description  VARCHAR(255) NOT NULL,
  is_active    TINYINT(1) NOT NULL DEFAULT 1,
  created_by   BIGINT UNSIGNED NULL,
  created_at   TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (created_by) REFERENCES users(id)
) ENGINE=InnoDB;

-- ================================================================
-- SECTION AC — CLIENT DATA LOCK (added 2026-09-24)
-- Once a client's own details have been consented to (via the PI-details
-- form) or real money is in motion (staff records the advance
-- remittance, whichever happens first), those details are locked for
-- life — enforced at the application layer (ClientController::update()),
-- the same way every other business rule in this app is enforced, not by
-- a rigid DB trigger. Matches the existing peer-approved protected-field
-- pattern (Section L) rather than the founder-account hard-lock pattern
-- (Section Z) — this needs a narrow, logged Super-Admin override for a
-- genuine staff data-entry error, which an unconditional DB trigger can't
-- distinguish from an ordinary edit attempt.
-- ================================================================
ALTER TABLE clients
  ADD COLUMN is_data_locked TINYINT(1) NOT NULL DEFAULT 0 AFTER is_active,
  ADD COLUMN data_locked_at TIMESTAMP NULL AFTER is_data_locked,
  ADD COLUMN data_locked_reason VARCHAR(255) NULL AFTER data_locked_at;

-- ================================================================
-- SECTION AD — CLIENT PAYMENT SELF-REPORT (added 2026-09-24)
-- Lets a client tell staff "I've paid" straight from their portal — a
-- transaction reference plus optional screenshot of the remittance advice,
-- for any leg (advance/balance/freight) of an order. Purely informational:
-- staff still verify the real bank statement by hand before calling
-- OrderPaymentStatusRepository::recordAdvanceReceived() (or balance/
-- freight) as before — a self-report never writes to order_payment_status
-- and never gates a stage on its own.
-- ================================================================
CREATE TABLE client_payment_reports (
  id                  BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  order_id            BIGINT UNSIGNED NOT NULL,
  payment_type        ENUM('advance','balance','freight') NOT NULL,
  transaction_ref     VARCHAR(150) NOT NULL,
  payer_bank_details  VARCHAR(255) NULL,
  amount              DECIMAL(14,2) NULL,
  payment_date        DATE NULL,
  screenshot_file_id  BIGINT UNSIGNED NULL,
  status              ENUM('new','reviewed') NOT NULL DEFAULT 'new',
  reviewed_by         BIGINT UNSIGNED NULL,
  reviewed_at         TIMESTAMP NULL,
  reported_at         TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (order_id) REFERENCES orders(id),
  FOREIGN KEY (screenshot_file_id) REFERENCES file_store(id),
  FOREIGN KEY (reviewed_by) REFERENCES users(id)
) ENGINE=InnoDB;

-- ================================================================
-- SECTION AE — BUYER OC ACKNOWLEDGMENT (added 2026-09-24)
-- Replaces the old staff-only "Confirm Buyer Acknowledged Order" button at
-- the Stage 4->5 gate with a real acknowledgment: the buyer sees a
-- read-only recap of the sent Order Confirmation in their portal with a
-- single "I acknowledge and confirm to proceed" button (no decline/dispute
-- option shown, so as not to plant doubt at this stage); replying to the
-- email is equally valid evidence, which staff record with a mandatory
-- note; and if the buyer does neither within 48 hours of the OC being
-- emailed, it auto-confirms (app/cron/auto_confirm_oc_acknowledgments.php).
-- One row per order (UNIQUE order_id) — a resend of the OC (e.g. after a
-- stage-regeneration cascade) upserts sent_at/due_at/document_id and clears
-- any earlier acknowledgment, since the buyer is being asked to confirm
-- the newly-sent version, not the one they may have already acknowledged.
-- ================================================================
CREATE TABLE order_oc_acknowledgments (
  id                 BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  order_id           BIGINT UNSIGNED NOT NULL UNIQUE,
  document_id        BIGINT UNSIGNED NOT NULL,
  sent_at            TIMESTAMP NOT NULL,
  due_at             TIMESTAMP NOT NULL,
  acknowledged_at    TIMESTAMP NULL,
  acknowledged_via   ENUM('client_portal','staff_recorded_email','auto_48h') NULL,
  acknowledged_note  VARCHAR(500) NULL,
  recorded_by        BIGINT UNSIGNED NULL,   -- NULL for client_portal/auto_48h; the staff user for staff_recorded_email
  FOREIGN KEY (order_id) REFERENCES orders(id),
  FOREIGN KEY (document_id) REFERENCES documents(id),
  FOREIGN KEY (recorded_by) REFERENCES users(id)
) ENGINE=InnoDB;

-- ================================================================
-- SECTION AF — PER-ORDER DISPUTE VISIBILITY TOGGLE (added 2026-09-24)
-- Whether the client portal shows a "Raise a Dispute" button for THIS
-- order — default off, so an already-happy order never gets one and the
-- button never invites a dispute where nothing prompted it. Staff flip it
-- on (manage_orders, the same permission that already gates every other
-- order-level action) once there's a real reason to give the buyer a
-- direct channel. Deliberately a plain per-order flag, not a role/
-- permission gate on the client side — the client portal has no
-- permission system of its own, and this decision is always made per
-- order, by staff, not per client.
-- ================================================================
ALTER TABLE orders
  ADD COLUMN dispute_button_visible_to_client TINYINT(1) NOT NULL DEFAULT 0 AFTER is_archived;

-- ================================================================
-- SECTION AG — REFERENCE NUMBER SEQUENCE COUNTER (added 2026-09-24)
-- ReferenceNumberService previously derived {NNN} from
-- `SELECT COUNT(*) ... WHERE DATE(created_at) = CURDATE()` against the
-- live clients/documents/amendments tables. That undercounts as soon as
-- any same-day row is deleted — e.g. loading the Sample Data Playground,
-- clearing it, then loading it again — and can then re-mint a number
-- that's still held by a surviving row (a real client created earlier
-- that same day), raising a duplicate-key error on client_unique_number
-- or amendment_reference. A persistent, monotonic counter row per
-- (scope, day) fixes this: it only ever goes up, so a delete elsewhere
-- can never cause a number to be reissued.
-- ================================================================
CREATE TABLE reference_sequences (
  scope_key   VARCHAR(150) NOT NULL,
  last_seq    INT UNSIGNED NOT NULL DEFAULT 0,
  updated_at  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (scope_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- One-time backfill for a database that already has same-day rows at the
-- moment this migration is applied (a fresh install has none, so this is a
-- no-op there) — seeds each scope's counter from the highest {NNN} already
-- in use that day, so the very first number minted after upgrading can
-- never collide with one already on a real row. {NNN} is always the last 3
-- characters of the rendered reference (see ReferenceNumberService::render).
INSERT INTO reference_sequences (scope_key, last_seq)
SELECT k, MAX(n) FROM (
  SELECT CONCAT('client_unique:', DATE_FORMAT(created_at, '%Y%m%d')) AS k, CAST(RIGHT(client_unique_number, 3) AS UNSIGNED) AS n
  FROM clients
) t
GROUP BY k
ON DUPLICATE KEY UPDATE last_seq = GREATEST(last_seq, VALUES(last_seq));

INSERT INTO reference_sequences (scope_key, last_seq)
SELECT k, MAX(n) FROM (
  SELECT CONCAT('document:', document_type_id, ':', DATE_FORMAT(generated_at, '%Y%m%d')) AS k, CAST(RIGHT(document_reference, 3) AS UNSIGNED) AS n
  FROM documents
  WHERE document_reference IS NOT NULL
) t
GROUP BY k
ON DUPLICATE KEY UPDATE last_seq = GREATEST(last_seq, VALUES(last_seq));

INSERT INTO reference_sequences (scope_key, last_seq)
SELECT k, MAX(n) FROM (
  SELECT CONCAT('amendment:', DATE_FORMAT(created_at, '%Y%m%d')) AS k, CAST(RIGHT(amendment_reference, 3) AS UNSIGNED) AS n
  FROM amendments
) t
GROUP BY k
ON DUPLICATE KEY UPDATE last_seq = GREATEST(last_seq, VALUES(last_seq));

-- ================================================================
-- SECTION AH — CLIENT-FACING DOCUMENT REVISION NUMBER (added 2026-09-24)
-- documents.revision_number increments on every regeneration for any
-- reason, including an internal staff correction the client never sees —
-- exactly the number that should stay purely internal. client_revision_number
-- is a second, independent count: how many times a document of this
-- (order, document_type) had already been actually SENT to the client at
-- the moment this row was generated. It only grows when a prior document
-- of the same order+type reached status 'sent' or 'superseded' — an
-- internal-only correction never bumps it, however many times staff
-- regenerate before the first real send. This is the number printed as
-- "Rev.NN" inside the buyer-facing PDF body and used in the PDF's
-- download filename (DocumentGenerationService::generate()); the internal
-- documents.revision_number is unaffected and keeps showing on staff-only
-- surfaces (order detail page, review notifications, reports) for full
-- internal traceability.
-- ================================================================
ALTER TABLE documents
  ADD COLUMN client_revision_number INT NULL AFTER revision_number;

-- ================================================================
-- SECTION AI — ORDER PROGRESS CHAT, EMAIL TEMPLATE CRUD, PER-USER
-- SIGNATURE, ZOHO MAIL INTEGRATION (added 2026-09-24)
--
-- order_comments / order_comment_attachments: a two-way chat thread per
-- order. A staff post triggers an immediate email to the client carrying
-- the comment text and, where practical, the attachments (an oversized
-- attachment gets a portal download link instead — see
-- OrderCommentService::MAX_DIRECT_ATTACH_BYTES). A client post never
-- emails the client back (they're already in their own portal) — it
-- raises an in-app notification to staff instead, the same pattern
-- already used for client-side dispute/payment-report events.
--
-- email_templates gains is_active/created_by/created_at so a template can
-- be added or edited (governed by manage_email_templates) but never
-- deleted — email_log already freezes subject/body at send time
-- (body_snapshot), so a template's current state is irrelevant to what
-- was actually sent two years ago; is_active only controls whether it's
-- still offered for a NEW send.
--
-- users.email_signature: one plain-text signature per user, appended to
-- every email that user sends through the system (matches the existing
-- plain-text email convention — no HTML emails introduced).
--
-- company_settings gains the Zoho Mail integration's configuration.
-- zoho_mail_enabled is a plain on/off switch (default off, since no
-- credentials exist yet); when on, MailSenderService tries the Zoho Mail
-- API first and, on ANY failure at all (bad/missing credentials, network
-- error, malformed response), falls straight through to the existing
-- SMTP path with no error ever surfaced to the caller — Zoho is strictly
-- an optional enhancement layer, never a dependency the app can be
-- blocked by.
-- ================================================================
CREATE TABLE order_comments (
  id                      BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  order_id                BIGINT UNSIGNED NOT NULL,
  author_type             ENUM('staff','client') NOT NULL,
  author_user_id          BIGINT UNSIGNED NULL,   -- set when author_type = 'staff'
  author_client_id        BIGINT UNSIGNED NULL,   -- set when author_type = 'client'
  body                    TEXT NULL,              -- comment text; NULL allowed for an attachment-only post
  email_sent              TINYINT(1) NOT NULL DEFAULT 0,  -- whether this staff comment's client email actually went out
  email_status            VARCHAR(20) NULL,       -- D-268: sent / sending_off / no_email / failed (why a staff post was or was not e-mailed); NULL for client posts
  created_at              TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (order_id) REFERENCES orders(id),
  FOREIGN KEY (author_user_id) REFERENCES users(id),
  FOREIGN KEY (author_client_id) REFERENCES clients(id)
) ENGINE=InnoDB;

CREATE TABLE order_comment_attachments (
  id            BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  comment_id    BIGINT UNSIGNED NOT NULL,
  file_store_id BIGINT UNSIGNED NOT NULL,
  FOREIGN KEY (comment_id) REFERENCES order_comments(id),
  FOREIGN KEY (file_store_id) REFERENCES file_store(id)
) ENGINE=InnoDB;

-- 'order_comment_media' file_upload_contexts row, the zoho_* company_settings
-- rows, and the manage_email_templates permission are seeded in seed.sql,
-- not here — schema.sql stays structure-only for everything added from
-- Section AI onward (they used to also be inserted here, which duplicated
-- seed.sql's own rows and made a fresh import fail on the second file with
-- a duplicate-key error; fixed 2026-09-25).

ALTER TABLE email_templates
  ADD COLUMN is_active  TINYINT(1) NOT NULL DEFAULT 1 AFTER footer,
  ADD COLUMN created_by BIGINT UNSIGNED NULL AFTER is_active,
  ADD COLUMN created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP AFTER created_by;

ALTER TABLE users
  ADD COLUMN email_signature TEXT NULL AFTER phone;

-- ================================================================
-- SECTION AJ — CLIENT REORDER REQUESTS (added 2026-09-26)
-- A client wants to place a repeat order from one they've already placed
-- (even long after it closed) without re-typing everything from scratch,
-- and without the request skipping staff review the way a brand-new order
-- never does anywhere else in this system. Deliberately its own table
-- rather than reusing client_intake_submissions (that form asks for
-- company legal name/billing address/VAT-EORI — onboarding fields that
-- make no sense for an existing client with an existing order on file).
-- The client may edit/add/remove product lines when submitting; every
-- other commercial term (incoterm, currency, ports, payment preset) comes
-- from the source order unchanged — staff can still adjust those on the
-- resulting order after approval, same as any freshly created order.
-- ================================================================
CREATE TABLE order_reorder_requests (
  id                BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  client_id         BIGINT UNSIGNED NOT NULL,
  source_order_id   BIGINT UNSIGNED NOT NULL,
  new_order_id      BIGINT UNSIGNED NULL,        -- set once approved and the new order exists
  notes             TEXT NULL,                   -- client's free-text note (e.g. "same as before, 2 extra cartons")
  status            ENUM('pending','approved','rejected') NOT NULL DEFAULT 'pending',
  submitted_at      TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  reviewed_by       BIGINT UNSIGNED NULL,
  reviewed_at       TIMESTAMP NULL,
  rejection_reason  VARCHAR(500) NULL,
  FOREIGN KEY (client_id) REFERENCES clients(id),
  FOREIGN KEY (source_order_id) REFERENCES orders(id),
  FOREIGN KEY (new_order_id) REFERENCES orders(id),
  FOREIGN KEY (reviewed_by) REFERENCES users(id),
  INDEX idx_reorder_requests_status (status)
) ENGINE=InnoDB;

-- Product lines for a reorder request — pre-filled from the source order's
-- order_products, client-editable before submission. hs_code/unit_price
-- are nullable here (never client-set) — staff fills in anything missing
-- when approving, same validation as a brand-new order (HS code must
-- already be on the master list before the resulting order can be created).
CREATE TABLE order_reorder_request_products (
  id                    BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  reorder_request_id    BIGINT UNSIGNED NOT NULL,
  line_no               INT NOT NULL,
  description           VARCHAR(500) NOT NULL,
  dimensions            VARCHAR(150) NULL,
  finish                VARCHAR(150) NULL,
  quantity              DECIMAL(14,3) NULL,
  quantity_is_tbc       TINYINT(1) NOT NULL DEFAULT 0,
  unit                  VARCHAR(20) NULL,
  unit_price            DECIMAL(14,2) NULL,
  hs_code               VARCHAR(20) NULL,
  FOREIGN KEY (reorder_request_id) REFERENCES order_reorder_requests(id)
) ENGINE=InnoDB;

-- ================================================================
-- SECTION AK — SUPPLIER PO SIGNING TIMESTAMP (added 2026-09-26)
-- ================================================================
-- Closes a Reports gap: the new Supplier Performance report needs to
-- measure how long a supplier takes to sign their PO (created_at ->
-- signed_at), but confirmSupplierSigned() previously only ever flipped
-- order_supplier_po.status to 'signed' with no timestamp recorded for
-- when that happened.
ALTER TABLE order_supplier_po
  ADD COLUMN signed_at TIMESTAMP NULL;

-- ================================================================
-- SECTION AL — HS CODE BULK IMPORT + PRODUCT GUIDE (added 2026-09-27)
-- ================================================================
-- The HS Code Master List (Section AB) only ever supported adding one
-- code at a time — genuinely painful when onboarding a real customs
-- reference sheet with a dozen-plus codes at once. usage_note lets a
-- code carry its own short "when to use this one" guidance (mirrors the
-- Product Guide sheet a real HS-code reference workbook ships with,
-- condensed to per-code text); hs_code_product_examples digitizes that
-- same sheet's product-name -> code mapping wholesale, since it's keyed
-- by product name rather than by code (and a single product row can
-- legitimately point at more than one candidate code, e.g. "flat blank
-- vs. pre-shaped blank" — deliberately left as free text rather than a
-- second foreign key, since resolving it to one exact code needs a human
-- to look at the actual SKU). Both are read-only reference material for
-- whoever is about to pick an HS code for a new product line — most
-- useful for a fresher who has never had to classify one before.
ALTER TABLE hs_codes
  ADD COLUMN usage_note VARCHAR(500) NULL;

CREATE TABLE hs_code_product_examples (
  id                  BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  product_description VARCHAR(255) NOT NULL,
  code_reference      VARCHAR(50) NOT NULL,   -- usually one code; occasionally "code1 / code2" when it genuinely depends on the SKU
  note                VARCHAR(500) NULL,
  sort_order          INT NOT NULL DEFAULT 0,
  created_by          BIGINT UNSIGNED NULL,
  created_at          TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (created_by) REFERENCES users(id)
) ENGINE=InnoDB;

-- ================================================================
-- SECTION AM — EXPENSE-TO-ORDER LINKING (added 2026-09-27)
-- ================================================================
-- ca_export_benefits (Section within CA Phase 8) already had a nullable
-- order_id — a claim can be tied to the specific order that earned it.
-- ca_expenses had no such column at all: every expense (ECGC insurance,
-- CHA, third-party inspection, transport, ...) was a one-way Zoho Books
-- import with no way to say "this expense belongs to order X", even
-- though a real expense like a per-shipment inspection fee obviously
-- does. Since Zoho Books itself has no concept of this app's order IDs,
-- linking has to be a manual, local-only step (CaController::
-- linkExpenseToOrder(), by order reference) — never pushed back to Zoho.
-- Mirrors ca_export_benefits.order_id exactly: nullable, FK to orders,
-- unlinking (setting it back to NULL) is always allowed to correct a
-- mis-link.
ALTER TABLE ca_expenses
  ADD COLUMN order_id BIGINT UNSIGNED NULL AFTER id,
  ADD FOREIGN KEY (order_id) REFERENCES orders(id);

-- ================================================================
-- SECTION AN — INTERNAL-ONLY CA FINANCIAL ANNEXURE (added 2026-09-30)
-- ================================================================
-- Government export benefits (RODTEP etc.) and expenses (ECGC insurance,
-- inspection fees, CHA, transport, ...) linked to an order (Section AM
-- and CA Phase 8) must NEVER reach a client-facing document — but staff
-- sometimes need them collected into one printable internal record for a
-- specific order. This is a hard, structural separation, not a checkbox
-- on an existing buyer document:
--   - ca_internal_doc_enabled defaults OFF for every order and can only
--     be flipped by someone holding the new ca_internal_doc_manage
--     permission (CaController::toggleInternalDoc()).
--   - The resulting document is its own document_types row (CAFIN,
--     category='internal') — the exact same mechanism this schema
--     already uses to keep SUPPO/BLI/COOPREP/AMD/checklists out of
--     DocumentRepository::customerFacingForOrder() (category =
--     'customer_facing' filter), so it is excluded from the client
--     portal by construction, not by a setting that could be
--     misconfigured. See DocumentGenerationService::
--     generateCaInternalAnnexure().
ALTER TABLE orders
  ADD COLUMN ca_internal_doc_enabled TINYINT(1) NOT NULL DEFAULT 0 AFTER active_amendment_id;

-- ================================================================
-- SECTION AO — DISPUTE REPLIES + GRANULAR DISPUTE PERMISSIONS
-- (added 2026-09-30)
-- ================================================================
-- Every Dispute action (view log, raise, change status, attach evidence)
-- plus the client-facing "enable dispute button" toggle on orders used to
-- share the single generic manage_orders permission. Two new permissions
-- replace that: manage_disputes (view/manage/enable — Admin/MD/ED and any
-- explicitly-granted privileged role only, NOT auto-inherited from
-- manage_orders) and respond_to_disputes (post a reply — grantable to
-- day-to-day sales roles independently of manage_disputes). See
-- docs/seed.sql for the grants.
--
-- dispute_replies is a flat, append-only reply thread scoped to one
-- dispute (FK dispute_id, not order_id) — deliberately NOT the same table
-- as order_comments (Section AI): that table's client-auto-email and
-- email_sent bookkeeping are order-progress-chat-specific side effects a
-- dispute reply must not inherit. A dispute's replies are reached from
-- the order's own Disputes screen, so the order's full history already
-- includes its disputes and their replies.
-- ================================================================
CREATE TABLE dispute_replies (
  id                BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  dispute_id        BIGINT UNSIGNED NOT NULL,
  author_user_id    BIGINT UNSIGNED NOT NULL,
  body              TEXT NOT NULL,
  created_at        TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (dispute_id) REFERENCES disputes(id),
  FOREIGN KEY (author_user_id) REFERENCES users(id)
) ENGINE=InnoDB;

-- ================================================================
-- SECTION AP — REORDER-TO-SUPPLIER LINKING + ORDER PROFITABILITY
-- (added 2026-09-30)
-- ================================================================
-- Repeat-order linkage: duplicated_from_order_id records which order a
-- repeat order was created from, whether via a staff Duplicate Order
-- action or an approved client reorder request (both go through
-- OrderDuplicationService::duplicate()). order_reorder_requests already
-- had its own source_order_id/new_order_id pair for that one path, but
-- this column is the general-purpose version, set for every duplication
-- path, so the order page itself can show a duplicated-from-Order-X note
-- without caring which path created it.
--
-- OrderDuplicationService::duplicate() also now carries the source
-- order Supplier PO (if any) forward onto the new order as a fresh
-- order_supplier_po row with status draft: same supplier and pricing,
-- a brand-new supplier_po_reference, nothing sent anywhere. This is the
-- only path that ever inserts a draft-status row (the normal Stage 5
-- flow in OrderController::saveSupplierPo() always inserts issued), so
-- status draft plus a non-null duplicated_from_order_id on the order
-- itself is sufficient to identify a carried-over draft on the order
-- page, with no separate link column needed on order_supplier_po itself.
ALTER TABLE orders
  ADD COLUMN duplicated_from_order_id BIGINT UNSIGNED NULL AFTER ca_internal_doc_enabled;
ALTER TABLE orders
  ADD FOREIGN KEY (duplicated_from_order_id) REFERENCES orders(id);

-- Order Profitability Sheet: manually-recorded cost lines not already
-- captured elsewhere in the schema (supplier cost lives in
-- order_supplier_po.total_payable_inr, ocean freight/insurance in
-- order_freight — OrderProfitabilityService pulls those automatically,
-- nothing is double-entered here). Everything below is assumed INR, same
-- convention as order_supplier_po, since these are domestic costs NexaCrest
-- itself pays (CHA, port handling, bank charges, etc.) — see
-- OrderProfitabilityService's docblock for the full assumption list.
-- ecgc_insurance and due_diligence cover the two extra "government
-- benefits/expenses" categories asked for beyond the existing RODTEP/Duty
-- Drawback/RoSCTL benefit schemes in ca_export_benefits (those two are
-- expenses NexaCrest pays out, not benefits it claims back, so they
-- belong here rather than in that claim-tracking table).
CREATE TABLE order_cost_entries (
  id            BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  order_id      BIGINT UNSIGNED NOT NULL,
  category      ENUM('ecgc_insurance','due_diligence','inland_transport','cha_charges',
                      'documentation','port_charges','bank_charges','commission',
                      'packing_crates','other') NOT NULL,
  description   TEXT NULL,                       -- QA R11-N06 (2026-12-02i): was VARCHAR(255); the D-212 associate description can be longer
  amount_inr    DECIMAL(14,2) NOT NULL,
  incurred_at   DATE NULL,
  recorded_by   BIGINT UNSIGNED NOT NULL,
  created_at    TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (order_id) REFERENCES orders(id),
  FOREIGN KEY (recorded_by) REFERENCES users(id),
  INDEX idx_order_cost_entries_order (order_id)
) ENGINE=InnoDB;

-- manage_order_financials permission itself is seeded in seed.sql
-- (permissions + role_permissions), same as every other permission — see
-- that file's own comment for the default-grant reasoning.
-- ================================================================

-- ================================================================
-- SECTION AQ — LOGISTICS PARTNERS DIRECTORY (CHA / TRANSPORTATION)
-- (added 2026-10-01)
-- ================================================================
-- A CHA (Customs House Agent) and a transporter are sometimes the same
-- company and sometimes two separate ones — service_type records which
-- service(s) a given partner actually provides, rather than forcing a
-- combined provider to be entered twice as two unrelated rows. Standalone
-- master data, like suppliers/hs_codes: not yet linked to a specific
-- order or cost entry (deliberately, per the initial scope — see
-- docs/SOP), and so carries neither is_test_data nor is_sample_data,
-- matching those two tables' own precedent.
CREATE TABLE logistics_partners (
  id                       BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  partner_name             VARCHAR(255) NOT NULL,
  service_type             ENUM('cha','transportation','both','freight_forwarder') NOT NULL,  -- freight_forwarder: owner request 2026-10-27
  address                  VARCHAR(500) NULL,
  city                     VARCHAR(120) NULL,
  state                    VARCHAR(120) NULL,
  phone                    VARCHAR(30) NULL,
  whatsapp_number          VARCHAR(30) NULL,
  email                    VARCHAR(255) NULL,
  contact_person_name      VARCHAR(150) NULL,
  contact_person_phone     VARCHAR(30) NULL,
  contact_person_whatsapp  VARCHAR(30) NULL,
  gstin                    VARCHAR(20) NULL,
  pan                      VARCHAR(20) NULL,
  notes                    VARCHAR(1000) NULL,
  is_active                TINYINT(1) NOT NULL DEFAULT 1,
  created_by               BIGINT UNSIGNED NULL,
  created_at               TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at               TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  FOREIGN KEY (created_by) REFERENCES users(id)
) ENGINE=InnoDB;

-- manage_logistics_partners permission itself is seeded in seed.sql
-- (permissions + role_permissions), same as every other permission.
-- ================================================================

-- ================================================================
-- SECTION AR — COMPLIANCE / PRE-CLOSURE TASK CHECKLIST
-- (added 2026-10-01)
-- ================================================================
-- A small, admin-managed checklist of compliance/pre-closure tasks per
-- order (ECGC cover, pre-shipment inspection, fumigation/phytosanitary
-- certification, buyer due diligence, etc.) — "the person who has
-- permission to close the order must able to see this otherwise no
-- meaning for this." compliance_task_types is the admin-editable list of
-- task names (seeded with five defaults in seed.sql, more addable later);
-- order_compliance_tasks is the per-order status against each type. A
-- missing row for a given order+task_type pair means not_started — rows
-- are only written the first time staff actually touch that task on that
-- order, so a brand-new order needs zero rows. Visibility of the whole
-- checklist (and every write action on it) is gated on the existing
-- close_orders permission plus Super Admin — no new permission needed for
-- that; manage_compliance_task_types (seeded in seed.sql) gates only the
-- separate admin screen that edits the task-type list itself.
CREATE TABLE compliance_task_types (
  id                BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name              VARCHAR(150) NOT NULL,
  is_active         TINYINT(1) NOT NULL DEFAULT 1,
  created_by        BIGINT UNSIGNED NULL,
  created_at        TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at        TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  FOREIGN KEY (created_by) REFERENCES users(id)
) ENGINE=InnoDB;

CREATE TABLE order_compliance_tasks (
  id                BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  order_id          BIGINT UNSIGNED NOT NULL,
  task_type_id      BIGINT UNSIGNED NOT NULL,
  status            ENUM('not_started','pending_approval','approved','skipped') NOT NULL DEFAULT 'not_started',
  skip_reason       VARCHAR(500) NULL,
  resolved_at       TIMESTAMP NULL,
  resolved_by       BIGINT UNSIGNED NULL,
  created_at        TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at        TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uniq_order_task (order_id, task_type_id),
  FOREIGN KEY (order_id) REFERENCES orders(id),
  FOREIGN KEY (task_type_id) REFERENCES compliance_task_types(id),
  FOREIGN KEY (resolved_by) REFERENCES users(id)
) ENGINE=InnoDB;

-- manage_compliance_task_types permission itself is seeded in seed.sql
-- (permissions + role_permissions), same as every other permission. The
-- five default task_type rows are also seeded there.
-- ================================================================

-- ================================================================
-- SECTION AS — MAIL REDIRECT & CC (added 2026-10-02)
-- Independent of Test Mode (Section V) — a separate switch so staff can
-- rehearse real outgoing mail (CC lists, templates, attachments) without
-- turning on the whole Test Mode sandbox. When mail_redirect_enabled is
-- on, every non-security outbound email is sent to mail_redirect_address
-- instead of its real recipient — same "security emails are exempt"
-- carve-out as TestModeService::resolveEmailRecipient(), for the same
-- reason (2FA/reset must never be redirectable, or staff could lock
-- themselves out). mail_cc_emails/mail_default_cc_email are CC'd onto
-- every non-security email regardless of whether redirect is on.
--
-- requires_super_admin follows the same shape as is_protected but is a
-- distinct, simpler concept: is_protected needs an explicit per-edit
-- unlock gesture from ANY authorized editor; requires_super_admin simply
-- refuses the edit outright unless the acting user is an effective Super
-- Admin (SuperAdminService::isEffective()) — appropriate here because CC
-- recipients are a standing list that silently sees every client email,
-- so expanding it is a Super-Admin-only action, not a routine settings
-- change anyone with manage_company_settings can make.
ALTER TABLE company_settings
  MODIFY COLUMN value_type ENUM('string','number','boolean','date','json','email','email_list') NOT NULL DEFAULT 'string';
ALTER TABLE company_settings
  ADD COLUMN requires_super_admin TINYINT(1) NOT NULL DEFAULT 0 AFTER is_protected;
-- Seed keys (see seed.sql): mail_redirect_enabled, mail_redirect_address,
-- mail_cc_emails, mail_default_cc_email.
-- ================================================================

-- ================================================================
-- SECTION AT — ANNEXURE A CONTENT MODE (added 2026-10-03)
-- Annexure A used to mean exactly one thing — the structured per-product
-- spec table (order_annexure_products/order_annexure_images). Real usage
-- is broader: sometimes what the buyer and seller actually agreed on is
-- free-form text (special terms, a pasted clause, reference notes) that
-- doesn't fit a product-spec row at all. annexure_mode lets staff choose,
-- per order, whether Annexure A shows the structured Product Specification
-- view, a free-form Additional Terms rich-text block, or both (Product
-- Specification first, then Additional Terms — see
-- DocumentDataAssembler::annexureFlagsBlock()). Defaulting to 'SPEC' keeps
-- every existing order's generated documents byte-for-byte unchanged.
ALTER TABLE orders
  ADD COLUMN annexure_mode ENUM('SPEC','TERMS','BOTH') NOT NULL DEFAULT 'SPEC' AFTER include_annexure_a;

-- One free-form rich-text block per order (not per-product — this is a
-- whole-annexure "additional terms" blob, not a per-item note).
-- content_html is staff-authored via a contenteditable WYSIWYG editor and
-- is HTML-sanitized (allowlist: basic text formatting, lists, tables,
-- links, and <img> with embedded data: URIs only — no <script>, no
-- event-handler attributes, no remote image/iframe/video embeds) both at
-- save time (AnnexureTermsSanitizer/annexureTermsSanitizer) and again at
-- document-generation read time, since this HTML is later emitted
-- unescaped (|raw / |safe) into every generated PDF and DOCX — a stored-
-- XSS-shaped surface if either sanitization pass were ever skipped.
-- Video/audio is deliberately not supported: a generated PDF/DOCX cannot
-- play embedded media, so the sanitizer strips <video>/<audio> entirely
-- rather than keep something it can never actually render.
CREATE TABLE order_annexure_terms (
  id            BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  order_id      BIGINT UNSIGNED NOT NULL UNIQUE,
  content_html  LONGTEXT NULL,
  updated_by    BIGINT UNSIGNED NULL,
  updated_at    TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  FOREIGN KEY (order_id) REFERENCES orders(id),
  FOREIGN KEY (updated_by) REFERENCES users(id)
);
-- ================================================================

-- ================================================================
-- SECTION AU — DEFERRED-MAIL ADMIN CONTROLS + OC ACKNOWLEDGMENT OVERRIDE
-- CONFIGURABILITY (added 2026-10-07)
-- Two independent problems surfaced during live testing: (1) nothing could
-- turn off the always-on Level-1/Level-2 email approval queue for a small
-- team, or kill outbound sending entirely while diagnosing a hosting SMTP
-- issue; (2) the Stage 4 "buyer acknowledged the Order Confirmation"
-- override only worked once an order_oc_acknowledgments row already
-- existed (i.e. only after a send had actually completed) — so if sending
-- was itself broken, staff had no way to move the order past Stage 4 at
-- all, exactly the trap a non-tech-savvy or unresponsive buyer can also
-- create. All five settings below are company_settings rows — no ALTER
-- needed for them (see Section A); only the new permission below is new
-- schema.
-- ================================================================
-- Seed keys (see seed.sql): email_testing_mode (D-280, replaced mail_sending_enabled), mail_approval_queue_enabled,
-- oc_ack_override_restricted, oc_ack_auto_confirm_hours.
-- New permission (see seed.sql): override_buyer_acknowledgment — only
-- consulted when oc_ack_override_restricted is '1'; when '0' (default),
-- the existing manage_orders permission alone is enough, as before.
-- ================================================================

-- ================================================================
-- SECTION AV — STAFF CLIENT-PORTAL IMPERSONATION (added 2026-10-07)
-- A client who cannot use the portal themselves (no email, not
-- tech-comfortable, or an order that hasn't reached Stage 3 yet so no
-- client_logins row exists at all) otherwise has no way for staff to act
-- on their behalf in the portal — e.g. to e-sign a Buyer PO or acknowledge
-- an Order Confirmation when the client has asked staff to just handle it.
-- Three independent gates, all off/unset by default so nothing changes
-- for any installation until an admin deliberately opts in:
--   1. company_settings.client_impersonation_enabled — a global kill
--      switch for the whole feature.
--   2. clients.allow_staff_impersonation — per-client; only a client
--      explicitly marked this way can ever be impersonated, even with (1)
--      and (3) both satisfied.
--   3. the impersonate_client permission — who may use the feature at all,
--      assignable per role/user like any other permission.
-- Impersonation deliberately does NOT require a client_logins row to
-- exist — it's a separate, staff-initiated channel into the portal, not a
-- stand-in for the client's own password login, so it works even before
-- Stage 3 provisioning.
-- ================================================================
ALTER TABLE clients
  ADD COLUMN allow_staff_impersonation TINYINT(1) NOT NULL DEFAULT 0 AFTER is_sample_data;
-- Seed keys (see seed.sql): client_impersonation_enabled.
-- New permission (see seed.sql): impersonate_client.
-- ================================================================

-- ================================================================
-- Section AW (2026-10-07) — Batch 3 #3: per-payment-leg exchange rate.
-- order_payment_status.assumed_exchange_rate was a single rate shared by
-- all three settlement legs (advance/balance/freight), set once — but in
-- practice advance, balance and freight each clear on different dates,
-- often months apart, with a genuinely different market rate each time.
-- Showing a forex gain/(loss) for the balance leg against a rate that was
-- really only ever observed for the advance leg produces a number with no
-- real meaning. Replaced with one rate per leg, captured at the same time
-- staff would naturally have it (alongside that leg's own INR actual),
-- same "never used to derive the INR actual itself, only to show forex
-- gain/loss once it's recorded" contract as before.
-- ================================================================
ALTER TABLE order_payment_status
  ADD COLUMN advance_exchange_rate          DECIMAL(10,4) NULL AFTER assumed_exchange_rate_set_by,
  ADD COLUMN advance_exchange_rate_set_at   TIMESTAMP NULL AFTER advance_exchange_rate,
  ADD COLUMN advance_exchange_rate_set_by   BIGINT UNSIGNED NULL AFTER advance_exchange_rate_set_at,
  ADD COLUMN balance_exchange_rate          DECIMAL(10,4) NULL AFTER advance_exchange_rate_set_by,
  ADD COLUMN balance_exchange_rate_set_at   TIMESTAMP NULL AFTER balance_exchange_rate,
  ADD COLUMN balance_exchange_rate_set_by   BIGINT UNSIGNED NULL AFTER balance_exchange_rate_set_at,
  ADD COLUMN freight_exchange_rate          DECIMAL(10,4) NULL AFTER balance_exchange_rate_set_by,
  ADD COLUMN freight_exchange_rate_set_at   TIMESTAMP NULL AFTER freight_exchange_rate,
  ADD COLUMN freight_exchange_rate_set_by   BIGINT UNSIGNED NULL AFTER freight_exchange_rate_set_at;
-- Backfill: carry any already-recorded single rate forward onto all three
-- legs, so an order with a rate on file doesn't silently lose it — it was
-- genuinely the best (only) estimate the business had for every leg at
-- the time it was entered.
UPDATE order_payment_status
  SET advance_exchange_rate = assumed_exchange_rate, advance_exchange_rate_set_at = assumed_exchange_rate_set_at, advance_exchange_rate_set_by = assumed_exchange_rate_set_by,
      balance_exchange_rate = assumed_exchange_rate, balance_exchange_rate_set_at = assumed_exchange_rate_set_at, balance_exchange_rate_set_by = assumed_exchange_rate_set_by,
      freight_exchange_rate = assumed_exchange_rate, freight_exchange_rate_set_at = assumed_exchange_rate_set_at, freight_exchange_rate_set_by = assumed_exchange_rate_set_by
  WHERE assumed_exchange_rate IS NOT NULL;
ALTER TABLE order_payment_status
  DROP COLUMN assumed_exchange_rate,
  DROP COLUMN assumed_exchange_rate_set_at,
  DROP COLUMN assumed_exchange_rate_set_by;
-- ================================================================

-- ================================================================
-- Section AX (2026-10-07) — Batch 3 #12: client-level agreement T&C
-- footer. Some buyers negotiate a clause specific to their own
-- commercial agreement with NexaCrest (e.g. an inspection right, a
-- specific dispute-resolution forum) that isn't part of the company's
-- general numbered T&C list and shouldn't be added there for every
-- other buyer. Stored once per client, shown as an unnumbered footer
-- note on every document generated for that client (QT/PI/OC/BUYERPO/CI)
-- — rendered even for CI, which otherwise has no numbered T&C clauses
-- seeded at all (see _layout.html.twig's terms_section block).
-- ================================================================
ALTER TABLE clients
  ADD COLUMN agreement_footer_text TEXT NULL AFTER allow_staff_impersonation;
-- ================================================================

-- ================================================================
-- END OF SCHEMA — 71 tables. All open schema questions resolved
-- 2026-09-18 (see ARCHITECTURE.md). Ready for Phase A build.
-- Section L (protected fields) added 2026-09-19.
-- Section M (signatories & designations) added 2026-09-20.
-- Section N (Super Admin tier) added 2026-09-20.
-- Section O (client portal) added 2026-09-20.
-- Section P (document data-integrity snapshot) added 2026-09-21.
-- Section Q (working-days calculator & holiday calendar) added 2026-09-21.
-- Section R (internal reference library) added 2026-09-21.
-- Section S (buyer PO / supplier PO acknowledgment evidence) added 2026-09-21.
-- Section T (supplier sample-data flag) added 2026-09-21.
-- Section U (product interface / internal product catalog) added 2026-09-21.
-- Section V (test mode) added 2026-09-22.
-- Section W (order archiving) added 2026-09-23.
-- Section X (role & permission management) added 2026-09-23.
-- Section Y (custom reference library entries) added 2026-09-23.
-- Section Z (protected founder accounts) added 2026-09-23.
-- Section AA (client self-correction + PI-stage intake) added 2026-09-23.
-- Section AB (HS code master list) added 2026-09-24.
-- Section AC (client data lock) added 2026-09-24.
-- Section AD (client payment self-report) added 2026-09-24.
-- Section AE (buyer OC acknowledgment) added 2026-09-24.
-- Section AF (per-order dispute visibility toggle) added 2026-09-24.
-- Section AG (reference number sequence counter) added 2026-09-24.
-- Section AH (client-facing document revision number) added 2026-09-24.
-- Section AI (order progress chat, email template CRUD, per-user
-- signature, Zoho Mail integration) added 2026-09-24.
-- Section AJ (client reorder requests) added 2026-09-26.
-- Section AK (supplier PO signing timestamp) added 2026-09-26.
-- Wet-signature-required flags (wet_signature_required_buyer_po,
-- wet_signature_required_supplier_po) added 2026-09-26 as company_settings
-- rows in seed.sql — no ALTER needed, company_settings is already a
-- key-value table (see Section A).
-- Section AL (HS code bulk import + product guide) added 2026-09-27.
-- Section AM (expense-to-order linking) added 2026-09-27.
-- Section AN (internal-only CA financial annexure) added 2026-09-30.
-- Section AO (dispute replies + granular dispute permissions) added 2026-09-30.
-- Section AP (reorder-to-supplier linking + order profitability) added 2026-09-30.
-- Section AQ (logistics partners directory) added 2026-10-01.
-- Section AR (compliance/pre-closure task checklist) added 2026-10-01.
-- Section AS (mail redirect & CC) added 2026-10-02.
-- Section AT (Annexure A content mode: Spec/Terms/Both) added 2026-10-03.
-- Section AU (deferred-mail admin controls + OC acknowledgment override
-- configurability) added 2026-10-07.
-- Section AV (staff client-portal impersonation) added 2026-10-07.
-- Section AW (per-payment-leg exchange rate) added 2026-10-07.
-- Section AX (client-level agreement T&C footer) added 2026-10-07.
-- Section AY (RBAC scoping: Reference Library categories + view-only
-- clients/orders tier) added 2026-10-07.
-- Section AZ (additional documents — order/client level) added 2026-10-07.
-- ================================================================

-- ================================================================
-- SECTION AY — RBAC SCOPING: REFERENCE LIBRARY CATEGORIES + VIEW-ONLY
-- CLIENTS/ORDERS TIER (added 2026-10-07)
-- ================================================================
-- Part 1 — Reference Library categories. Until now every custom Reference
-- Library entry (Section Y) was visible to every authenticated staff
-- member, with no way to restrict a category of material (e.g. CA/
-- Accounts-only working papers) to the roles that should actually see it.
-- A category is optional (NULL = uncategorized, visible to everyone, same
-- as today's behaviour — fully backward compatible) and carries an
-- optional required_permission: when set, only a user who holds that
-- permission key can see documents filed under the category. The fixed 8
-- internal_reference_docs (SOPs, Stage Gate Reference, etc.) are
-- deliberately left uncategorized — they're system-wide reference
-- material every staff member needs, not scoped content.
CREATE TABLE reference_library_categories (
  id                  BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name                VARCHAR(100) NOT NULL UNIQUE,
  required_permission VARCHAR(100) NULL,
  created_at          TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

ALTER TABLE reference_library_documents
  ADD COLUMN category_id BIGINT UNSIGNED NULL AFTER title,
  ADD FOREIGN KEY (category_id) REFERENCES reference_library_categories(id);

-- Part 2 — view-only clients/orders tier. manage_orders has, until now,
-- been the single gate for BOTH viewing and editing the Orders and
-- Clients modules — there was no way to let someone look without also
-- being able to touch anything. Two new permissions, view_orders and
-- view_clients (seeded in docs/seed.sql, alongside every other permission
-- row — this file is DDL-only), are granted ALONGSIDE manage_orders
-- (never instead of it) wherever a route should also admit a read-only
-- visitor: see PermissionCheck::requiresAny() at the /orders,
-- /orders/{id}, /clients, /clients/inactive and /clients/{id} routes.
-- Every mutating route (create/edit/archive/payment/etc.) is left exactly
-- as manage_orders-only (or its existing finer siblings —
-- manage_payments, manage_shipping, close_orders, ...) — these two
-- permissions only ever widen who can look, never who can act.
-- ================================================================

-- ================================================================
-- SECTION AZ — ADDITIONAL DOCUMENTS (ORDER/CLIENT LEVEL) (added 2026-10-07)
-- ================================================================
-- Batch 3 #13b. Free-form, ad-hoc file attachments that don't fit any of
-- the fixed document types (QT/PI/OC/...) or the order-progress chat
-- thread's media (Section AI) — e.g. a buyer's own certificate template, a
-- signed NDA, a special packing-instruction sheet a client emailed in.
-- Rather than a new table, this reuses file_store (which already carries
-- client_id/order_id, document_type_label — used here as the staff-
-- entered title — received_from, notes, and the never-delete-the-row-
-- for-real is_active soft-delete flag: exactly this feature's shape).
-- The one addition is a marker column so this feature's own list (shown
-- on the order/client page) can be queried without pulling in every other
-- RECEIVED/GENERATED file_store row (buyer PO copies, dispute documents,
-- generated PDFs, etc.) that already lives in the same table.
-- ================================================================
ALTER TABLE file_store
  ADD COLUMN is_additional_document TINYINT(1) NOT NULL DEFAULT 0 AFTER notes;
-- New file_upload_contexts rows (see seed.sql): order_additional_document,
-- client_additional_document. No new permission — add/remove stays
-- manage_orders-only (consistent with every other mutating order/client
-- action); viewing the list follows the surrounding page's own permission
-- (manage_orders, or view_orders/view_clients per Section AY). The
-- existing generic /file-store/{id}/download route is widened the same
-- way so a view-only visitor can open what they can already see listed.
-- ================================================================

-- ================================================================
-- SECTION BA — LEGAL TERMS & DEFINITIONS (admin-configurable, same
-- pattern as tc_clauses) + BUYER/CONSIGNEE/NOTIFY PARTY SPLIT
-- (added 2026-10-07)
-- ================================================================
-- Source: NexaCrest_Developer_Spec.txt (authoritative) + NexaCrest_Change_Log.txt,
-- reference_templates/ (bundled in-repo, see reference_templates/README.md).
--
-- 1. tc_clauses gains two columns so the SAME admin-manageable clause
--    table (not a new hardcoded Twig partial) can also drive the new
--    "N. LEGAL TERMS & DEFINITIONS" section's two boxes, and so a
--    clause's visibility can depend on the order's own payment-preset
--    trigger rather than always showing:
--      clause_group:   which part of the document a clause renders in.
--        'standard'     - the existing numbered T&C body (unchanged
--                         behaviour for every pre-existing row).
--        'legal_terms'  - the red "LEGAL TERMS" box in the new section.
--        'definitions'  - the blue "DEFINITIONS" box in the new section.
--      visibility_rule: admin-configurable condition, evaluated against
--        the order's own payment_presets.balance_trigger_option at
--        generation time (DocumentGenerationService::resolveTerms()).
--        'always'                         - no condition (default; every
--                                           pre-existing row keeps this).
--        'balance_trigger_before_shipment' - only for an order whose
--                                           preset is A_BEFORE_SHIPMENT.
--        'balance_trigger_against_bl'      - only for an order whose
--                                           preset is B_AGAINST_BL.
--    This is how the Bill of Lading Policy clause is scoped: it only
--    makes commercial sense once balance is collected against the BL
--    (Tier 2) — a Tier 1 order (balance before shipment) has no need to
--    withhold the BL at all, so the clause is hidden for it. Which rule
--    applies to which clause is itself an ordinary clause edit (status/
--    visibility_rule), never a code change.
-- ================================================================
ALTER TABLE tc_clauses
  ADD COLUMN clause_group ENUM('standard','legal_terms','definitions') NOT NULL DEFAULT 'standard' AFTER clause_text,
  ADD COLUMN visibility_rule ENUM('always','balance_trigger_before_shipment','balance_trigger_against_bl') NOT NULL DEFAULT 'always' AFTER clause_group;

-- 2. clients — structured Buyer/Consignee/Notify Party addressing.
--    Billing address gets an OPTIONAL structured breakdown alongside the
--    existing flat `billing_address` (never removed — still what every
--    other screen/report in the app reads); the new line1/2/city/postcode
--    columns are used by the new split Buyer Details section when
--    present and fall back to the flat field when blank, so no existing
--    client record needs migrating.
--
--    Consignee gets a real "Same as Buyer?" flag (consignee_same_as_buyer,
--    default 1/checked) — when set, EVERY consignee field resolves
--    dynamically from the buyer's own fields at render time (never a
--    one-time copy, so a later edit to the buyer's details is reflected
--    automatically); existing consignee_name/consignee_address stay as
--    the Consignee's "Company Legal Name"/address-line-1 equivalents
--    when the flag is off, with the remaining consignee_* columns below
--    genuinely new (no prior equivalent existed — the old combined
--    Buyer/Consignee block reused the buyer's own contact/phone/email
--    for both parties).
--
--    Notify Party gets the same "Same as Consignee?" pattern
--    (notify_party_same_as_consignee, default 1/checked), resolving from
--    the (already-resolved) Consignee when set; existing flat
--    `notify_party` becomes the Notify Party's own name field when off.
-- ================================================================
ALTER TABLE clients
  ADD COLUMN billing_address_line1 VARCHAR(255) NULL AFTER billing_address,
  ADD COLUMN billing_address_line2 VARCHAR(255) NULL AFTER billing_address_line1,
  ADD COLUMN billing_city VARCHAR(100) NULL AFTER billing_address_line2,
  ADD COLUMN billing_postcode VARCHAR(30) NULL AFTER billing_city,
  ADD COLUMN consignee_same_as_buyer TINYINT(1) NOT NULL DEFAULT 1 AFTER consignee_address,
  ADD COLUMN consignee_address_line1 VARCHAR(255) NULL AFTER consignee_same_as_buyer,
  ADD COLUMN consignee_address_line2 VARCHAR(255) NULL AFTER consignee_address_line1,
  ADD COLUMN consignee_city VARCHAR(100) NULL AFTER consignee_address_line2,
  ADD COLUMN consignee_postcode VARCHAR(30) NULL AFTER consignee_city,
  ADD COLUMN consignee_country VARCHAR(100) NULL AFTER consignee_postcode,
  ADD COLUMN consignee_vat_eori_tax_no VARCHAR(100) NULL AFTER consignee_country,
  ADD COLUMN consignee_contact_person VARCHAR(150) NULL AFTER consignee_vat_eori_tax_no,
  ADD COLUMN consignee_phone VARCHAR(30) NULL AFTER consignee_contact_person,
  ADD COLUMN consignee_email VARCHAR(190) NULL AFTER consignee_phone,
  ADD COLUMN notify_party_same_as_consignee TINYINT(1) NOT NULL DEFAULT 1 AFTER notify_party,
  ADD COLUMN notify_party_address_line1 VARCHAR(255) NULL AFTER notify_party_same_as_consignee,
  ADD COLUMN notify_party_address_line2 VARCHAR(255) NULL AFTER notify_party_address_line1,
  ADD COLUMN notify_party_city VARCHAR(100) NULL AFTER notify_party_address_line2,
  ADD COLUMN notify_party_postcode VARCHAR(30) NULL AFTER notify_party_city,
  ADD COLUMN notify_party_country VARCHAR(100) NULL AFTER notify_party_postcode,
  ADD COLUMN notify_party_contact_person VARCHAR(150) NULL AFTER notify_party_country,
  ADD COLUMN notify_party_phone VARCHAR(30) NULL AFTER notify_party_contact_person,
  ADD COLUMN notify_party_email VARCHAR(190) NULL AFTER notify_party_phone;

-- 3. Document-type rename: 06_DebitNote (was "Freight Debit Note"/FDN —
--    see Change_Log.txt "DOCUMENT RENAMED" + Priority 7). The code stays
--    FDN (every FK, file path, and existing generated-document row keys
--    on it — renaming the code itself would be a breaking, retroactive
--    change for no benefit); only the buyer-facing name/prefix/template
--    text change. See seed.sql for the UPDATE and app/templates/FDN/ for
--    the title/prefix text changes.
-- ================================================================

-- ================================================================
-- SECTION BB — CONSIGNEE/NOTIFY PARTY SELF-SERVICE ON CLIENT-FACING
-- INTAKE FORMS (added 2026-10-08)
-- ================================================================
-- Commit 819910d (Section BA, above) added the structured Consignee/
-- Notify Party "Same as X?" split to the `clients` table and to the
-- staff-only Clients create/edit screens — but a client filling in the
-- public /quotation-details or /pi-details/{token} forms themselves had
-- no way to tell NexaCrest their goods ship to a different consignee, or
-- that a freight forwarder needs notifying — only staff could enter that,
-- after the fact, on the admin Clients screen. This closes that gap:
-- client_intake_submissions and pi_intake_submissions each get their own
-- copy of the same structured columns (never a shared row — a submission
-- is reviewed data staff may edit/reject before it ever touches a real
-- `clients` row), so the client can self-serve the same Consignee/Notify
-- Party split NexaCrest staff already had.
--
-- Quotation-stage (client_intake_submissions) gets Consignee only, never
-- Notify Party — matching the Developer Spec's own document-data
-- requirements (docs/SOP/01-stage1-enquiry-quotation.md: "Notify Party
-- only appears on the documents the Developer Spec defines it for
-- (Proforma Invoice, Packing List, Commercial Invoice) — the Quotation...
-- never show[s] a Notify Party section"), consistent with the Master
-- Reference's "Client Data by Document" sheet which lists Notify Party as
-- "—" (not applicable) for QT.
--
-- PI-stage (pi_intake_submissions) gets BOTH Consignee and Notify Party,
-- replacing the old single free-text consignee_name/consignee_address/
-- notify_party fields' role as the only way to capture this (those three
-- flat columns stay, now meaning "Consignee/Notify Party company name /
-- address-line-1 equivalent when same_as is off" — the exact same
-- backward-compatible pattern Section BA used on `clients` itself).
-- ================================================================
ALTER TABLE client_intake_submissions
  ADD COLUMN consignee_same_as_buyer TINYINT(1) NOT NULL DEFAULT 1 AFTER notes,
  ADD COLUMN consignee_name VARCHAR(255) NULL AFTER consignee_same_as_buyer,
  ADD COLUMN consignee_address_line1 VARCHAR(255) NULL AFTER consignee_name,
  ADD COLUMN consignee_address_line2 VARCHAR(255) NULL AFTER consignee_address_line1,
  ADD COLUMN consignee_city VARCHAR(100) NULL AFTER consignee_address_line2,
  ADD COLUMN consignee_postcode VARCHAR(30) NULL AFTER consignee_city,
  ADD COLUMN consignee_country VARCHAR(100) NULL AFTER consignee_postcode,
  ADD COLUMN consignee_vat_eori_tax_no VARCHAR(100) NULL AFTER consignee_country,
  ADD COLUMN consignee_contact_person VARCHAR(150) NULL AFTER consignee_vat_eori_tax_no,
  ADD COLUMN consignee_phone VARCHAR(30) NULL AFTER consignee_contact_person,
  ADD COLUMN consignee_email VARCHAR(190) NULL AFTER consignee_phone;

ALTER TABLE pi_intake_submissions
  ADD COLUMN consignee_same_as_buyer TINYINT(1) NOT NULL DEFAULT 1 AFTER consignee_address,
  ADD COLUMN consignee_address_line1 VARCHAR(255) NULL AFTER consignee_same_as_buyer,
  ADD COLUMN consignee_address_line2 VARCHAR(255) NULL AFTER consignee_address_line1,
  ADD COLUMN consignee_city VARCHAR(100) NULL AFTER consignee_address_line2,
  ADD COLUMN consignee_postcode VARCHAR(30) NULL AFTER consignee_city,
  ADD COLUMN consignee_country VARCHAR(100) NULL AFTER consignee_postcode,
  ADD COLUMN consignee_vat_eori_tax_no VARCHAR(100) NULL AFTER consignee_country,
  ADD COLUMN consignee_contact_person VARCHAR(150) NULL AFTER consignee_vat_eori_tax_no,
  ADD COLUMN consignee_phone VARCHAR(30) NULL AFTER consignee_contact_person,
  ADD COLUMN consignee_email VARCHAR(190) NULL AFTER consignee_phone,
  ADD COLUMN notify_party_same_as_consignee TINYINT(1) NOT NULL DEFAULT 1 AFTER notify_party,
  ADD COLUMN notify_party_address_line1 VARCHAR(255) NULL AFTER notify_party_same_as_consignee,
  ADD COLUMN notify_party_address_line2 VARCHAR(255) NULL AFTER notify_party_address_line1,
  ADD COLUMN notify_party_city VARCHAR(100) NULL AFTER notify_party_address_line2,
  ADD COLUMN notify_party_postcode VARCHAR(30) NULL AFTER notify_party_city,
  ADD COLUMN notify_party_country VARCHAR(100) NULL AFTER notify_party_postcode,
  ADD COLUMN notify_party_contact_person VARCHAR(150) NULL AFTER notify_party_country,
  ADD COLUMN notify_party_phone VARCHAR(30) NULL AFTER notify_party_contact_person,
  ADD COLUMN notify_party_email VARCHAR(190) NULL AFTER notify_party_phone;

-- ================================================================
-- SECTION BC — BILL OF LADING ENDORSEMENT (added 2026-10-08)
-- ================================================================
-- "Mark Original BLs Endorsed by NexaCrest" (Stage 9, order_shipping.
-- bl_endorsed_at/bl_endorsed_by, added earlier) only ever recorded a
-- timestamp — it never produced the actual printable endorsement text
-- staff need to physically write/stamp on the reverse of each of the 3
-- original BLs ("Pay to the order of (Consignee): ... / BL Number: ... /
-- Vessel / Voyage: ... / Date of Endorsement: ..."), per the business's
-- own BL_Endorsement reference template. order_bl_endorsements is a
-- small, order-scoped CRUD record (one row per order, upsert on save)
-- holding exactly the fields that template needs and that genuinely
-- aren't already captured elsewhere as a single source of truth:
-- Vessel/Voyage (order_shipping keeps vessel_name and voyage_number as
-- two separate columns; the template prints one combined "Vessel /
-- Voyage" line) and Port of Loading (NexaCrest's own fixed origin port,
-- which has no column anywhere — orders.port_of_loading_id is nullable
-- and not reliably set). BL Number and Port of Discharge are editable
-- here too (pre-filled from order_shipping.bl_number / the order's own
-- port of discharge) so staff can correct a typo without hunting through
-- two other screens first. Everything else the endorsement needs — the
-- resolved Consignee ("Pay to the order of"), the latest approved PI/CI
-- document references, the authorised signatory — is read live from
-- existing data at generate time, never duplicated here.
-- ================================================================
CREATE TABLE order_bl_endorsements (
  id                    BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  order_id              BIGINT UNSIGNED NOT NULL UNIQUE,
  bl_number             VARCHAR(60) NULL,
  vessel_voyage         VARCHAR(150) NULL,
  port_of_loading       VARCHAR(150) NULL,
  port_of_discharge     VARCHAR(150) NULL,
  date_of_endorsement   DATE NULL,
  created_by            BIGINT UNSIGNED NULL,
  created_at            TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_by            BIGINT UNSIGNED NULL,
  updated_at            TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  FOREIGN KEY (order_id) REFERENCES orders(id),
  FOREIGN KEY (created_by) REFERENCES users(id),
  FOREIGN KEY (updated_by) REFERENCES users(id)
) ENGINE=InnoDB;


-- ================================================================
-- SECTION BD — DROPDOWN OPTIONS ADMIN SCREEN (added 2026-10-08)
-- ================================================================
-- dropdown_options (defined earlier in this file) was built "admin can
-- add/edit" by its own doc comment, but no admin screen was ever wired
-- up to it — options like container_type/coo_type were only ever
-- editable by hand-editing seed.sql. This adds the permission only; the
-- table's DDL is unchanged. Same tier as manage_hs_codes/
-- manage_logistics_partners: Admin/MD/ED and Super Admin only.
-- ================================================================
INSERT INTO permissions (permission_key, name, description, category) VALUES
  ('manage_dropdown_options', 'Manage dropdown option lists', 'Add, edit, and deactivate the admin-editable option lists used across the app (Container Type, Certificate of Origin Type, etc. — see dropdown_options.list_key). Same tier as manage_hs_codes/manage_logistics_partners: Admin/MD/ED and Super Admin only.', 'catalog');

-- ================================================================
-- SECTION BE — CLIENT AGREEMENT: FILE UPLOAD + EXPIRY (added 2026-10-08)
-- ================================================================
-- Extends the existing agreement_footer_text (Section AX) with an
-- actual uploaded copy of the signed agreement, an expiry date, and a
-- manual force-expire switch. The footer text stays admin-editable from
-- the same screen as before; what's new is that it only actually prints
-- on a document (DocumentDataAssembler::resolveAgreementFooter — see
-- below) while the agreement is genuinely active: not force-expired,
-- and — when an expiry date is set — not yet past it. NULL expiry means
-- no automatic expiry; only the Force Expire button can end it then.
-- Renew re-sets the expiry date (and optionally the file) and clears
-- force_expired; the UI only lets staff click Renew within 30 days of
-- the current expiry date or after it's passed, so a fresh agreement
-- isn't renewed early for no reason, but nothing server-side blocks it —
-- this is a staff workflow nudge, not a security gate, unlike an Admin
-- Override.
-- ================================================================
ALTER TABLE clients
  ADD COLUMN agreement_file_path VARCHAR(500) NULL AFTER agreement_footer_text,
  ADD COLUMN agreement_file_original_name VARCHAR(255) NULL AFTER agreement_file_path,
  ADD COLUMN agreement_uploaded_at TIMESTAMP NULL AFTER agreement_file_original_name,
  ADD COLUMN agreement_expiry_date DATE NULL AFTER agreement_uploaded_at,
  ADD COLUMN agreement_force_expired TINYINT(1) NOT NULL DEFAULT 0 AFTER agreement_expiry_date;

-- ================================================================
-- SECTION BF — QT INTAKE: STRUCTURED BILLING ADDRESS (added 2026-10-08)
-- ================================================================
-- client_intake_submissions (the public Quotation-stage form) only ever
-- had one free-text billing_address box — unlike the Consignee/Notify
-- Party sections on the very same form (Feature A, Section AY-area) and
-- unlike the `clients` table itself (Section BA), both of which already
-- got a structured line1/2/city/postcode breakdown. Documents need these
-- as discrete fields, not one blob, so this adds the same pattern here:
-- billing_address stays (never removed — still what a pre-this-change
-- row has, and what the review screen falls back to), and the new
-- structured columns are used when present, same fallback convention as
-- Section BA. Also backfills clients.billing_country, missing from
-- Section BA's own breakdown (billing_address_line1/2/city/postcode
-- were added there but not country) — an oversight fixed here so the
-- two tables' structured breakdowns finally match column-for-column.
-- ================================================================
ALTER TABLE client_intake_submissions
  ADD COLUMN billing_address_line1 VARCHAR(255) NULL AFTER billing_address,
  ADD COLUMN billing_address_line2 VARCHAR(255) NULL AFTER billing_address_line1,
  ADD COLUMN billing_city VARCHAR(100) NULL AFTER billing_address_line2,
  ADD COLUMN billing_postcode VARCHAR(30) NULL AFTER billing_city,
  ADD COLUMN billing_country VARCHAR(100) NULL AFTER billing_postcode;

ALTER TABLE clients
  ADD COLUMN billing_country VARCHAR(100) NULL AFTER billing_postcode;

-- ================================================================
-- SECTION BG — BUYER ACTION LINK: OC ACKNOWLEDGMENT + BUYER PO UPLOAD
-- WITHOUT A PORTAL ACCOUNT (added 2026-10-14)
-- ================================================================
-- 90-item backlog #75: acknowledging the Order Confirmation and uploading
-- a signed Buyer PO copy (ClientPortalController::acknowledgeOc() /
-- uploadBuyerPo()) were only ever reachable by logging into the client
-- portal — but portal access is only provisioned once the advance payment
-- clears (Stage 3 -> 4, see ClientPortalService), and even then requires
-- the buyer to first consume a one-time set-password link. There was no
-- equivalent of the existing /quotation-details or /pi-details public,
-- tokenized links (client_intake_submissions.access_token_*,
-- pi_intake_submissions.access_token_*) for these two specific actions.
--
-- Unlike those two tables, this needs no separate submission-row model —
-- OC-ack and Buyer-PO-upload already write directly to
-- order_oc_acknowledgments / order_buyer_po_documents, so the token only
-- has to answer "is this request allowed to act on this one order,"
-- which is a 1:1-with-the-order fact, not a per-submission one. Storing
-- it directly on `orders` (rather than a new table) reflects that.
--
-- access_token_plain (unlike the hash) is for staff-facing display/copy
-- only, same convention as pi_intake_submissions.access_token_plain —
-- the public /buyer-action/{token} route always validates against the
-- hash. Generating a new link (OrderController::generateBuyerActionLink,
-- mirroring generatePiFormLink) overwrites all three columns, so only the
-- most recently generated link ever works — unlike PI-intake's
-- per-submission tokens, which can be regenerated without invalidating a
-- copy already in the client's hands, this is a single durable link meant
-- to be regenerated only if actually compromised or lost.
-- ================================================================
ALTER TABLE orders
  ADD COLUMN buyer_action_token_hash VARCHAR(64) NULL AFTER pi_valid_until,
  -- QA-5 L-24: holds AES-256-GCM ciphertext (EncryptionService), not the
  -- raw token — base64(iv . tag . ciphertext) for a 64-char raw token
  -- needs ~124 chars; 255 leaves headroom.
  ADD COLUMN buyer_action_token_plain VARCHAR(255) NULL AFTER buyer_action_token_hash,
  ADD COLUMN buyer_action_token_expires_at DATETIME NULL AFTER buyer_action_token_plain;

-- Owner request (3 Nov 2026): the OC confirmation link (Step 6b) is created only by the
-- "Generate OC Confirmation Link" button, never automatically; Step 6b is done and Step 6c
-- / the OC auto-confirm job start only once this is set.
ALTER TABLE orders ADD COLUMN oc_link_generated_at DATETIME NULL AFTER buyer_action_token_expires_at;

CREATE INDEX idx_orders_buyer_action_token_hash ON orders(buyer_action_token_hash);

-- ================================================================
-- SECTION BH — PORTS ADMIN SCREEN (added 2026-10-14)
-- ================================================================
-- 90-item backlog #59: `ports` (defined near the top of this file) was
-- seeded with exactly one row (Chennai, loading) and had no admin screen —
-- LookupRepository::ports('discharge') always returned empty, making the
-- New Order form's Port of Discharge dropdown genuinely non-functional
-- beyond the free-text fallback. This adds the permission only; the
-- table's DDL is unchanged. Same tier as manage_hs_codes/
-- manage_logistics_partners/manage_dropdown_options: Admin/MD/ED and
-- Super Admin only.
-- ================================================================
INSERT INTO permissions (permission_key, name, description, category) VALUES
  ('manage_ports', 'Manage ports', 'Add, edit, and deactivate the Port of Loading / Port of Discharge options offered on the New Order form. Same tier as manage_hs_codes/manage_logistics_partners: Admin/MD/ED and Super Admin only.', 'catalog');

-- ================================================================
-- SECTION BI — PI INTAKE: STRUCTURED BILLING ADDRESS (90-item backlog
-- #45, added 2026-10-15)
-- ================================================================
-- Section BF did this for client_intake_submissions (the QT-stage public
-- form); pi_intake_submissions' own buyer billing_address was left behind
-- as the one remaining flat free-text box on either public intake
-- form — its Consignee and Notify Party sections were already fully
-- structured (Section BB), but the buyer's OWN address on the very same
-- form was not. Same pattern, same column names, same fallback
-- convention: billing_address stays (never removed — still what a
-- pre-this-change row has, and what the review screen falls back to),
-- the new structured columns are used when present.
-- ================================================================
ALTER TABLE pi_intake_submissions
  ADD COLUMN billing_address_line1 VARCHAR(255) NULL AFTER billing_address,
  ADD COLUMN billing_address_line2 VARCHAR(255) NULL AFTER billing_address_line1,
  ADD COLUMN billing_city VARCHAR(100) NULL AFTER billing_address_line2,
  ADD COLUMN billing_postcode VARCHAR(30) NULL AFTER billing_city,
  ADD COLUMN billing_country VARCHAR(100) NULL AFTER billing_postcode;

-- ================================================================
-- SECTION BJ — INDICATIVE FREIGHT: SINGLE VALUE, NOT A RANGE (90-item
-- backlog #67, added 2026-10-15)
-- ================================================================
-- indicative_freight_low/high asked staff for a two-figure range at New
-- Order creation, before freight is ever actually booked — but nothing
-- downstream (the QT/PI wording, the Freight Debit Note) ever used both
-- ends independently; only ONE "indicative, subject to confirmation at
-- booking" figure is ever shown either way, so the range read as asking
-- for two real quotes rather than one placeholder estimate. Consolidated
-- to a single indicative_freight_amount column. Existing
-- indicative_freight_low values are preserved as the new single figure
-- (the one every pre-existing order had populated first, and the more
-- conservative of the two); indicative_freight_high is dropped.
-- ================================================================
ALTER TABLE orders
  CHANGE COLUMN indicative_freight_low indicative_freight_amount DECIMAL(14,2) NULL,
  DROP COLUMN indicative_freight_high;

-- ================================================================
-- SECTION BK — ACTION NOTIFICATIONS (user-reported batch item 20)
-- ================================================================
-- "Admin/staff OR notification email must get notifications for all
-- actions happening in system" — AuditLogRepository::log() is already
-- the single choke point every meaningful state-changing action in this
-- codebase funnels through (47+ call sites across every controller/
-- service), so ActionNotificationService hooks in there rather than
-- requiring a separate instrumentation pass per action. Sends to the
-- configurable company_settings.notification_email catch-all (when
-- set) on every audit-logged action, plus the acting user's own email
-- when they've opted in via the new per-user toggle below (default on,
-- matching the "configurable option" ask — a staff member can turn
-- their own copy off; the catch-all notification_email is never
-- opt-out-able, since the instruction was explicit: non-negotiable).
-- Same Test-Mode exclusion AuditLogRepository::log() already applies
-- (TestModeService::isTestEntity) — no notification noise from test
-- orders/clients.
-- ================================================================
ALTER TABLE users
  ADD COLUMN email_action_notifications_enabled TINYINT(1) NOT NULL DEFAULT 1 AFTER two_fa_method;

-- ================================================================
-- SECTION BL — SUPPLIER FACTORY ADDRESSES (user-reported batch item 12)
-- ================================================================
-- "Delivery Location = factory address (supplier details must have
-- factory address add option - one owner may have multiple factory
-- addresses - dropdown)". suppliers.address was always a single free-
-- text field for the supplier's own registered/billing address — this
-- is a SEPARATE list, since a supplier can have several factory/
-- delivery locations distinct from that one address, and the Supplier
-- PO Terms form's own Delivery Location field needs to offer them as a
-- dropdown (plus an "Other" free-text fallback) once a supplier is
-- selected. Deliberately its own table rather than a repeated-group on
-- suppliers (an unbounded one-to-many, same reasoning as every other
-- "a parent can have several of these" table in this schema).
-- Delivery Location on order_supplier_po itself stays a plain VARCHAR
-- (no FK) — same "snapshot the chosen value, don't depend on the
-- source list" reasoning as every other admin-managed dropdown here;
-- deleting or editing a factory address later never changes a
-- Supplier PO's already-saved Delivery Location text.
-- ================================================================
CREATE TABLE supplier_factory_addresses (
  id          BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  supplier_id BIGINT UNSIGNED NOT NULL,
  label       VARCHAR(100) NULL,     -- optional friendly name, e.g. "Udaipur Factory"
  address     VARCHAR(255) NOT NULL,
  created_at  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (supplier_id) REFERENCES suppliers(id)
) ENGINE=InnoDB;

-- ================================================================
-- SECTION BM — SUPPLIER PAYMENT DATES (user-reported batch item 1)
-- ================================================================
-- Closes a Reports gap: "today's incoming/supplier payments" cannot be
-- reported on without knowing WHEN a supplier was actually paid — until
-- now, order_supplier_po only ever recorded the AMOUNT owed
-- (advance_amount_inr/balance_amount_inr), never the date it was
-- actually paid, unlike the buyer side (order_payment_status.
-- advance_cleared_at/balance_cleared_at/freight_cleared_at). Mirrors
-- that same pattern: a date + who recorded it, per leg.
-- ================================================================
ALTER TABLE order_supplier_po
  ADD COLUMN advance_paid_at DATE NULL,
  ADD COLUMN advance_paid_by BIGINT UNSIGNED NULL,
  ADD COLUMN balance_paid_at DATE NULL,
  ADD COLUMN balance_paid_by BIGINT UNSIGNED NULL,
  ADD CONSTRAINT fk_spo_advance_paid_by FOREIGN KEY (advance_paid_by) REFERENCES users(id),
  ADD CONSTRAINT fk_spo_balance_paid_by FOREIGN KEY (balance_paid_by) REFERENCES users(id);

-- ================================================================
-- SECTION BN — USER 3-WAY STATUS (user-reported batch item 10)
-- ================================================================
-- "3-way user status filter (active/inactive/archive) + delete-if-
-- unreferenced (only a 2-way active/inactive toggle exists)". Archive
-- is a third, distinct state from a merely deactivated account — it
-- marks someone who has genuinely left, kept filterable apart from a
-- temporarily-suspended login, same is_archived/archived_at pattern
-- already used for orders (see the ALTER TABLE orders ADD COLUMN
-- is_archived/archived_at above). An archived user is always also
-- is_active = 0 (enforced in UserRepository::archive(), not here) —
-- archiving is a stronger state, not an independent axis.
-- ================================================================
ALTER TABLE users
  ADD COLUMN is_archived TINYINT(1) NOT NULL DEFAULT 0,
  ADD COLUMN archived_at TIMESTAMP NULL,
  ADD COLUMN archived_by BIGINT UNSIGNED NULL,
  ADD CONSTRAINT fk_users_archived_by FOREIGN KEY (archived_by) REFERENCES users(id);

-- ================================================================
-- SECTION BO — DOCUMENT DRIFT FLAG (External QA report M-08)
-- ================================================================
-- "Regenerating an earlier-stage document after later stages passed:
-- mandatory confirmation, automatic cancellation of later stages, and
-- 'drift' notices on affected stages. App only warns." Set on an
-- already-existing later-stage document when an earlier-stage one it
-- depends on is regenerated — stays visible until this exact document
-- is itself superseded by a fresh regeneration (see
-- DocumentRepository::flagDrift()'s own docblock for why no explicit
-- "clear" step is needed). "Automatic cancellation of later stages" is
-- deliberately not covered here — see the fix commit for why that part
-- needs an owner decision.
-- ================================================================
ALTER TABLE documents
  ADD COLUMN drift_flagged_at TIMESTAMP NULL,
  ADD COLUMN drift_flagged_reason VARCHAR(255) NULL;

-- ================================================================
-- SECTION BP — ORDER CANCELLATION WORKFLOW (External QA report M-09)
-- ================================================================
-- "Formal order cancellation workflow (reason, approval, money/refund
-- handling, audit) distinct from 'mark lost'." markLost() already
-- exists but only for a pre-money walk-away (status must still be
-- 'active', no BL on file yet) — this is a separate, fuller workflow
-- for cancelling an order that's already further along (money
-- collected, supplier committed), closest in shape to the amendments
-- table's own request/MD-approve/reject pattern.
-- ================================================================
ALTER TABLE orders
  MODIFY COLUMN status ENUM('active','complete','disputed','lost','cancelled') NOT NULL DEFAULT 'active';

CREATE TABLE order_cancellations (
  id                  BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  order_id            BIGINT UNSIGNED NOT NULL,
  reason              TEXT NOT NULL,
  requested_by        BIGINT UNSIGNED NOT NULL,
  requested_at        TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  status              ENUM('pending','approved','rejected') NOT NULL DEFAULT 'pending',
  decided_by          BIGINT UNSIGNED NULL,
  decided_at          TIMESTAMP NULL,
  decision_notes      VARCHAR(500) NULL,       -- rejection reason, or approval notes
  -- Refund amount is in the order's own currency_code — no separate
  -- currency column, same "derive from the order" convention already
  -- used elsewhere (e.g. order_payment_status) rather than duplicating it.
  refund_amount       DECIMAL(14,2) NULL,
  refund_status       ENUM('not_applicable','pending','completed') NOT NULL DEFAULT 'not_applicable',
  refund_notes        VARCHAR(500) NULL,
  refund_recorded_by  BIGINT UNSIGNED NULL,
  refund_recorded_at  TIMESTAMP NULL,
  FOREIGN KEY (order_id) REFERENCES orders(id),
  FOREIGN KEY (requested_by) REFERENCES users(id),
  FOREIGN KEY (decided_by) REFERENCES users(id),
  FOREIGN KEY (refund_recorded_by) REFERENCES users(id)
) ENGINE=InnoDB;

-- ================================================================
-- SECTION BQ — UI TEMPLATE SELECTION (added 2026-10-23)
-- ================================================================
-- Owner decision: a per-user choice of UI template (Standard /
-- Kanban), a company-wide default for new users and anyone who never
-- chose, and an admin on/off switch per template. See
-- docs/migrations/2026-10-23e-ui-template-selection.sql for the
-- resolution order.
-- ================================================================
CREATE TABLE ui_templates (
  id            BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  template_key  VARCHAR(40) NOT NULL UNIQUE,
  name          VARCHAR(100) NOT NULL,
  is_active     TINYINT(1) NOT NULL DEFAULT 1,
  created_at    TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

ALTER TABLE users
  ADD COLUMN ui_template_preference_id BIGINT UNSIGNED NULL AFTER email_action_notifications_enabled,
  ADD CONSTRAINT fk_users_ui_template FOREIGN KEY (ui_template_preference_id) REFERENCES ui_templates(id);

-- ================================================================
-- SECTION BR — LETTER OF CREDIT + BANK LOAN INTEREST TRACKING
-- (added 2026-10-23)
-- ================================================================
-- Export process sequence, steps 5-1a/5-2a/5-3a: when a client opts for
-- a Letter of Credit, record the final LC document + LC number against
-- the order; if a bank loan was taken against that LC, record the loan
-- amount/interest rate/interest paid, and let that interest be recorded
-- as an order expense (order_cost_entries) the same way every other
-- order cost already is. See
-- docs/migrations/2026-10-23f-lc-bank-loan-tracking.sql.
--
-- Extended 2026-10-24 (see docs/migrations/2026-10-24-lc-payment-leg.sql):
-- when the order's payment_presets row has payment_method = 'LC', the
-- order-detail page's Step 5 replaces the cash-advance leg (Record
-- Advance Remittance / Mark Advance Cleared) with an LC leg (Record LC
-- Details / Confirm LC Usable) — this is a genuinely different staff
-- action, not just extra paperwork on top of a cash advance, so it needs
-- its own amount/charges/confirmation fields here rather than reusing
-- order_payment_status's advance_* columns. lc_confirmed_at is this
-- leg's equivalent of advance_cleared_at — StageGateService unlocks the
-- next stage from it instead.
-- ================================================================
CREATE TABLE order_lc_details (
  id                      BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  order_id                BIGINT UNSIGNED NOT NULL UNIQUE,
  lc_number               VARCHAR(100) NULL,
  lc_file_id              BIGINT UNSIGNED NULL,
  lc_bank_name            VARCHAR(150) NULL,      -- issuing bank, LC payment leg (Step 5d)
  lc_amount               DECIMAL(14,2) NULL,     -- LC payment leg's equivalent of advance_amount
  lc_charges_amount       DECIMAL(14,2) NULL,     -- LC issuance/negotiation charges — billed to the client, not a NexaCrest cost (unlike bank_loan_interest_paid below)
  lc_confirmed_at         TIMESTAMP NULL,         -- LC payment leg's equivalent of advance_cleared_at (Step 5e)
  lc_confirmed_by         BIGINT UNSIGNED NULL,
  bank_loan_amount        DECIMAL(14,2) NULL,
  bank_loan_interest_rate DECIMAL(6,3) NULL,
  bank_loan_interest_paid DECIMAL(14,2) NULL,
  interest_cost_entry_id  BIGINT UNSIGNED NULL,   -- the order_cost_entries row (category='bank_loan_interest') kept in sync with bank_loan_interest_paid
  recorded_by             BIGINT UNSIGNED NULL,
  updated_at              TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  FOREIGN KEY (order_id) REFERENCES orders(id),
  FOREIGN KEY (lc_file_id) REFERENCES file_store(id),
  FOREIGN KEY (interest_cost_entry_id) REFERENCES order_cost_entries(id),
  FOREIGN KEY (recorded_by) REFERENCES users(id),
  FOREIGN KEY (lc_confirmed_by) REFERENCES users(id)
) ENGINE=InnoDB;

ALTER TABLE order_cost_entries
  MODIFY COLUMN category ENUM('ecgc_insurance','due_diligence','inland_transport','cha_charges',
                               'documentation','port_charges','bank_charges','commission',
                               'packing_crates','bank_loan_interest','inspection_fee','travel_expenses','other') NOT NULL;

-- ================================================================
-- SECTION BS — CHA DRAFT BL REVIEW LOOP (added 2026-10-23)
-- ================================================================
-- Export process steps 9h-9j: after the BL Instruction Sheet + packing
-- list are sent to the CHA, track each draft BL the CHA sends back as
-- its own round — approved, or revision requested (with notes) and a
-- corrected draft uploaded as the next round. order_shipping's existing
-- draft_bl_file_id/draft_bl_uploaded_at/draft_bl_approved_at/
-- draft_bl_approved_by columns (already in schema, previously unused by
-- any application code) track the CURRENT draft's state; this table is
-- the full round-by-round history. See
-- docs/migrations/2026-10-23g-cha-draft-bl-review.sql.
-- ================================================================
CREATE TABLE order_draft_bl_reviews (
  id             BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  order_id       BIGINT UNSIGNED NOT NULL,
  round_number   INT UNSIGNED NOT NULL,
  draft_file_id  BIGINT UNSIGNED NOT NULL,
  uploaded_by    BIGINT UNSIGNED NOT NULL,
  uploaded_at    TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  status         ENUM('pending','approved','revision_requested') NOT NULL DEFAULT 'pending',
  review_notes   TEXT NULL,
  reviewed_by    BIGINT UNSIGNED NULL,
  reviewed_at    TIMESTAMP NULL,
  FOREIGN KEY (order_id) REFERENCES orders(id),
  FOREIGN KEY (draft_file_id) REFERENCES file_store(id),
  FOREIGN KEY (uploaded_by) REFERENCES users(id),
  FOREIGN KEY (reviewed_by) REFERENCES users(id),
  UNIQUE KEY uq_order_draft_bl_round (order_id, round_number)
) ENGINE=InnoDB;

-- ================================================================
-- SECTION BT — SHIPMENT DATE + PRE-SHIPMENT INSPECTION REMINDER
-- (added 2026-10-23)
-- ================================================================
-- Export process step 8: a real DATE alongside the existing free-text
-- est_shipment_date_text (documents keep using the text field exactly
-- as before), so updating the estimate can both notify the client
-- (reuses the existing order-comment-to-client channel, which already
-- emails them and shows in their portal) and drive step 8a's 7-day
-- pre-shipment-inspection reminder. The inspection fee payer/amount is
-- its own one-to-one table — order_compliance_tasks' existing
-- "Pre-Shipment Inspection" task row (status != 'skipped') is reused
-- as the "does this order even have a 3rd-party inspection" signal,
-- rather than duplicating that flag here. When NexaCrest pays the fee,
-- it's kept in sync with a single order_cost_entries row (category
-- 'inspection_fee'), the same pattern as the LC bank loan interest
-- sync (Section BR). See
-- docs/migrations/2026-10-23h-shipment-date-inspection-reminder.sql.
-- ================================================================
ALTER TABLE orders
  ADD COLUMN est_shipment_date DATE NULL AFTER est_shipment_date_text;

ALTER TABLE order_cost_entries
  MODIFY COLUMN category ENUM('ecgc_insurance','due_diligence','inland_transport','cha_charges',
                               'documentation','port_charges','bank_charges','commission',
                               'packing_crates','bank_loan_interest','inspection_fee','travel_expenses','courier','other') NOT NULL;

CREATE TABLE order_inspection_fees (
  id            BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  order_id      BIGINT UNSIGNED NOT NULL UNIQUE,
  fee_payer     ENUM('nexacrest','client') NOT NULL,
  fee_amount    DECIMAL(14,2) NULL,
  cost_entry_id BIGINT UNSIGNED NULL,
  recorded_by   BIGINT UNSIGNED NULL,
  updated_at    TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  FOREIGN KEY (order_id) REFERENCES orders(id),
  FOREIGN KEY (cost_entry_id) REFERENCES order_cost_entries(id),
  FOREIGN KEY (recorded_by) REFERENCES users(id)
) ENGINE=InnoDB;

-- ================================================================
-- SECTION BU — TWO-PHASE ORDER CLOSURE (added 2026-10-23)
-- ================================================================
-- Export process steps 11a-11e: closing an order used to be one step
-- (couriering the full document set immediately marked it 'complete'
-- AND locked it) — but government export benefits are claimed and
-- received AFTER that point, and locking the order right then meant
-- staff needed the "Override locked data" permission just to record an
-- entirely normal part of closing out an order. Split into
-- 'shipped_docs_sent' (documents couriered — the client now sees this
-- order as done, but it stays UNLOCKED internally so benefit claims/
-- receipts can still be recorded freely) -> 'complete' (benefits
-- received, nothing left to do — the real final lock, same as before).
-- See docs/migrations/2026-10-23i-two-phase-order-closure.sql.
-- ================================================================
ALTER TABLE orders
  MODIFY COLUMN status ENUM('active','shipped_docs_sent','complete','disputed','lost','cancelled') NOT NULL DEFAULT 'active';

-- ================================================================
-- SECTION BV — ORDER FEEDBACK (added 2026-10-23)
-- ================================================================
-- Export process step 14: a 1-5 star rating + free-text comments the
-- client can leave per order (one row per order; resubmission allowed,
-- upserted).
--
-- Steps 15-16 originally tagged a "Complaint / Damage Report" onto the
-- Disputes table (dispute_type) instead of a second table — reverted in
-- Section BX below: a Complaint is not a Dispute and needed its own
-- table/conversation, not a tag on this one.
-- See docs/migrations/2026-10-23j-order-feedback-dispute-type.sql.
-- ================================================================
CREATE TABLE order_feedback (
  id            BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  order_id      BIGINT UNSIGNED NOT NULL,
  client_id     BIGINT UNSIGNED NOT NULL,
  rating        TINYINT UNSIGNED NOT NULL,
  comments      TEXT NULL,
  submitted_at  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_order_feedback_order (order_id),
  FOREIGN KEY (order_id) REFERENCES orders(id),
  FOREIGN KEY (client_id) REFERENCES clients(id),
  CONSTRAINT chk_order_feedback_rating CHECK (rating BETWEEN 1 AND 5)
) ENGINE=InnoDB;

-- ================================================================
-- SECTION BW — TRAVEL EXPENSE RECORDING (added 2026-10-23)
-- ================================================================
-- Export process step 11a: "Record 5/7/10% of the total order value
-- as order expenses - it includes all the travelling expenses for
-- that order - for every order we need to have 3-4 trip to factory
-- which is min 175km away from office - if it is 500km then we will
-- record as 15%." The exact distance-to-percentage boundaries are a
-- business judgement call made per order, not a fixed formula, so
-- staff records the factory distance (for reference) and chooses the
-- percentage themselves; the system computes and records the expense
-- amount against the order's own FOB value.
-- See docs/migrations/2026-10-23k-travel-expense-recording.sql.
-- ================================================================
CREATE TABLE order_travel_expenses (
  id                  BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  order_id            BIGINT UNSIGNED NOT NULL UNIQUE,
  factory_distance_km DECIMAL(8,2) NULL,
  expense_pct         DECIMAL(5,2) NOT NULL,
  expense_amount       DECIMAL(14,2) NOT NULL,
  cost_entry_id        BIGINT UNSIGNED NULL,
  recorded_by          BIGINT UNSIGNED NULL,
  updated_at          TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  FOREIGN KEY (order_id) REFERENCES orders(id),
  FOREIGN KEY (cost_entry_id) REFERENCES order_cost_entries(id),
  FOREIGN KEY (recorded_by) REFERENCES users(id)
) ENGINE=InnoDB;

-- ================================================================
-- SECTION BX — SPLIT COMPLAINT FROM DISPUTE (added 2026-10-23)
-- ================================================================
-- Business owner feedback: a Complaint / Process Issue is NOT a
-- Dispute. A Dispute means the client wants to cancel/not proceed with
-- THIS order, and only ever appears in the portal when staff enable
-- the "Raise a Dispute" button for that order — unchanged by this
-- section. A Complaint means the opposite: the client does NOT want a
-- refund or cancellation (the order is proceeding or already
-- succeeded) and just wants something fixed next time — always
-- available on any order, never gated by the dispute toggle, and a
-- genuine two-way conversation (so author_type/author_user_id/
-- author_client_id, like order_comments — not the staff-only
-- dispute_replies thread). dispute_type (Section BV) is reverted: see
-- docs/migrations/2026-10-23l-split-complaint-from-dispute.sql, which
-- also adds the manage_complaints/respond_to_complaints permissions
-- (seed.sql) and moves across any existing complaint_damage rows.
-- ================================================================
CREATE TABLE order_complaints (
  id            BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  order_id      BIGINT UNSIGNED NOT NULL,
  client_id     BIGINT UNSIGNED NOT NULL,
  description   TEXT NOT NULL,
  status        ENUM('open','acknowledged','resolved') NOT NULL DEFAULT 'open',
  resolved_at   TIMESTAMP NULL,
  created_at    TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (order_id) REFERENCES orders(id),
  FOREIGN KEY (client_id) REFERENCES clients(id)
) ENGINE=InnoDB;

CREATE TABLE order_complaint_replies (
  id                BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  complaint_id      BIGINT UNSIGNED NOT NULL,
  author_type       ENUM('staff','client') NOT NULL,
  author_user_id    BIGINT UNSIGNED NULL,
  author_client_id  BIGINT UNSIGNED NULL,
  body              TEXT NOT NULL,
  created_at        TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (complaint_id) REFERENCES order_complaints(id),
  FOREIGN KEY (author_user_id) REFERENCES users(id),
  FOREIGN KEY (author_client_id) REFERENCES clients(id)
) ENGINE=InnoDB;

-- ================================================================
-- SECTION BY — SUPPLIER PO PAYMENT AMOUNT CAPTURE (External QA report R-11)
-- ================================================================
-- Marking a Supplier PO's advance/balance payment as "paid" (Section
-- BM above) only ever recorded a date — the amount actually paid
-- (which can differ from the PO's own planned advance_amount_inr/
-- balance_amount_inr: a partial payment, a bank-charge deduction, a
-- rate adjustment) was never captured. See
-- docs/migrations/2026-10-23n-supplier-po-payment-amount-capture.sql.
-- ================================================================
ALTER TABLE order_supplier_po
  ADD COLUMN advance_paid_amount_inr DECIMAL(14,2) NULL,
  ADD COLUMN balance_paid_amount_inr DECIMAL(14,2) NULL;

-- ================================================================
-- SECTION BZ — SUPPLIERS DIRECTORY (added 2026-10-26)
-- ================================================================
-- A dedicated Suppliers admin screen (same shape as Logistics Partners,
-- Section AQ) replaces the order page's inline "Add Supplier" form.
-- suppliers gains the contact fields Logistics Partners already has; a
-- supplier can hold several types (supplier_type_links — the text of a
-- dropdown_options('supplier_type') option, no FK, same convention as
-- every other stored option text), replacing the single
-- suppliers.supplier_type column. order_supplier_po keeps the order
-- self-contained: it snapshots the new contact fields too, and its
-- supplier_type holds the ONE type chosen for that order. See
-- docs/migrations/2026-10-26-suppliers-directory.sql.
-- ================================================================
ALTER TABLE suppliers
  ADD COLUMN city                    VARCHAR(120) NULL AFTER address,
  ADD COLUMN state                   VARCHAR(120) NULL AFTER city,
  ADD COLUMN contact_person_phone    VARCHAR(30)  NULL AFTER contact_person,
  ADD COLUMN contact_person_whatsapp VARCHAR(30)  NULL AFTER contact_person_phone,
  ADD COLUMN email                   VARCHAR(255) NULL AFTER phone,
  ADD COLUMN whatsapp_number         VARCHAR(30)  NULL AFTER email,
  ADD COLUMN notes                   VARCHAR(1000) NULL,
  ADD COLUMN created_by              BIGINT UNSIGNED NULL,
  ADD COLUMN updated_at              TIMESTAMP NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
  ADD CONSTRAINT fk_suppliers_created_by FOREIGN KEY (created_by) REFERENCES users(id),
  DROP COLUMN supplier_type;

CREATE TABLE supplier_type_links (
  supplier_id   BIGINT UNSIGNED NOT NULL,
  supplier_type VARCHAR(50) NOT NULL,
  PRIMARY KEY (supplier_id, supplier_type),
  FOREIGN KEY (supplier_id) REFERENCES suppliers(id) ON DELETE CASCADE
) ENGINE=InnoDB;

ALTER TABLE order_supplier_po
  ADD COLUMN supplier_email                   VARCHAR(255) NULL AFTER supplier_phone,
  ADD COLUMN supplier_whatsapp_number         VARCHAR(30)  NULL AFTER supplier_email,
  ADD COLUMN supplier_city                    VARCHAR(120) NULL AFTER supplier_address,
  ADD COLUMN supplier_state                   VARCHAR(120) NULL AFTER supplier_city,
  ADD COLUMN supplier_contact_person_phone    VARCHAR(30)  NULL AFTER supplier_contact_person,
  ADD COLUMN supplier_contact_person_whatsapp VARCHAR(30)  NULL AFTER supplier_contact_person_phone;

INSERT INTO permissions (permission_key, name, description, category) VALUES
  ('manage_suppliers', 'Manage suppliers', 'Add, edit, deactivate and delete suppliers (and their types and factory addresses) in the Suppliers directory the Supplier PO picks from. Same tier as manage_logistics_partners: Admin/MD/ED and Super Admin only by default.', 'catalog');

-- ================================================================
-- SECTION CA — ORDER PAGE FLOW (added 2026-10-26)
-- ================================================================
-- Step 5c (Generate PI) stays locked until the client's PI-stage form is
-- applied; pi_form_skipped_* records staff skipping that form when a
-- client won't use it. compliance_task_types.phase splits the Compliance
-- Checklist into tasks done with the Supplier PO ('order', Step 7) and
-- before shipment ('shipment', Step 10). See
-- docs/migrations/2026-10-26b-order-page-flow.sql.
-- ================================================================
ALTER TABLE orders
  ADD COLUMN pi_form_skipped_at  TIMESTAMP NULL,
  ADD COLUMN pi_form_skipped_by  BIGINT UNSIGNED NULL,
  ADD COLUMN pi_form_skip_reason VARCHAR(500) NULL,
  ADD CONSTRAINT fk_orders_pi_form_skipped_by FOREIGN KEY (pi_form_skipped_by) REFERENCES users(id);

ALTER TABLE compliance_task_types
  ADD COLUMN phase ENUM('order','shipment') NOT NULL DEFAULT 'shipment' AFTER name;

-- ============================================================================
-- SECTION CB — AUDIT LOG NO LONGER SENDS EMAIL (owner decision 2026-10-26)
-- ============================================================================
-- The audit log is a record only. The per-action notification emails (and
-- the company_settings.notification_email catch-all that received a copy of
-- every one) are gone; notification email now comes only from the targeted
-- notifications table (someone needs to know or act).
DELETE FROM company_settings WHERE setting_key = 'notification_email';

-- ============================================================================
-- SECTION CC — DRAFT / SCANNED BL ACCEPT ANY COMMON FILE (owner request 2026-10-26)
-- ============================================================================
UPDATE file_upload_contexts
   SET allowed_extensions = 'pdf,doc,docx,xls,xlsx,odt,ods,rtf,txt,csv,jpg,jpeg,png,gif,webp,bmp,tif,tiff,heic,eml,msg,zip'
 WHERE context_key IN ('draft_bl', 'bl_copy');

CREATE INDEX idx_orders_payment_action_token ON orders(payment_action_token_hash);

-- ============================================================================
-- SECTION CD — BENEFITS AT SETTLEMENT (13g) + SUPPLIER BANK DETAILS & DETAILS LINK (owner decisions 2026-10-27)
-- ============================================================================

-- Government benefits are recorded at Step 13g, just before Mark Fully
-- Settled; an eligible scheme the company won't claim is skipped with a
-- reason, so the order can still be settled.
ALTER TABLE order_export_benefit_schemes
  ADD COLUMN claim_skipped_at  DATETIME        NULL,
  ADD COLUMN claim_skipped_by  BIGINT UNSIGNED NULL,
  ADD COLUMN claim_skip_reason VARCHAR(500)    NULL;

-- Suppliers and logistics partners: bank details to pay them, filled by
-- staff or by the supplier through a no-login Supplier Details Link. The
-- account number is stored encrypted; a supplier's own submission clears
-- the "verified" mark until staff check it again.
ALTER TABLE suppliers
  ADD COLUMN bank_account_name        VARCHAR(255)    NULL,
  ADD COLUMN bank_name                VARCHAR(150)    NULL,
  ADD COLUMN bank_branch              VARCHAR(150)    NULL,
  ADD COLUMN bank_account_number      TEXT            NULL,
  ADD COLUMN bank_ifsc                VARCHAR(20)     NULL,
  ADD COLUMN bank_account_type        VARCHAR(30)     NULL,
  ADD COLUMN bank_upi_id              VARCHAR(100)    NULL,
  ADD COLUMN bank_updated_at          DATETIME        NULL,
  ADD COLUMN bank_updated_source      VARCHAR(20)     NULL,
  ADD COLUMN bank_verified_at         DATETIME        NULL,
  ADD COLUMN bank_verified_by         BIGINT UNSIGNED NULL,
  ADD COLUMN details_token_hash       CHAR(64)        NULL,
  ADD COLUMN details_token_plain      TEXT            NULL,
  ADD COLUMN details_token_expires_at DATETIME        NULL,
  ADD COLUMN details_submitted_at     DATETIME        NULL,
  ADD INDEX idx_suppliers_details_token (details_token_hash);

ALTER TABLE logistics_partners
  ADD COLUMN bank_account_name        VARCHAR(255)    NULL,
  ADD COLUMN bank_name                VARCHAR(150)    NULL,
  ADD COLUMN bank_branch              VARCHAR(150)    NULL,
  ADD COLUMN bank_account_number      TEXT            NULL,
  ADD COLUMN bank_ifsc                VARCHAR(20)     NULL,
  ADD COLUMN bank_account_type        VARCHAR(30)     NULL,
  ADD COLUMN bank_upi_id              VARCHAR(100)    NULL,
  ADD COLUMN bank_updated_at          DATETIME        NULL,
  ADD COLUMN bank_updated_source      VARCHAR(20)     NULL,
  ADD COLUMN bank_verified_at         DATETIME        NULL,
  ADD COLUMN bank_verified_by         BIGINT UNSIGNED NULL,
  ADD COLUMN details_token_hash       CHAR(64)        NULL,
  ADD COLUMN details_token_plain      TEXT            NULL,
  ADD COLUMN details_token_expires_at DATETIME        NULL,
  ADD COLUMN details_submitted_at     DATETIME        NULL,
  ADD INDEX idx_logistics_partners_details_token (details_token_hash);


-- ================================================================
-- SECTION CE — VENDOR BILLS & ORDER EXPENSES (owner decisions 2026-10-27)
-- ================================================================
-- Whoever asks NexaCrest for money sends a bill: the supplier (Step 7e
-- advance, Step 10a balance) and the logistics partners — CHA, transport,
-- freight forwarder (Group C, every incoterm). One row per bill, then the
-- payment against it (date, amount, mode, UTR). On CFR/CIF orders a
-- logistics bill can be paid only after the buyer's Debit Note payment
-- has cleared (9d). bill_for: supplier -> advance|balance; logistics ->
-- cha|transport|cha_transport|ocean_freight|other.
-- order_expenses: the order's actual expenses (travel, hotel, courier,
-- ...) with a receipt, or a reason when none exists. The travel % of FOB
-- (order_travel_expenses) stays as the provisional figure until real travel
-- expenses are recorded. A late voucher keeps its real expense_date;
-- created_at shows when it was entered.
-- See docs/migrations/2026-10-27e-vendor-bills-and-order-expenses.sql.
-- ================================================================
CREATE TABLE order_vendor_bills (
  id                   BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  order_id             BIGINT UNSIGNED NOT NULL,
  vendor_kind          ENUM('supplier','logistics') NOT NULL,
  supplier_po_id       BIGINT UNSIGNED NULL,
  logistics_partner_id BIGINT UNSIGNED NULL,
  bill_for             VARCHAR(30)  NOT NULL,
  bill_no              VARCHAR(100) NOT NULL,
  bill_date            DATE         NOT NULL,
  taxable_inr          DECIMAL(14,2) NOT NULL,
  gst_inr              DECIMAL(14,2) NOT NULL DEFAULT 0,
  total_inr            DECIMAL(14,2) NOT NULL,
  note                 VARCHAR(500) NULL,
  bill_file_id         BIGINT UNSIGNED NULL,
  paid_at              DATE NULL,
  paid_amount_inr      DECIMAL(14,2) NULL,
  payment_mode         VARCHAR(30)  NULL,
  payment_ref          VARCHAR(100) NULL,
  paid_by              BIGINT UNSIGNED NULL,
  created_by           BIGINT UNSIGNED NULL,
  created_at           TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (order_id) REFERENCES orders(id),
  FOREIGN KEY (supplier_po_id) REFERENCES order_supplier_po(id),
  FOREIGN KEY (logistics_partner_id) REFERENCES logistics_partners(id),
  FOREIGN KEY (bill_file_id) REFERENCES file_store(id),
  FOREIGN KEY (paid_by) REFERENCES users(id),
  FOREIGN KEY (created_by) REFERENCES users(id),
  INDEX idx_order_vendor_bills_order (order_id, vendor_kind)
) ENGINE=InnoDB;

CREATE TABLE order_expenses (
  id                BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  order_id          BIGINT UNSIGNED NOT NULL,
  expense_date      DATE          NOT NULL,
  category          VARCHAR(40)   NOT NULL,
  details           VARCHAR(255)  NOT NULL,
  amount_inr        DECIMAL(14,2) NOT NULL,
  paid_by           ENUM('company_account','company_card','staff') NOT NULL,
  staff_name        VARCHAR(150)  NULL,
  receipt_file_id   BIGINT UNSIGNED NULL,
  no_receipt_reason VARCHAR(255)  NULL,
  created_by        BIGINT UNSIGNED NULL,
  created_at        TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (order_id) REFERENCES orders(id),
  FOREIGN KEY (receipt_file_id) REFERENCES file_store(id),
  FOREIGN KEY (created_by) REFERENCES users(id),
  INDEX idx_order_expenses_order (order_id)
) ENGINE=InnoDB;

-- ================================================================
-- SECTION CF — DOCUMENT DATE (owner request 2026-10-27)
-- The date printed on a document when staff pick one (today or earlier) —
-- used for the Commercial Invoice, so it can match the BL. NULL means the
-- day it was generated (generated_at), as for every other document.
-- ================================================================
ALTER TABLE documents
  ADD COLUMN document_date DATE NULL;

-- ================================================================
-- SECTION CG — LOGISTICS BILL ADVANCE / FINAL (owner decision 2026-10-27)
-- A logistics partner's bill is an Advance (payable any time) or the
-- Final bill (on CFR/CIF, payable once the buyer's Debit Note payment has
-- cleared — Step 9d). Supplier bills use bill_for and ignore this.
-- ================================================================
ALTER TABLE order_vendor_bills
  ADD COLUMN payment_kind VARCHAR(10) NOT NULL DEFAULT 'final';

-- ================================================================
-- SECTION CH — PROFORMA / TAX INVOICE AND PAYMENTS (owner decision 2026-10-28, Option B)
-- A vendor bill is a Proforma (an advance request — not a cost; asks for
-- requested_amount_inr) or a Tax invoice (the real bill — the cost). A tax
-- invoice can replace an earlier proforma from the same vendor
-- (replaces_bill_id), so the advance paid on the proforma counts towards
-- it. A bill can take several payments (order_vendor_bill_payments; leg =
-- 'advance' / 'balance' for a supplier bill — the step it was paid from).
-- order_vendor_bills.paid_at / paid_amount_inr / payment_mode /
-- payment_ref / paid_by now summarise those payments: paid_at is the day
-- the bill was settled (NULL while anything is still owed), paid_amount_inr
-- the total paid on this bill itself.
-- ================================================================
ALTER TABLE order_vendor_bills
  ADD COLUMN doc_kind VARCHAR(10) NOT NULL DEFAULT 'invoice',
  ADD COLUMN requested_amount_inr DECIMAL(14,2) NULL,
  ADD COLUMN replaces_bill_id BIGINT UNSIGNED NULL,
  ADD CONSTRAINT fk_vendor_bill_replaces FOREIGN KEY (replaces_bill_id) REFERENCES order_vendor_bills(id) ON DELETE SET NULL;

CREATE TABLE order_vendor_bill_payments (
  id            BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  bill_id       BIGINT UNSIGNED NOT NULL,
  leg           VARCHAR(10)   NULL,
  paid_at       DATE          NOT NULL,
  amount_inr    DECIMAL(14,2) NOT NULL,
  payment_mode  VARCHAR(30)   NOT NULL,
  payment_ref   VARCHAR(100)  NOT NULL,
  paid_by       BIGINT UNSIGNED NULL,
  created_at    TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_vendor_bill_payment_bill FOREIGN KEY (bill_id) REFERENCES order_vendor_bills(id) ON DELETE CASCADE,
  CONSTRAINT fk_vendor_bill_payment_user FOREIGN KEY (paid_by) REFERENCES users(id),
  INDEX idx_vendor_bill_payments_bill (bill_id)
) ENGINE=InnoDB;

-- ================================================================
-- SECTION CI — ZOHO BOOKS STAGE 2: CI AND DEBIT NOTE AS INVOICES (2026-10-29)
-- The Commercial Invoice and the freight Debit Note go to Zoho Books as
-- export invoices; order_zoho_invoices remembers which Books invoice each
-- became, with a fingerprint of what was sent (a revised CI updates it).
-- *_zoho_applied_at: when a payment leg was applied to its invoice in
-- Books (the advance is held there, unapplied, until the CI exists).
-- docs/migrations/2026-10-29a-zoho-stage2-invoices.sql
-- ================================================================
CREATE TABLE order_zoho_invoices (
  id                   BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  order_id             BIGINT UNSIGNED NOT NULL,
  kind                 VARCHAR(10)   NOT NULL,      -- 'ci' (Commercial Invoice) | 'dn' (freight Debit Note)
  document_id          BIGINT UNSIGNED NOT NULL,    -- the documents row last sent
  zoho_invoice_id      VARCHAR(100)  NOT NULL,
  zoho_invoice_number  VARCHAR(100)  NOT NULL,
  currency_code        CHAR(3)       NOT NULL,
  total                DECIMAL(14,2) NOT NULL,      -- in the order's currency
  exchange_rate        DECIMAL(14,6) NOT NULL,
  pushed_hash          CHAR(64)      NOT NULL,      -- SHA-256 of what was sent; a change means "update it in Books"
  pushed_at            TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at           TIMESTAMP     NULL,
  UNIQUE KEY uq_order_zoho_invoice (order_id, kind),
  CONSTRAINT fk_order_zoho_invoice_order FOREIGN KEY (order_id) REFERENCES orders(id),
  CONSTRAINT fk_order_zoho_invoice_document FOREIGN KEY (document_id) REFERENCES documents(id)
) ENGINE=InnoDB;

ALTER TABLE order_payment_status
  ADD COLUMN advance_zoho_applied_at TIMESTAMP NULL AFTER advance_zoho_reference,
  ADD COLUMN balance_zoho_applied_at TIMESTAMP NULL AFTER balance_zoho_reference,
  ADD COLUMN freight_zoho_applied_at TIMESTAMP NULL AFTER freight_zoho_reference;

-- ================================================================
-- SECTION CJ — ZOHO BOOKS STAGE 3: VENDORS, BILLS, VENDOR PAYMENTS, EXPENSES (2026-10-29)
-- Suppliers and logistics partners become Books vendors; a tax invoice
-- becomes a Books bill; each payment to a vendor becomes a Books vendor
-- payment applied to its bill (a payment on a proforma is held as an
-- advance until the tax invoice that replaces it is in Books); each order
-- expense becomes a Books expense, which the expense import skips.
-- docs/migrations/2026-10-29b-zoho-stage3-purchases.sql
-- ================================================================
ALTER TABLE suppliers ADD COLUMN zoho_contact_id VARCHAR(100) NULL;
ALTER TABLE logistics_partners ADD COLUMN zoho_contact_id VARCHAR(100) NULL;
ALTER TABLE order_vendor_bills
  ADD COLUMN zoho_bill_id VARCHAR(100) NULL,
  ADD COLUMN zoho_synced_at TIMESTAMP NULL;
ALTER TABLE order_vendor_bill_payments
  ADD COLUMN zoho_payment_id VARCHAR(100) NULL,
  ADD COLUMN zoho_synced_at TIMESTAMP NULL,
  ADD COLUMN zoho_applied_at TIMESTAMP NULL;
ALTER TABLE order_expenses
  ADD COLUMN zoho_expense_id VARCHAR(100) NULL,
  ADD COLUMN zoho_synced_at TIMESTAMP NULL;

-- ================================================================
-- SECTION CK — SHIPPING BILL AND REVERSE CHARGE (owner decisions 2026-10-29)
-- The shipping bill's number, date and customs exchange rate (INR per unit
-- of the order currency): the CI and Debit Note go to Zoho Books at that
-- rate. A transport bill from a goods transport agency that charges no GST
-- can be marked reverse charge (NexaCrest pays the 5 % GST itself).
-- docs/migrations/2026-10-29e-shipping-bill-and-reverse-charge.sql
-- ================================================================
ALTER TABLE order_shipping
  ADD COLUMN shipping_bill_no VARCHAR(30) NULL,
  ADD COLUMN shipping_bill_date DATE NULL,
  ADD COLUMN customs_exchange_rate DECIMAL(12,4) NULL;
ALTER TABLE order_vendor_bills
  ADD COLUMN gst_reverse_charge TINYINT(1) NOT NULL DEFAULT 0;

-- ================================================================
-- SECTION CL — COST ENTRIES, LC RECEIPT AND EXPORT BENEFITS IN ZOHO BOOKS
-- (owner decisions 2026-10-29)
-- Real paid cost entries go to Zoho Books as expenses (paid_from says
-- from where); the money the bank pays under an LC goes as a customer
-- payment applied to the CI; an export benefit goes as a journal when
-- received. Each table remembers what is already in Books.
-- docs/migrations/2026-10-29f-zoho-costs-lc-benefits.sql
-- ================================================================
ALTER TABLE order_cost_entries
  ADD COLUMN paid_from ENUM('company_account','company_card') NULL,
  ADD COLUMN zoho_expense_id VARCHAR(50) NULL,
  ADD COLUMN zoho_synced_at TIMESTAMP NULL,
  ADD COLUMN zoho_pushed_hash CHAR(64) NULL;
ALTER TABLE order_lc_details
  ADD COLUMN lc_received_at DATE NULL,
  ADD COLUMN lc_received_amount DECIMAL(14,2) NULL,
  ADD COLUMN lc_inr_credited DECIMAL(14,2) NULL,
  ADD COLUMN lc_bank_charges_inr DECIMAL(14,2) NULL,
  ADD COLUMN lc_received_by BIGINT UNSIGNED NULL,
  ADD COLUMN lc_zoho_payment_id VARCHAR(50) NULL,
  ADD COLUMN lc_zoho_synced_at TIMESTAMP NULL,
  ADD COLUMN lc_zoho_applied_at TIMESTAMP NULL;
ALTER TABLE ca_export_benefits
  ADD COLUMN zoho_journal_id VARCHAR(50) NULL,
  ADD COLUMN zoho_synced_at TIMESTAMP NULL,
  ADD COLUMN zoho_pushed_hash CHAR(64) NULL;

-- ================================================================
-- SECTION CM — LC PAYMENT IN THE INR SETTLEMENT REGISTER
-- (owner decision 2026-10-29, CAFIN change confirmed twice)
-- The money the bank pays under an LC is its own leg in the INR
-- Settlement Register, with its FIRC / eBRC realization proof.
-- docs/migrations/2026-10-30a-lc-payment-firc.sql
-- ================================================================
ALTER TABLE order_lc_details
  ADD COLUMN lc_firc_reference VARCHAR(100) NULL,
  ADD COLUMN lc_firc_received_at DATE NULL;

-- ================================================================
-- SECTION CN — TEAM INCENTIVES AND ASSOCIATES
-- (owner decision 2026-10-30, mockups approved)
-- The team incentive program (settings, each person's incentive role,
-- each order's incentive and the people on it, the payouts by incentive
-- month) and the associate register (outside people who introduce new
-- clients under a signed agreement). Both become the order's cost as a
-- commission cost entry (incentive_kind) once the buyer has fully paid.
-- docs/migrations/2026-10-30b-team-incentives.sql
-- ================================================================
CREATE TABLE associates (
  id                  BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name                VARCHAR(150) NOT NULL,
  based_in            ENUM('india','abroad') NOT NULL DEFAULT 'india',
  country             VARCHAR(80) NULL,
  currency_code       CHAR(3) NOT NULL DEFAULT 'INR',
  email               VARCHAR(190) NULL,
  phone               VARCHAR(40) NULL,
  tax_id              VARCHAR(50) NULL,
  agreement_signed_on DATE NULL,
  agreement_file_id   BIGINT UNSIGNED NULL,            -- the signed agreement (file_store, context associate_agreement) — docs/migrations/2026-10-30d
  status              ENUM('active','inactive') NOT NULL DEFAULT 'active',
  notes               VARCHAR(500) NULL,
  created_by          BIGINT UNSIGNED NULL,
  created_at          TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (created_by) REFERENCES users(id),
  CONSTRAINT fk_associates_agreement_file FOREIGN KEY (agreement_file_id) REFERENCES file_store(id)
) ENGINE=InnoDB;
ALTER TABLE clients
  ADD COLUMN associate_id BIGINT UNSIGNED NULL,
  ADD COLUMN associate_registered_on DATE NULL,
  ADD CONSTRAINT fk_clients_associate FOREIGN KEY (associate_id) REFERENCES associates(id);
ALTER TABLE order_cost_entries
  ADD COLUMN incentive_kind ENUM('team','associate') NULL;
CREATE TABLE incentive_settings (
  setting_key   VARCHAR(60) NOT NULL PRIMARY KEY,
  setting_value TEXT NULL,
  updated_by    BIGINT UNSIGNED NULL,
  updated_at    TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  FOREIGN KEY (updated_by) REFERENCES users(id)
) ENGINE=InnoDB;
CREATE TABLE user_incentive_roles (
  user_id BIGINT UNSIGNED NOT NULL,
  role    VARCHAR(40) NOT NULL,                       -- incentive_roles.role_key (D-245 P4: an editable list)
  PRIMARY KEY (user_id, role),
  FOREIGN KEY (user_id) REFERENCES users(id)
) ENGINE=InnoDB;
CREATE TABLE order_incentives (
  order_id                BIGINT UNSIGNED NOT NULL PRIMARY KEY,
  associate_mode          ENUM('auto','yes','no') NOT NULL DEFAULT 'auto',
  people_customised       TINYINT(1) NOT NULL DEFAULT 0,
  locked_at               TIMESTAMP NULL,
  fully_paid_on           DATE NULL,
  incentive_month         CHAR(7) NULL,
  profit_basis_inr        DECIMAL(14,2) NULL,
  team_total_inr          DECIMAL(14,2) NULL,
  associate_id            BIGINT UNSIGNED NULL,
  associate_order_number  INT NULL,
  associate_rate_pct      DECIMAL(5,2) NULL,
  associate_amount_fc     DECIMAL(14,2) NULL,
  associate_currency      CHAR(3) NULL,
  associate_amount_inr    DECIMAL(14,2) NULL,
  team_cost_entry_id      BIGINT UNSIGNED NULL,
  associate_cost_entry_id BIGINT UNSIGNED NULL,
  updated_by              BIGINT UNSIGNED NULL,
  updated_at              TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  FOREIGN KEY (order_id) REFERENCES orders(id),
  FOREIGN KEY (associate_id) REFERENCES associates(id),
  FOREIGN KEY (updated_by) REFERENCES users(id)
) ENGINE=InnoDB;
CREATE TABLE order_incentive_people (
  order_id BIGINT UNSIGNED NOT NULL,
  role     VARCHAR(40) NOT NULL,                      -- incentive_roles.role_key
  user_id  BIGINT UNSIGNED NOT NULL,
  PRIMARY KEY (order_id, role, user_id),
  FOREIGN KEY (order_id) REFERENCES orders(id),
  FOREIGN KEY (user_id) REFERENCES users(id)
) ENGINE=InnoDB;
CREATE TABLE incentive_payouts (
  id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  order_id        BIGINT UNSIGNED NOT NULL,
  payee_kind      ENUM('staff','associate') NOT NULL,
  user_id         BIGINT UNSIGNED NULL,
  associate_id    BIGINT UNSIGNED NULL,
  role            VARCHAR(40) NOT NULL,              -- incentive_roles.role_key, or 'associate'
  amount_inr      DECIMAL(14,2) NOT NULL,
  amount_fc       DECIMAL(14,2) NULL,
  currency_code   CHAR(3) NULL,
  incentive_month CHAR(7) NOT NULL,
  status          ENUM('due','paid') NOT NULL DEFAULT 'due',
  paid_on         DATE NULL,
  paid_inr        DECIMAL(14,2) NULL,
  tds_inr         DECIMAL(14,2) NULL,
  paid_by         BIGINT UNSIGNED NULL,
  created_at      TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (order_id) REFERENCES orders(id),
  FOREIGN KEY (user_id) REFERENCES users(id),
  FOREIGN KEY (associate_id) REFERENCES associates(id),
  FOREIGN KEY (paid_by) REFERENCES users(id),
  INDEX idx_incentive_payouts_month (incentive_month),
  INDEX idx_incentive_payouts_user (user_id)
) ENGINE=InnoDB;

-- ---------------------------------------------------------------------------
-- Owner rule D-212 (2026-10-31): every money record has a correct description.
-- The bank / payment references the app builds each description from
-- (migration docs/migrations/2026-10-31b-payment-references.sql).
-- ---------------------------------------------------------------------------
ALTER TABLE order_payment_status
  ADD COLUMN advance_bank_reference VARCHAR(100) NULL AFTER advance_firc_received_at,
  ADD COLUMN balance_bank_reference VARCHAR(100) NULL AFTER balance_firc_received_at,
  ADD COLUMN freight_bank_reference VARCHAR(100) NULL AFTER freight_firc_received_at;
ALTER TABLE order_lc_details ADD COLUMN lc_bank_reference VARCHAR(100) NULL AFTER lc_firc_reference;
ALTER TABLE incentive_payouts
  ADD COLUMN paid_via VARCHAR(20) NULL AFTER tds_inr,
  ADD COLUMN paid_reference VARCHAR(100) NULL AFTER paid_via;
-- Owner decision 2 Nov 2026 (D-235): TDS on associate commission worked out by the app (migration 2026-11-02x-associate-tds.sql).
ALTER TABLE incentive_payouts
  ADD COLUMN tds_rate DECIMAL(5,2) NULL AFTER tds_inr,
  ADD COLUMN tds_section VARCHAR(20) NULL AFTER tds_rate,
  ADD COLUMN tds_reason VARCHAR(255) NULL AFTER tds_section,
  ADD COLUMN tds_override_reason VARCHAR(255) NULL AFTER tds_reason,
  ADD COLUMN tds_challan_no VARCHAR(40) NULL AFTER tds_override_reason,
  ADD COLUMN tds_challan_date DATE NULL AFTER tds_challan_no,
  ADD COLUMN tds_shortfall_inr DECIMAL(14,2) NULL AFTER tds_challan_date; -- QA batch 4, MON-1: TDS owed after this payout (capped at the payout), carried to the next
ALTER TABLE ca_export_benefits ADD COLUMN received_reference VARCHAR(100) NULL AFTER received_at;
ALTER TABLE order_cancellations
  ADD COLUMN refund_paid_at DATE NULL AFTER refund_notes,
  ADD COLUMN refund_reference VARCHAR(100) NULL AFTER refund_paid_at;
ALTER TABLE order_inspection_fees
  ADD COLUMN agency_name VARCHAR(150) NULL AFTER fee_amount,
  ADD COLUMN agency_invoice_no VARCHAR(60) NULL AFTER agency_name; -- D-212 Batch 2 (migration 2026-10-31c-inspection-agency.sql)

-- Owner decision 2026-10-31: GST refunds under LUT, claimed per period (migration 2026-10-31d-gst-refunds.sql).
CREATE TABLE gst_refund_claims (
  id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  period_from     DATE NOT NULL,
  period_to       DATE NOT NULL,
  claim_arn       VARCHAR(30) NOT NULL,
  filed_on        DATE NOT NULL,
  amount_claimed  DECIMAL(14,2) NOT NULL,
  amount_refused  DECIMAL(14,2) NOT NULL DEFAULT 0,
  refused_note    VARCHAR(255) NULL,
  recorded_by     BIGINT UNSIGNED NULL,
  created_at      TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_gst_refund_claims_arn (claim_arn),
  FOREIGN KEY (recorded_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE gst_refund_credits (
  id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  claim_id        BIGINT UNSIGNED NOT NULL,
  amount          DECIMAL(14,2) NOT NULL,
  credited_on     DATE NOT NULL,
  bank_reference  VARCHAR(100) NOT NULL,
  part            ENUM('provisional','final') NOT NULL,
  zoho_journal_id VARCHAR(40) NULL,
  zoho_synced_at  DATETIME NULL,
  recorded_by     BIGINT UNSIGNED NULL,
  created_at      TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (claim_id) REFERENCES gst_refund_claims(id),
  FOREIGN KEY (recorded_by) REFERENCES users(id),
  INDEX idx_gst_refund_credits_claim (claim_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Owner decision D-214 (2026-10-31), phase 1: departments, designations, memberships
-- (migration docs/migrations/2026-11-01a-departments.sql).
CREATE TABLE departments (
  id                  BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  code                VARCHAR(20) NOT NULL,
  name                VARCHAR(100) NOT NULL,
  color               CHAR(7) NOT NULL DEFAULT '#3a4140',
  sees_whole_company  TINYINT(1) NOT NULL DEFAULT 0,
  sort_order          INT NOT NULL DEFAULT 0,
  is_active           TINYINT(1) NOT NULL DEFAULT 1,
  created_at          TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_departments_code (code),
  UNIQUE KEY uq_departments_name (name)
) ENGINE=InnoDB;

CREATE TABLE department_designations (
  id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  department_id   BIGINT UNSIGNED NOT NULL,
  title           VARCHAR(100) NOT NULL,
  level           ENUM('executive','manager','director','other') NOT NULL DEFAULT 'executive',
  role_id         BIGINT UNSIGNED NOT NULL,
  approval_limit_inr DECIMAL(14,2) NULL,
  sort_order      INT NOT NULL DEFAULT 0,
  is_active       TINYINT(1) NOT NULL DEFAULT 1,
  created_at      TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_designation_title (department_id, title),
  FOREIGN KEY (department_id) REFERENCES departments(id),
  FOREIGN KEY (role_id) REFERENCES roles(id)
) ENGINE=InnoDB;

CREATE TABLE user_department_memberships (
  id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id         BIGINT UNSIGNED NOT NULL,
  designation_id  BIGINT UNSIGNED NOT NULL,
  starts_on       DATE NOT NULL,
  ends_on         DATE NULL,
  is_default      TINYINT(1) NOT NULL DEFAULT 0,
  created_by      BIGINT UNSIGNED NULL,
  created_at      TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  ended_by        BIGINT UNSIGNED NULL,
  FOREIGN KEY (user_id) REFERENCES users(id),
  FOREIGN KEY (designation_id) REFERENCES department_designations(id),
  FOREIGN KEY (created_by) REFERENCES users(id),
  FOREIGN KEY (ended_by) REFERENCES users(id),
  INDEX idx_memberships_user (user_id)
) ENGINE=InnoDB;

ALTER TABLE audit_log ADD COLUMN acting_as VARCHAR(160) NULL AFTER user_id;

ALTER TABLE user_permissions ADD COLUMN expires_at DATE NULL AFTER reason;

-- Owner decision D-214 (2026-10-31), phase 3: Procurement — purchase requirements and supplier quotes
-- (docs/migrations/2026-11-01c-procurement.sql).
CREATE TABLE purchase_requirements (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  order_id BIGINT UNSIGNED NOT NULL,
  order_product_id BIGINT UNSIGNED NULL,
  description VARCHAR(500) NOT NULL,
  specification VARCHAR(1000) NULL,
  quantity DECIMAL(14,3) NOT NULL,
  unit VARCHAR(20) NULL,
  needed_by DATE NOT NULL,
  status ENUM('open','quoted','awarded','approved','received','cancelled') NOT NULL DEFAULT 'open',
  awarded_quote_id BIGINT UNSIGNED NULL,
  awarded_by BIGINT UNSIGNED NULL,
  awarded_at DATETIME NULL,
  approval_needed TINYINT(1) NOT NULL DEFAULT 0,
  approved_by BIGINT UNSIGNED NULL,
  approved_at DATETIME NULL,
  received_quantity DECIMAL(14,3) NULL,
  received_on DATE NULL,
  qc_result ENUM('passed','failed','passed_with_remarks') NULL,
  qc_note VARCHAR(500) NULL,
  received_by BIGINT UNSIGNED NULL,
  raised_by BIGINT UNSIGNED NOT NULL,
  raised_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  note VARCHAR(500) NULL,
  KEY idx_pr_order (order_id),
  KEY idx_pr_status (status),
  CONSTRAINT fk_pr_order FOREIGN KEY (order_id) REFERENCES orders(id)
) ENGINE=InnoDB;

CREATE TABLE purchase_quotes (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  requirement_id BIGINT UNSIGNED NOT NULL,
  supplier_id BIGINT UNSIGNED NOT NULL,
  unit_price_inr DECIMAL(14,2) NOT NULL,
  gst_percent DECIMAL(5,2) NOT NULL DEFAULT 0,
  lead_time_days INT NOT NULL,
  valid_until DATE NULL,
  quote_reference VARCHAR(100) NULL,
  note VARCHAR(500) NULL,
  recorded_by BIGINT UNSIGNED NOT NULL,
  recorded_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_pq_requirement (requirement_id),
  KEY idx_pq_supplier (supplier_id),
  CONSTRAINT fk_pq_requirement FOREIGN KEY (requirement_id) REFERENCES purchase_requirements(id),
  CONSTRAINT fk_pq_supplier FOREIGN KEY (supplier_id) REFERENCES suppliers(id)
) ENGINE=InnoDB;

-- Owner decision D-214 (2026-10-31), phase 4: coordination — one owner per department per order, and the
-- standard / escalation days of each kind of department task (docs/migrations/2026-11-01d-coordination.sql).
CREATE TABLE order_department_owners (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  order_id BIGINT UNSIGNED NOT NULL,
  department_id BIGINT UNSIGNED NOT NULL,
  user_id BIGINT UNSIGNED NOT NULL,
  assigned_by BIGINT UNSIGNED NOT NULL,
  assigned_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_order_department_owner (order_id, department_id),
  KEY idx_odo_user (user_id),
  CONSTRAINT fk_odo_order FOREIGN KEY (order_id) REFERENCES orders(id),
  CONSTRAINT fk_odo_department FOREIGN KEY (department_id) REFERENCES departments(id),
  CONSTRAINT fk_odo_user FOREIGN KEY (user_id) REFERENCES users(id)
) ENGINE=InnoDB;

CREATE TABLE department_task_types (
  task_key VARCHAR(50) PRIMARY KEY,
  department_code VARCHAR(20) NOT NULL,
  title VARCHAR(150) NOT NULL,
  standard_days INT NOT NULL,
  escalate_after_days INT NOT NULL,
  sort_order INT NOT NULL DEFAULT 0
) ENGINE=InnoDB;

-- Owner decision D-215 (5a): the steps of an order's own payment schedule between the advance and the balance (docs/migrations/2026-11-01g-payment-milestones.sql).
CREATE TABLE order_payment_milestones (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  order_id BIGINT UNSIGNED NOT NULL,
  seq TINYINT UNSIGNED NOT NULL,
  pct DECIMAL(5,2) NOT NULL,
  due_text VARCHAR(200) NOT NULL,
  received_amount DECIMAL(14,2) NULL,
  received_on DATE NULL,
  exchange_rate DECIMAL(12,4) NULL,
  bank_reference VARCHAR(100) NULL,
  staff_note VARCHAR(255) NULL,
  recorded_by BIGINT UNSIGNED NULL,
  recorded_at DATETIME NULL,
  cleared_on DATE NULL,
  cleared_by BIGINT UNSIGNED NULL,
  zoho_reference VARCHAR(64) NULL,
  zoho_applied_at DATETIME NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_opm_order_seq (order_id, seq),
  CONSTRAINT fk_opm_order FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- Owner decision D-215 (5a): product categories and their attributes (docs/migrations/2026-11-01h-product-categories.sql).
CREATE TABLE product_categories (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(80) NOT NULL,
  is_system TINYINT(1) NOT NULL DEFAULT 0,
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  sort_order INT NOT NULL DEFAULT 0,
  created_by BIGINT UNSIGNED NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_product_categories_name (name)
) ENGINE=InnoDB;

CREATE TABLE product_category_attributes (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  category_id BIGINT UNSIGNED NOT NULL,
  label VARCHAR(60) NOT NULL,
  sort_order INT NOT NULL DEFAULT 0,
  UNIQUE KEY uq_pca_category_label (category_id, label),
  CONSTRAINT fk_pca_category FOREIGN KEY (category_id) REFERENCES product_categories(id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- Owner decision 1 Nov 2026 (C-7): the daily per-person digest, sent once a day per person.
CREATE TABLE daily_digest_log (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id BIGINT UNSIGNED NOT NULL,
  digest_date DATE NOT NULL,
  items INT NOT NULL DEFAULT 0,
  sent_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_daily_digest_user_date (user_id, digest_date),
  CONSTRAINT fk_daily_digest_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- ================================================================
-- Owner decision 1 Nov 2026 ("AS all as recommended"): the associate system — portal, invitations,
-- bank details, documents, history, rate fixed on the order, payouts on hold / claw-back.
-- Same statements as docs/migrations/2026-11-02a-associate-system.sql (structure part).
-- ================================================================
-- ---------------------------------------------------------------- associates
-- Status life cycle: invited → active → suspended / ended ('inactive' kept for old rows).
ALTER TABLE associates MODIFY COLUMN status ENUM('invited','active','suspended','ended','inactive') NOT NULL DEFAULT 'invited';


SET @t := 'associates';
SET @c := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = @t AND COLUMN_NAME = 'personal_code');
SET @s := IF(@c = 0, 'ALTER TABLE associates
  ADD COLUMN personal_code VARCHAR(24) NULL,
  ADD COLUMN no_commission TINYINT(1) NOT NULL DEFAULT 0,
  ADD COLUMN agreement_ends_on DATE NULL,
  ADD COLUMN relationship_manager_id BIGINT UNSIGNED NULL,
  ADD COLUMN pan VARCHAR(20) NULL,
  ADD COLUMN gstin VARCHAR(20) NULL,
  ADD COLUMN address TEXT NULL,
  ADD COLUMN password_hash VARCHAR(255) NULL,
  ADD COLUMN portal_enabled TINYINT(1) NOT NULL DEFAULT 0,
  ADD COLUMN force_password_change TINYINT(1) NOT NULL DEFAULT 1,
  ADD COLUMN failed_login_count INT NOT NULL DEFAULT 0,
  ADD COLUMN locked_until DATETIME NULL,
  ADD COLUMN last_login_at DATETIME NULL,
  ADD COLUMN zoho_contact_id VARCHAR(40) NULL,
  ADD COLUMN status_reason VARCHAR(500) NULL,
  ADD UNIQUE KEY uq_associates_personal_code (personal_code),
  ADD CONSTRAINT fk_associates_rm FOREIGN KEY (relationship_manager_id) REFERENCES users(id)', 'SELECT 1');
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- An associate's e-mail is their portal login: one associate per e-mail.
SET @c := (SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'associates' AND INDEX_NAME = 'uq_associates_email');
SET @s := IF(@c = 0, 'ALTER TABLE associates ADD UNIQUE KEY uq_associates_email (email)', 'SELECT 1');
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- ---------------------------------------------------------------- portal tokens (set password, login codes)
CREATE TABLE IF NOT EXISTS associate_tokens (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  associate_id BIGINT UNSIGNED NOT NULL,
  purpose ENUM('set_password','login_code') NOT NULL,
  token_hash CHAR(64) NOT NULL,
  expires_at DATETIME NOT NULL,
  used_at DATETIME NULL,
  attempts INT NOT NULL DEFAULT 0,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_associate_tokens_lookup (purpose, token_hash),
  CONSTRAINT fk_associate_tokens_associate FOREIGN KEY (associate_id) REFERENCES associates(id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- ---------------------------------------------------------------- bank accounts (AS-7)
CREATE TABLE IF NOT EXISTS associate_bank_accounts (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  associate_id BIGINT UNSIGNED NOT NULL,
  status ENUM('pending','verified','rejected','superseded') NOT NULL DEFAULT 'pending',
  holder_name VARCHAR(150) NOT NULL,
  account_number_enc TEXT NOT NULL,
  account_last4 VARCHAR(4) NOT NULL,
  ifsc VARCHAR(11) NULL,
  swift VARCHAR(11) NULL,
  bank_name VARCHAR(150) NOT NULL,
  bank_branch_address VARCHAR(300) NULL,
  intermediary_bank VARCHAR(300) NULL,
  account_currency CHAR(3) NOT NULL DEFAULT 'INR',
  proof_file_id BIGINT UNSIGNED NULL,
  requested_by_associate TINYINT(1) NOT NULL DEFAULT 0,
  requested_by_user BIGINT UNSIGNED NULL,
  requested_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  check_method VARCHAR(200) NULL,
  first_checked_by BIGINT UNSIGNED NULL,
  first_checked_at DATETIME NULL,
  verified_by BIGINT UNSIGNED NULL,
  verified_at DATETIME NULL,
  usable_from DATE NULL,
  rejected_reason VARCHAR(300) NULL,
  KEY idx_associate_bank_associate (associate_id, status),
  CONSTRAINT fk_associate_bank_associate FOREIGN KEY (associate_id) REFERENCES associates(id),
  CONSTRAINT fk_associate_bank_proof FOREIGN KEY (proof_file_id) REFERENCES file_store(id),
  CONSTRAINT fk_associate_bank_first FOREIGN KEY (first_checked_by) REFERENCES users(id),
  CONSTRAINT fk_associate_bank_verified FOREIGN KEY (verified_by) REFERENCES users(id)
) ENGINE=InnoDB;

-- ---------------------------------------------------------------- KYC, invoices, tax papers
CREATE TABLE IF NOT EXISTS associate_documents (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  associate_id BIGINT UNSIGNED NOT NULL,
  kind VARCHAR(30) NOT NULL,
  payout_id BIGINT UNSIGNED NULL,
  file_id BIGINT UNSIGNED NOT NULL,
  reference VARCHAR(100) NULL,
  uploaded_by_associate TINYINT(1) NOT NULL DEFAULT 0,
  uploaded_by_user BIGINT UNSIGNED NULL,
  status ENUM('received','accepted','rejected') NOT NULL DEFAULT 'received',
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_associate_documents (associate_id, kind),
  CONSTRAINT fk_associate_documents_associate FOREIGN KEY (associate_id) REFERENCES associates(id),
  CONSTRAINT fk_associate_documents_file FOREIGN KEY (file_id) REFERENCES file_store(id)
) ENGINE=InnoDB;

-- ---------------------------------------------------------------- invitations (AS-5)
CREATE TABLE IF NOT EXISTS associate_invitations (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  associate_id BIGINT UNSIGNED NOT NULL,
  kind ENUM('client_link','personal_code') NOT NULL,
  token VARCHAR(64) NULL,
  company_name VARCHAR(255) NULL,
  country VARCHAR(100) NULL,
  buyer_email VARCHAR(255) NULL, -- D-485: optional, for NexaCrest only (migration 2026-12-04i)
  status ENUM('created','opened','registered','accepted','not_accepted','expired','cancelled') NOT NULL DEFAULT 'created',
  expires_at DATETIME NULL,
  opened_at DATETIME NULL,
  submission_id BIGINT UNSIGNED NULL,
  client_id BIGINT UNSIGNED NULL,
  decided_at DATETIME NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_associate_invitations_token (token),
  KEY idx_associate_invitations_associate (associate_id, status),
  CONSTRAINT fk_associate_invitations_associate FOREIGN KEY (associate_id) REFERENCES associates(id)
) ENGINE=InnoDB;

-- The buyer's own registration through an associate's link or code.
SET @c := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'client_intake_submissions' AND COLUMN_NAME = 'associate_id');
SET @s := IF(@c = 0, 'ALTER TABLE client_intake_submissions
  ADD COLUMN associate_id BIGINT UNSIGNED NULL,
  ADD COLUMN associate_invitation_id BIGINT UNSIGNED NULL,
  ADD COLUMN introduction_confirmed TINYINT(1) NOT NULL DEFAULT 0,
  ADD COLUMN email_code_hash CHAR(64) NULL,
  ADD COLUMN email_code_expires_at DATETIME NULL,
  ADD COLUMN email_verified_at DATETIME NULL,
  ADD COLUMN website VARCHAR(200) NULL,
  ADD CONSTRAINT fk_intake_associate FOREIGN KEY (associate_id) REFERENCES associates(id)', 'SELECT 1');
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- The client's lock to its associate.
SET @c := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'clients' AND COLUMN_NAME = 'associate_locked_until');
SET @s := IF(@c = 0, 'ALTER TABLE clients
  ADD COLUMN associate_locked_until DATE NULL,
  ADD COLUMN associate_source VARCHAR(20) NULL,
  ADD COLUMN associate_invitation_id BIGINT UNSIGNED NULL', 'SELECT 1');
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- ---------------------------------------------------------------- history, notices, messages
CREATE TABLE IF NOT EXISTS associate_events (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  associate_id BIGINT UNSIGNED NOT NULL,
  client_id BIGINT UNSIGNED NULL,
  order_id BIGINT UNSIGNED NULL,
  invitation_id BIGINT UNSIGNED NULL,
  event VARCHAR(40) NOT NULL,
  message VARCHAR(1000) NOT NULL, -- D-470 (2026-12-04f)
  user_id BIGINT UNSIGNED NULL,
  is_notice TINYINT(1) NOT NULL DEFAULT 0,
  read_at DATETIME NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_associate_events (associate_id, created_at),
  CONSTRAINT fk_associate_events_associate FOREIGN KEY (associate_id) REFERENCES associates(id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS associate_messages (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  associate_id BIGINT UNSIGNED NOT NULL,
  from_associate TINYINT(1) NOT NULL,
  user_id BIGINT UNSIGNED NULL,
  body TEXT NOT NULL,
  read_at DATETIME NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_associate_messages (associate_id, created_at),
  CONSTRAINT fk_associate_messages_associate FOREIGN KEY (associate_id) REFERENCES associates(id)
) ENGINE=InnoDB;

-- ---------------------------------------------------------------- orders: the rate fixed when the order is made (AS-17)
SET @c := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'orders' AND COLUMN_NAME = 'associate_rate_pct');
SET @s := IF(@c = 0, 'ALTER TABLE orders
  ADD COLUMN associate_id BIGINT UNSIGNED NULL,
  ADD COLUMN associate_rate_pct DECIMAL(5,2) NULL,
  ADD COLUMN associate_rate_source VARCHAR(10) NULL', 'SELECT 1');
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- ---------------------------------------------------------------- payouts: hold, claw-back, invoice
ALTER TABLE incentive_payouts MODIFY COLUMN status ENUM('due','paid','held') NOT NULL DEFAULT 'due';
SET @c := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'incentive_payouts' AND COLUMN_NAME = 'hold_reason');
SET @s := IF(@c = 0, 'ALTER TABLE incentive_payouts
  ADD COLUMN hold_reason VARCHAR(300) NULL,
  ADD COLUMN clawback_of_payout_id BIGINT UNSIGNED NULL,
  ADD COLUMN note VARCHAR(300) NULL', 'SELECT 1');
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- ---------------------------------------------------------------- every personal code ever issued (guarantee: a code belongs to one associate for ever, never reissued)
CREATE TABLE IF NOT EXISTS associate_codes (
  code VARCHAR(30) NOT NULL PRIMARY KEY,
  associate_id BIGINT UNSIGNED NOT NULL,
  issued_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  retired_at DATETIME NULL,
  KEY idx_associate_codes_associate (associate_id),
  CONSTRAINT fk_associate_codes_associate FOREIGN KEY (associate_id) REFERENCES associates(id)
) ENGINE=InnoDB;
INSERT INTO associate_codes (code, associate_id)
SELECT a.personal_code, a.id FROM associates a WHERE a.personal_code IS NOT NULL AND NOT EXISTS (SELECT 1 FROM associate_codes c WHERE c.code = a.personal_code);

-- Gap list answers 1 Nov 2026 (D-218, G-4): LC dates and LC amendments — docs/migrations/2026-11-02c-gap-due-dates-lc.sql
-- ---------------------------------------------------------------- G-4: LC dates
SET @c := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'order_lc_details' AND COLUMN_NAME = 'lc_expiry_date');
SET @s := IF(@c = 0, 'ALTER TABLE order_lc_details
  ADD COLUMN lc_issue_date DATE NULL,
  ADD COLUMN lc_expiry_date DATE NULL,
  ADD COLUMN lc_last_shipment_date DATE NULL,
  ADD COLUMN lc_presentation_deadline DATE NULL', 'SELECT 1');
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- ---------------------------------------------------------------- G-4: LC amendments
CREATE TABLE IF NOT EXISTS order_lc_amendments (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  order_id BIGINT UNSIGNED NOT NULL,
  amended_on DATE NOT NULL,
  reference VARCHAR(100) NOT NULL,
  change_text VARCHAR(500) NOT NULL,
  file_id BIGINT UNSIGNED NULL,
  recorded_by BIGINT UNSIGNED NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_order_lc_amendments_order (order_id, amended_on),
  CONSTRAINT fk_order_lc_amendments_order FOREIGN KEY (order_id) REFERENCES orders(id),
  CONSTRAINT fk_order_lc_amendments_file FOREIGN KEY (file_id) REFERENCES file_store(id),
  CONSTRAINT fk_order_lc_amendments_user FOREIGN KEY (recorded_by) REFERENCES users(id)
) ENGINE=InnoDB;


-- Gap list G-1 / G-3 (owner, 1 Nov 2026): inspection result, shipment gate overrides — docs/migrations/2026-11-02b-gap-shipment-gates.sql
CREATE TABLE IF NOT EXISTS order_inspections (
  id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  order_id        BIGINT UNSIGNED NOT NULL UNIQUE,
  result          ENUM('passed','failed') NOT NULL,
  inspected_on    DATE NOT NULL,
  agency_name     VARCHAR(150) NOT NULL,
  report_file_id  BIGINT UNSIGNED NOT NULL,
  note            VARCHAR(500) NULL,
  recorded_by     BIGINT UNSIGNED NULL,
  recorded_at     TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  CONSTRAINT fk_order_inspections_order FOREIGN KEY (order_id) REFERENCES orders(id),
  CONSTRAINT fk_order_inspections_file FOREIGN KEY (report_file_id) REFERENCES file_store(id),
  CONSTRAINT fk_order_inspections_user FOREIGN KEY (recorded_by) REFERENCES users(id)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS order_shipment_gate_overrides (
  id          BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  order_id    BIGINT UNSIGNED NOT NULL,
  gates       VARCHAR(60) NOT NULL,          -- 'balance', 'inspection' or 'balance,inspection'
  reason      VARCHAR(500) NOT NULL,
  user_id     BIGINT UNSIGNED NOT NULL,
  created_at  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_shipment_gate_overrides_order (order_id),
  CONSTRAINT fk_shipment_gate_overrides_order FOREIGN KEY (order_id) REFERENCES orders(id),
  CONSTRAINT fk_shipment_gate_overrides_user FOREIGN KEY (user_id) REFERENCES users(id)
) ENGINE=InnoDB;

-- Gap list G-5 (1 Nov 2026): buyer payment receipts and approved shortfalls (docs/migrations/2026-11-02d-gap-part-payments.sql).
CREATE TABLE IF NOT EXISTS order_payment_receipts (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  order_id BIGINT UNSIGNED NOT NULL,
  leg ENUM('advance','freight','balance','milestone') NOT NULL,
  milestone_id BIGINT UNSIGNED NULL,
  amount DECIMAL(14,2) NOT NULL,
  received_on DATE NOT NULL,
  exchange_rate DECIMAL(12,4) NULL,
  bank_reference VARCHAR(100) NULL,
  staff_note VARCHAR(255) NULL,
  difference_reason VARCHAR(20) NULL,
  difference_reason_id BIGINT UNSIGNED NULL,
  difference_reason_text VARCHAR(255) NULL,
  difference_reason_custom TINYINT(1) NOT NULL DEFAULT 0,
  bank_charges DECIMAL(14,2) NULL,
  bank_charges_inr DECIMAL(14,2) NULL,
  bank_charges_cost_id BIGINT UNSIGNED NULL,
  own_bank_charges_inr DECIMAL(14,2) NULL,      -- our own bank's inward-remittance fee (INR incl. GST), D-227 follow-up
  own_bank_charges_cost_id BIGINT UNSIGNED NULL,
  -- D-244 (4 Nov 2026): the INR the bank actually credited is typed; the rate is worked out from it
  -- (inr_credited ÷ amount). NULL = "INR not known yet" (rate typed instead, register shows an estimate).
  inr_credited DECIMAL(14,2) NULL,
  bank_rate DECIMAL(12,4) NULL,                  -- optional: the rate printed on the bank's advice
  rate_gap_inr DECIMAL(14,2) NULL,               -- amount × bank_rate − inr_credited, when bank_rate is given
  rate_gap_choice VARCHAR(20) NULL,              -- 'bank_charges' | 'other' when |gap| > ₹1
  rate_gap_reason VARCHAR(255) NULL,             -- the staff reason for 'other'
  rate_gap_cost_id BIGINT UNSIGNED NULL,         -- Bank Charges order cost booked for 'bank_charges'
  recorded_by BIGINT UNSIGNED NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_payment_receipts_leg (order_id, leg, milestone_id),
  CONSTRAINT fk_payment_receipts_order FOREIGN KEY (order_id) REFERENCES orders(id)
) ENGINE=InnoDB;

-- Owner follow-up on point 18 (2 Nov 2026): admin-managed "Why is it different?" reasons (docs/migrations/2026-11-02t-remittance-difference-reasons.sql).
CREATE TABLE IF NOT EXISTS remittance_difference_reasons (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  label VARCHAR(150) NOT NULL,
  treatment ENUM('bank_charges','short','excess') NOT NULL,
  sort_order INT NOT NULL DEFAULT 0,
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  created_by BIGINT UNSIGNED NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
  KEY idx_rdr_treatment (treatment, is_active, sort_order)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS order_payment_shortfalls (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  order_id BIGINT UNSIGNED NOT NULL,
  leg ENUM('advance','freight','balance','milestone') NOT NULL,
  milestone_id BIGINT UNSIGNED NULL,
  expected_amount DECIMAL(14,2) NOT NULL,
  received_amount DECIMAL(14,2) NOT NULL,
  shortfall_amount DECIMAL(14,2) NOT NULL,
  treatment ENUM('written_off','carried_to_balance') NOT NULL,
  reason VARCHAR(500) NOT NULL,
  approved_by BIGINT UNSIGNED NOT NULL,
  approved_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_payment_shortfalls_leg (order_id, leg, milestone_id),
  CONSTRAINT fk_payment_shortfalls_order FOREIGN KEY (order_id) REFERENCES orders(id)
) ENGINE=InnoDB;

-- Owner decision 1 Nov 2026 (D-221): self-approval rules (docs/migrations/2026-11-02f-self-approval-rules.sql).
CREATE TABLE IF NOT EXISTS self_approval_rules (
  rule_key VARCHAR(40) NOT NULL,
  role_id BIGINT UNSIGNED NOT NULL,
  PRIMARY KEY (rule_key, role_id),
  CONSTRAINT fk_self_approval_rules_role FOREIGN KEY (role_id) REFERENCES roles(id) ON DELETE CASCADE
) ENGINE=InnoDB;



-- Owner decision 2 Nov 2026 (point 4): Agreements register (docs/migrations/2026-11-02s-agreements-register.sql).
CREATE TABLE IF NOT EXISTS agreements (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  party_type ENUM('client','supplier','logistics_partner','associate','staff') NOT NULL,
  party_id BIGINT UNSIGNED NOT NULL,
  agreement_type VARCHAR(100) NOT NULL,
  title VARCHAR(200) NULL,
  signed_on DATE NOT NULL,
  starts_on DATE NULL,
  expires_on DATE NULL,
  file_id BIGINT UNSIGNED NULL,
  renews_agreement_id BIGINT UNSIGNED NULL,
  terminated_on DATE NULL,
  terminated_reason VARCHAR(500) NULL,
  notes TEXT NULL,
  created_by BIGINT UNSIGNED NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  KEY idx_agreements_party (party_type, party_id),
  KEY idx_agreements_expires (expires_on),
  CONSTRAINT fk_agreements_file FOREIGN KEY (file_id) REFERENCES file_store(id),
  CONSTRAINT fk_agreements_renews FOREIGN KEY (renews_agreement_id) REFERENCES agreements(id),
  CONSTRAINT fk_agreements_created_by FOREIGN KEY (created_by) REFERENCES users(id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS agreement_alerts_sent (
  agreement_key VARCHAR(40) NOT NULL,
  expires_on DATE NOT NULL,
  threshold_days INT NOT NULL,
  sent_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (agreement_key, expires_on, threshold_days)
) ENGINE=InnoDB;

-- ================================================================
-- Owner decision (2 Nov 2026, gap-list Q-6): ECGC buyer credit limit and
-- shipment declaration; claim tracking for export incentives; one-off
-- compliance reminders. docs/migrations/2026-11-02y-ecgc-ebrc-incentive-tracking.sql
-- ================================================================
ALTER TABLE clients
  ADD COLUMN ecgc_limit_amount DECIMAL(14,2) NULL,
  ADD COLUMN ecgc_limit_currency VARCHAR(10) NULL,
  ADD COLUMN ecgc_limit_approved_on DATE NULL,
  ADD COLUMN ecgc_limit_valid_to DATE NULL,
  ADD COLUMN ecgc_limit_ref VARCHAR(100) NULL,
  ADD COLUMN ecgc_limit_file_id BIGINT UNSIGNED NULL;
ALTER TABLE orders
  ADD COLUMN ecgc_declared_on DATE NULL,
  ADD COLUMN ecgc_declaration_ref VARCHAR(100) NULL;
ALTER TABLE ca_export_benefits
  ADD COLUMN sanctioned_amount DECIMAL(14,2) NULL,
  ADD COLUMN sanctioned_at DATE NULL,
  ADD COLUMN claim_deadline DATE NULL,
  ADD COLUMN claim_status VARCHAR(20) NOT NULL DEFAULT 'filed',
  ADD COLUMN rejected_reason VARCHAR(500) NULL;
CREATE TABLE IF NOT EXISTS compliance_alerts_sent (
  id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  alert_kind  VARCHAR(40)  NOT NULL,
  ref_key     VARCHAR(100) NOT NULL,
  threshold   VARCHAR(20)  NOT NULL,
  sent_on     DATE         NOT NULL,
  UNIQUE KEY uq_compliance_alert (alert_kind, ref_key, threshold)
) ENGINE=InnoDB;

-- Owner decision 2 Nov 2026 (D-238, migration 2026-11-02za): clients and the
-- Products menu kept in Zoho Books on their own (switches zoho_sync_clients /
-- zoho_sync_products, off by default). One way, app → Books.
ALTER TABLE clients ADD COLUMN zoho_synced_hash CHAR(64) NULL AFTER zoho_contact_id;
ALTER TABLE clients ADD COLUMN zoho_synced_at DATETIME NULL AFTER zoho_synced_hash;
ALTER TABLE catalog_products ADD COLUMN zoho_item_id VARCHAR(40) NULL AFTER is_active;
ALTER TABLE catalog_products ADD COLUMN zoho_synced_hash CHAR(64) NULL AFTER zoho_item_id;
ALTER TABLE catalog_products ADD COLUMN zoho_synced_at DATETIME NULL AFTER zoho_synced_hash;
CREATE TABLE zoho_pending_inactivations (
  id          BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  kind        VARCHAR(20)  NOT NULL,          -- 'item' (a product deleted while in Books)
  zoho_id     VARCHAR(40)  NOT NULL,
  name        VARCHAR(255) NOT NULL,
  created_at  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

-- Owner decision 2 Nov 2026 (D-239, migration 2026-11-02zb): Zoho API call meter and shared access-token cache.
CREATE TABLE IF NOT EXISTS zoho_api_usage (
  environment  VARCHAR(12) NOT NULL,              -- 'test' | 'production'
  bucket_type  VARCHAR(8)  NOT NULL,              -- 'minute' | 'day'
  bucket       VARCHAR(16) NOT NULL,              -- 'YYYY-MM-DD HH:MM' | 'YYYY-MM-DD' (Asia/Kolkata)
  calls        INT UNSIGNED NOT NULL DEFAULT 0,
  updated_at   TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (environment, bucket_type, bucket)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS zoho_token_cache (
  cache_key   CHAR(64)  NOT NULL PRIMARY KEY,     -- sha256(environment | refresh token)
  token_enc   TEXT      NOT NULL,                 -- access token, encrypted (APP_ENCRYPTION_KEY)
  expires_at  DATETIME  NOT NULL,
  updated_at  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Owner decision 2 Nov 2026 (D-240): the product an order line was picked from, who set
-- its price, and the product's selling unit. D-245 P2 (4 Nov 2026) removed the reference
-- selling price and its order-level discount approval (replaced by the price build-up below).
ALTER TABLE catalog_products ADD COLUMN reference_unit VARCHAR(30) NULL AFTER default_cha_cost;   -- the product's selling unit (filled into the order line)
ALTER TABLE order_products ADD COLUMN catalog_product_id BIGINT UNSIGNED NULL;
ALTER TABLE order_products ADD COLUMN price_set_by BIGINT UNSIGNED NULL;
ALTER TABLE order_products ADD CONSTRAINT fk_order_products_catalog_product FOREIGN KEY (catalog_product_id) REFERENCES catalog_products(id) ON DELETE SET NULL;

-- ================================================================
-- Owner decision D-245 (4 Nov 2026), phase P1: pricing build-up settings,
-- product pricing overrides, market (supplier) price dates, associate
-- commission levels and ladder. Go-live installs fresh (D-241): no migration.
-- ================================================================
CREATE TABLE pricing_settings (
  setting_key   VARCHAR(60)  NOT NULL PRIMARY KEY,
  setting_value VARCHAR(255) NOT NULL,
  updated_by    BIGINT UNSIGNED NULL,
  updated_at    TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  CONSTRAINT fk_pricing_settings_user FOREIGN KEY (updated_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Product overrides of the global pricing rules (NULL = use the global value).
ALTER TABLE catalog_products ADD COLUMN pricing_margin_pct DECIMAL(5,2) NULL;
ALTER TABLE catalog_products ADD COLUMN pricing_other_cost_mode ENUM('pct','usd') NULL;      -- % of the supplier price, or USD per unit
ALTER TABLE catalog_products ADD COLUMN pricing_other_cost_value DECIMAL(12,4) NULL;
ALTER TABLE catalog_products ADD COLUMN pricing_incentive_mode ENUM('pct','usd') NULL;       -- % of (minimum price − cost), or USD per unit
ALTER TABLE catalog_products ADD COLUMN pricing_incentive_value DECIMAL(12,4) NULL;
ALTER TABLE catalog_products ADD COLUMN pricing_buffer_pct DECIMAL(5,2) NULL;

-- Market prices: when the supplier quoted and until when; the quote it was copied from.
-- is_primary is shown as "used for pricing".
ALTER TABLE catalog_product_suppliers ADD COLUMN quoted_on DATE NULL;
ALTER TABLE catalog_product_suppliers ADD COLUMN valid_until DATE NULL;
ALTER TABLE catalog_product_suppliers ADD COLUMN purchase_quote_id BIGINT UNSIGNED NULL;

-- Associate commission levels (CRUD; a level in use can only be deactivated).
CREATE TABLE commission_levels (
  id          BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name        VARCHAR(60) NOT NULL,
  kind        ENUM('pct','fixed_usd') NOT NULL,            -- % of FOB, or a fixed USD amount per unit
  value       DECIMAL(12,4) NOT NULL,
  is_active   TINYINT(1) NOT NULL DEFAULT 1,
  sort_order  INT NOT NULL DEFAULT 0,
  created_by  BIGINT UNSIGNED NULL,
  updated_by  BIGINT UNSIGNED NULL,
  created_at  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_commission_levels_name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Ladder steps by counting-order number (to_order NULL = open-ended last step).
CREATE TABLE commission_ladder_steps (
  id          BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  from_order  INT NOT NULL,
  to_order    INT NULL,
  level_id    BIGINT UNSIGNED NOT NULL,
  updated_by  BIGINT UNSIGNED NULL,
  updated_at  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_commission_ladder_from (from_order),
  CONSTRAINT fk_commission_ladder_level FOREIGN KEY (level_id) REFERENCES commission_levels(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Per associate: a fixed level, or the ladder (stored now; used by commission from P3).
ALTER TABLE associates ADD COLUMN commission_mode ENUM('fixed','ladder') NOT NULL DEFAULT 'ladder';
ALTER TABLE associates ADD COLUMN commission_level_id BIGINT UNSIGNED NULL;
ALTER TABLE associates ADD CONSTRAINT fk_associates_commission_level FOREIGN KEY (commission_level_id) REFERENCES commission_levels(id);

-- ================================================================
-- Owner decision D-245 (4 Nov 2026), phase P2: prices on order lines. Each goods line
-- picked from Products is checked against the floor of whoever sells it (staff, or the
-- client's associate); below the floor it needs the MD's approval (never below the
-- minimum price), and the Proforma Invoice waits for it. The figures are fixed on the
-- line when the PI is issued. Go-live installs fresh (D-241): no migration.
-- ================================================================
ALTER TABLE order_products ADD COLUMN price_snapshot TEXT NULL;                        -- JSON: figures fixed when the PI was issued
ALTER TABLE order_products ADD COLUMN price_approval_requested_at DATETIME NULL;
ALTER TABLE order_products ADD COLUMN price_approval_requested_by BIGINT UNSIGNED NULL;
ALTER TABLE order_products ADD COLUMN price_approved_by BIGINT UNSIGNED NULL;
ALTER TABLE order_products ADD COLUMN price_approved_at DATETIME NULL;
ALTER TABLE order_products ADD COLUMN price_approval_reason VARCHAR(500) NULL;
ALTER TABLE order_products ADD COLUMN price_approved_unit_price DECIMAL(14,2) NULL;    -- the approval holds only while the line keeps this price
ALTER TABLE order_products ADD COLUMN price_approval_commission_zero TINYINT(1) NOT NULL DEFAULT 0; -- P3: no associate commission on this line
ALTER TABLE order_products ADD COLUMN price_approval_incentive_cut DECIMAL(14,2) NULL; -- P4: USD taken off this line's team incentive
ALTER TABLE order_products ADD COLUMN price_approval_assoc_floor DECIMAL(14,4) NULL; -- D-440: the associate's lowest price when approved below it (NULL = before D-440: commission 0)
ALTER TABLE order_products ADD CONSTRAINT fk_order_products_price_requested_by FOREIGN KEY (price_approval_requested_by) REFERENCES users(id);
ALTER TABLE order_products ADD CONSTRAINT fk_order_products_price_approved_by FOREIGN KEY (price_approved_by) REFERENCES users(id);

-- ================================================================
-- Owner decision D-245 (4 Nov 2026), phase P3: associate commission.
-- Commission on the final invoiced FOB of the goods, line by line, at the
-- commission level fixed on the order when the PI is issued; full payment only;
-- due N days after full payment, held while a buyer claim is open, paid in the
-- payout run; GST on top for GST-registered associates with a tax invoice;
-- taken back after payment only for fraud or breach. The client-number ladder
-- and the per-associate rung rates are gone (levels and ladder replace them).
-- Go-live installs fresh (D-241): no migration.
-- ================================================================
-- The commission level fixed on the order when its PI was issued.
ALTER TABLE orders ADD COLUMN associate_level_id BIGINT UNSIGNED NULL;
ALTER TABLE orders ADD COLUMN associate_level_name VARCHAR(60) NULL;
ALTER TABLE orders ADD COLUMN associate_level_kind ENUM('pct','fixed_usd') NULL;
ALTER TABLE orders ADD COLUMN associate_level_value DECIMAL(12,4) NULL;
ALTER TABLE orders ADD COLUMN associate_level_fixed_at DATETIME NULL;
-- Why a client's associate is forced on ("yes") for an order: MD only, with a reason.
ALTER TABLE order_incentives ADD COLUMN associate_mode_reason VARCHAR(300) NULL;
ALTER TABLE order_incentives ADD COLUMN associate_mode_set_by BIGINT UNSIGNED NULL;
-- What the commission was worked out on when the order was fixed (locked).
ALTER TABLE order_incentives ADD COLUMN associate_basis_fc DECIMAL(14,2) NULL;      -- in-range goods FOB after agreed reductions, order currency
ALTER TABLE order_incentives ADD COLUMN associate_basis_inr DECIMAL(14,2) NULL;
ALTER TABLE order_incentives ADD COLUMN associate_counts TINYINT(1) NULL;           -- a counting order for the ladder
ALTER TABLE order_incentives ADD COLUMN associate_due_on DATE NULL;
-- A commission payout's due date, payout run, GST and why it was taken back.
ALTER TABLE incentive_payouts ADD COLUMN due_on DATE NULL;
ALTER TABLE incentive_payouts ADD COLUMN payout_run_on DATE NULL;
ALTER TABLE incentive_payouts ADD COLUMN gst_pct DECIMAL(5,2) NULL;
ALTER TABLE incentive_payouts ADD COLUMN gst_inr DECIMAL(14,2) NULL;
ALTER TABLE incentive_payouts ADD COLUMN takeback_kind ENUM('fraud','breach') NULL;
-- An approved shortfall says what it is: an agreed discount or a settled claim lowers the
-- commission basis; an unpaid amount means the order was not paid in full (no commission).
ALTER TABLE order_payment_shortfalls ADD COLUMN settlement_kind ENUM('agreed_discount','claim_settled','unpaid') NULL;
-- (The P3 price list and its acknowledgement were replaced by D-255 price requests.)

-- ================================================================
-- Owner decision D-245 (4 Nov 2026), phase P4: the team incentive.
-- The incentive roles are an editable list (shares of the active roles add up to 100%).
-- An order's team incentive is a % of its profit after the associate's commission (never
-- below 0) or a fixed amount — the global rule (Pricing settings), a product's own rule, or
-- the MD's amount for this one order, with a reason. The MD ticks who gets it and may set
-- the shares on the order. Nothing locks by itself: the order becomes "ready to lock" when
-- the buyer has fully paid and no claim is open, and the MD locks it (one or all). Every
-- change is kept in the order's incentive history. The old reward table, minimum profit,
-- new-client bonus and incentive cut-off day are gone. Go-live installs fresh (D-241).
-- ================================================================
CREATE TABLE incentive_roles (
  id          BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  role_key    VARCHAR(40) NOT NULL UNIQUE,            -- stable key kept on payouts and people when the label changes
  label       VARCHAR(80) NOT NULL,
  share_pct   DECIMAL(6,2) NOT NULL DEFAULT 0,
  is_active   TINYINT(1) NOT NULL DEFAULT 1,
  sort_order  INT NOT NULL DEFAULT 0,
  updated_by  BIGINT UNSIGNED NULL,
  updated_at  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  FOREIGN KEY (updated_by) REFERENCES users(id)
) ENGINE=InnoDB;
-- The order's own amount: 'global' = the rule from the settings / product; 'pct' = % of the
-- order's profit; 'fixed' = a rupee amount. Set by the MD with a reason.
ALTER TABLE order_incentives ADD COLUMN incentive_mode ENUM('global','pct','fixed') NOT NULL DEFAULT 'global';
ALTER TABLE order_incentives ADD COLUMN incentive_value DECIMAL(14,4) NULL;
ALTER TABLE order_incentives ADD COLUMN incentive_reason VARCHAR(500) NULL;
ALTER TABLE order_incentives ADD COLUMN shares_customised TINYINT(1) NOT NULL DEFAULT 0;
ALTER TABLE order_incentives ADD COLUMN locked_by BIGINT UNSIGNED NULL;
ALTER TABLE order_incentives ADD COLUMN unlock_reason VARCHAR(500) NULL;
ALTER TABLE order_incentives ADD CONSTRAINT fk_order_incentives_locked_by FOREIGN KEY (locked_by) REFERENCES users(id);
-- Who gets it on this order: a tick per role, and the role's share on this order when the MD sets the shares.
CREATE TABLE order_incentive_roles (
  order_id  BIGINT UNSIGNED NOT NULL,
  role_key  VARCHAR(40) NOT NULL,
  gets_it   TINYINT(1) NOT NULL DEFAULT 1,
  share_pct DECIMAL(6,2) NULL,
  PRIMARY KEY (order_id, role_key),
  FOREIGN KEY (order_id) REFERENCES orders(id)
) ENGINE=InnoDB;
-- Every change to an order's incentive: amount, who gets it, shares, lock, unlock.
CREATE TABLE order_incentive_history (
  id           BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  order_id     BIGINT UNSIGNED NOT NULL,
  action       VARCHAR(40) NOT NULL,
  before_value TEXT NULL,
  after_value  TEXT NULL,
  reason       VARCHAR(500) NULL,
  changed_by   BIGINT UNSIGNED NOT NULL,
  changed_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_oih_order (order_id, changed_at),
  FOREIGN KEY (order_id) REFERENCES orders(id),
  FOREIGN KEY (changed_by) REFERENCES users(id)
) ENGINE=InnoDB;
-- A staff payout's payout run date (the run after the order was locked).
ALTER TABLE incentive_payouts ADD COLUMN locked_on DATE NULL;
-- Owner decision 4 Nov 2026 (A6): an associate code or link the buyer gave that could not be applied, and why — shown to staff on the intake review; the buyer never sees an error.
ALTER TABLE client_intake_submissions ADD COLUMN associate_note VARCHAR(500) NULL;
-- Owner decisions 4 Nov 2026, Batch 2 (D-250..D-254).
-- D-251 (A4) / D-252 (A3): an associate document's number / reference (Aadhaar: last 4 digits only, "XXXX XXXX 1234")
-- and the KYC review — accepted or rejected (with the reason), by whom and when.
ALTER TABLE associate_documents ADD COLUMN reviewed_by BIGINT UNSIGNED NULL;
ALTER TABLE associate_documents ADD COLUMN reviewed_at DATETIME NULL;
ALTER TABLE associate_documents ADD COLUMN review_reason VARCHAR(300) NULL;
-- D-253 (A1): the MD's one-use, time-limited associate registration links, and the registrations they bring.
CREATE TABLE associate_registration_links (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  token_hash CHAR(64) NOT NULL,
  note VARCHAR(200) NULL,
  created_by BIGINT UNSIGNED NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  expires_at DATETIME NOT NULL,
  used_at DATETIME NULL,
  cancelled_at DATETIME NULL,
  UNIQUE KEY uq_associate_registration_links_token (token_hash),
  CONSTRAINT fk_associate_registration_links_user FOREIGN KEY (created_by) REFERENCES users(id)
) ENGINE=InnoDB;
CREATE TABLE associate_registrations (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  link_id BIGINT UNSIGNED NOT NULL,
  name VARCHAR(150) NOT NULL,
  email VARCHAR(190) NOT NULL,
  phone VARCHAR(40) NOT NULL,
  country VARCHAR(80) NOT NULL,
  based_in ENUM('india','abroad') NOT NULL,
  city VARCHAR(100) NOT NULL,
  consent_at DATETIME NOT NULL,
  ip_address VARCHAR(45) NULL,
  status ENUM('pending','accepted','rejected') NOT NULL DEFAULT 'pending',
  reject_reason VARCHAR(300) NULL,
  reviewed_by BIGINT UNSIGNED NULL,
  reviewed_at DATETIME NULL,
  associate_id BIGINT UNSIGNED NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_associate_registrations_status (status),
  UNIQUE KEY uq_associate_registrations_link (link_id),
  CONSTRAINT fk_associate_registrations_link FOREIGN KEY (link_id) REFERENCES associate_registration_links(id),
  CONSTRAINT fk_associate_registrations_reviewer FOREIGN KEY (reviewed_by) REFERENCES users(id),
  CONSTRAINT fk_associate_registrations_associate FOREIGN KEY (associate_id) REFERENCES associates(id)
) ENGINE=InnoDB;
ALTER TABLE associates ADD COLUMN city VARCHAR(100) NULL;
-- D-254 (A5): old personal codes keep bringing buyers to their associate; staff may block one (e.g. after a leak).
ALTER TABLE associate_codes ADD COLUMN blocked_at DATETIME NULL;
ALTER TABLE associate_codes ADD COLUMN blocked_reason VARCHAR(300) NULL;
-- The code a buyer registered with ("came via").
ALTER TABLE associate_invitations ADD COLUMN code_used VARCHAR(30) NULL;

-- ================================================================
-- Owner decision D-255 (5 Nov 2026): specifications that change the price, and
-- associate price requests. Each category has specifications (Grade, Thickness,
-- Finish, …) with options that change the cost: a %, a USD amount per m², per
-- running metre or per container, or "priced per CBM" (thick stone). A product
-- follows its category and may hide a specification or an option, change an
-- option's value, or add its own options and specifications. 50 mm and above is
-- priced per CBM from the product's per-CBM supplier price. Associates see a
-- catalogue without prices and ask for a price for one product and specification;
-- the app answers at once (valid N days, N requests a day) or, for anything
-- non-standard, sends it to staff. Go-live installs fresh (D-241): no migration.
-- ================================================================
CREATE TABLE spec_definitions (
  id          BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  category_id BIGINT UNSIGNED NULL,                 -- a category's specification
  product_id  BIGINT UNSIGNED NULL,                 -- or a specification for this product only
  name        VARCHAR(80) NOT NULL,
  kind        ENUM('normal','thickness','quantity') NOT NULL DEFAULT 'normal', -- thickness: decides m² or CBM; quantity: applied last
  applies_to  VARCHAR(120) NULL,                    -- comma list of product forms; NULL = all forms
  sort_order  INT NOT NULL DEFAULT 0,
  is_active   TINYINT(1) NOT NULL DEFAULT 1,
  updated_by  BIGINT UNSIGNED NULL,
  created_at  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  list_key    VARCHAR(100) NULL,                    -- D-357: 'surface_finish' = the option names come from Settings › Lists (dropdown_options); only the Surface finish specification
  KEY idx_spec_definitions_category (category_id),
  KEY idx_spec_definitions_product (product_id),
  CONSTRAINT fk_spec_definitions_category FOREIGN KEY (category_id) REFERENCES product_categories(id),
  CONSTRAINT fk_spec_definitions_product FOREIGN KEY (product_id) REFERENCES catalog_products(id) ON DELETE CASCADE,
  CONSTRAINT fk_spec_definitions_user FOREIGN KEY (updated_by) REFERENCES users(id)
) ENGINE=InnoDB;
CREATE TABLE spec_options (
  id           BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  spec_id      BIGINT UNSIGNED NOT NULL,
  product_id   BIGINT UNSIGNED NULL,                -- set: an option for this product only
  name         VARCHAR(80) NOT NULL,
  is_base      TINYINT(1) NOT NULL DEFAULT 0,
  change_type  ENUM('none','pct','usd_m2','usd_rm','usd_container','usd_piece','usd_kg','usd_set','cbm') NOT NULL DEFAULT 'none',
  value        DECIMAL(12,4) NULL,
  thickness_mm INT NULL,                            -- thickness options: decides m² or CBM and converts per-m² amounts
  sort_order   INT NOT NULL DEFAULT 0,
  is_active    TINYINT(1) NOT NULL DEFAULT 1,
  updated_by   BIGINT UNSIGNED NULL,
  created_at   TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at   TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  dropdown_option_id BIGINT UNSIGNED NULL,          -- D-357: the Settings › Lists row this option is (its name, order and on/off come from there; the price stays here)
  KEY idx_spec_options_spec (spec_id),
  KEY idx_spec_options_dropdown_option (dropdown_option_id),
  CONSTRAINT fk_spec_options_spec FOREIGN KEY (spec_id) REFERENCES spec_definitions(id) ON DELETE CASCADE,
  CONSTRAINT fk_spec_options_product FOREIGN KEY (product_id) REFERENCES catalog_products(id) ON DELETE CASCADE,
  CONSTRAINT fk_spec_options_user FOREIGN KEY (updated_by) REFERENCES users(id)
) ENGINE=InnoDB;
-- A product hides a whole category specification.
CREATE TABLE product_spec_hidden (
  product_id BIGINT UNSIGNED NOT NULL,
  spec_id    BIGINT UNSIGNED NOT NULL,
  PRIMARY KEY (product_id, spec_id),
  CONSTRAINT fk_product_spec_hidden_product FOREIGN KEY (product_id) REFERENCES catalog_products(id) ON DELETE CASCADE,
  CONSTRAINT fk_product_spec_hidden_spec FOREIGN KEY (spec_id) REFERENCES spec_definitions(id) ON DELETE CASCADE
) ENGINE=InnoDB;
-- A product hides a category option, or changes its value (NULL value = follow the category).
CREATE TABLE product_option_overrides (
  product_id BIGINT UNSIGNED NOT NULL,
  option_id  BIGINT UNSIGNED NOT NULL,
  is_hidden  TINYINT(1) NOT NULL DEFAULT 0,
  value      DECIMAL(12,4) NULL,
  PRIMARY KEY (product_id, option_id),
  CONSTRAINT fk_product_option_overrides_product FOREIGN KEY (product_id) REFERENCES catalog_products(id) ON DELETE CASCADE,
  CONSTRAINT fk_product_option_overrides_option FOREIGN KEY (option_id) REFERENCES spec_options(id) ON DELETE CASCADE
) ENGINE=InnoDB;
-- A product's category (NULL = the system category, Natural Stone), the forms it comes in
-- (comma list: block,slab,tile,kerb,step,cobble; NULL = all) and its own CBM switch-over.
ALTER TABLE catalog_products ADD COLUMN category_id BIGINT UNSIGNED NULL;
ALTER TABLE catalog_products ADD CONSTRAINT fk_catalog_products_category FOREIGN KEY (category_id) REFERENCES product_categories(id);
ALTER TABLE catalog_products ADD COLUMN forms VARCHAR(120) NULL;
ALTER TABLE catalog_products ADD COLUMN cbm_from_mm INT NULL;
-- A supplier price per unit (the product's selling unit) or per CBM (thick stone, 50 mm and above),
-- each with its own "used for pricing" row.
ALTER TABLE catalog_product_suppliers ADD COLUMN price_basis ENUM('unit','cbm') NOT NULL DEFAULT 'unit';
ALTER TABLE catalog_product_suppliers ADD COLUMN is_cbm_primary TINYINT(1) NOT NULL DEFAULT 0;
-- What each associate may ask prices for, their own daily limit and validity (NULL = the global setting).
ALTER TABLE associates ADD COLUMN price_request_daily_limit INT NULL;
ALTER TABLE associates ADD COLUMN price_valid_days INT NULL;
CREATE TABLE associate_price_access (
  associate_id BIGINT UNSIGNED NOT NULL,
  category_id  BIGINT UNSIGNED NOT NULL,
  forms        VARCHAR(120) NULL,                   -- comma list of forms; NULL = all forms of the category
  PRIMARY KEY (associate_id, category_id),
  CONSTRAINT fk_associate_price_access_associate FOREIGN KEY (associate_id) REFERENCES associates(id) ON DELETE CASCADE,
  CONSTRAINT fk_associate_price_access_category FOREIGN KEY (category_id) REFERENCES product_categories(id)
) ENGINE=InnoDB;
CREATE TABLE price_requests (
  id            BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  number        VARCHAR(20) NOT NULL,
  associate_id  BIGINT UNSIGNED NOT NULL,
  product_id    BIGINT UNSIGNED NOT NULL,
  selection     TEXT NOT NULL,                      -- JSON {spec id: option id}
  selection_text VARCHAR(500) NOT NULL,             -- the options in words, e.g. "Standard · 30 mm · Leather"
  other_note    VARCHAR(500) NULL,                  -- the associate's note for a non-standard request
  kind          ENUM('auto','manual') NOT NULL,
  status        ENUM('valid','pending','priced','ordered','refused') NOT NULL,
  unit          VARCHAR(20) NULL,                   -- the unit the price is per (the product's unit, or CBM)
  quote         DECIMAL(14,2) NULL,
  lowest        DECIMAL(14,2) NULL,
  figures       TEXT NULL,                          -- JSON: full figures for the order check (never shown to the associate)
  breakdown     TEXT NULL,                          -- JSON: what the associate sees beside the price
  level_name    VARCHAR(60) NULL,
  valid_until   DATE NULL,
  requested_at  DATETIME NOT NULL,
  due_at        DATETIME NULL,                      -- manual requests: priced within 24 hours
  priced_by     BIGINT UNSIGNED NULL,
  priced_at     DATETIME NULL,
  price_note    VARCHAR(500) NULL,
  order_id      BIGINT UNSIGNED NULL,
  UNIQUE KEY uq_price_requests_number (number),
  KEY idx_price_requests_associate (associate_id, requested_at),
  KEY idx_price_requests_status (status),
  CONSTRAINT fk_price_requests_associate FOREIGN KEY (associate_id) REFERENCES associates(id),
  CONSTRAINT fk_price_requests_product FOREIGN KEY (product_id) REFERENCES catalog_products(id),
  CONSTRAINT fk_price_requests_priced_by FOREIGN KEY (priced_by) REFERENCES users(id),
  CONSTRAINT fk_price_requests_order FOREIGN KEY (order_id) REFERENCES orders(id)
) ENGINE=InnoDB;
-- The options chosen on an order line, and the price request it came from.
ALTER TABLE order_products ADD COLUMN spec_selection TEXT NULL;
-- Fresh-eyes review M4 (5 Nov 2026): the options and unit the MD's price approval was given for;
-- the approval holds only while the line keeps them (and its price).
ALTER TABLE order_products ADD COLUMN price_approved_selection TEXT NULL;
ALTER TABLE order_products ADD COLUMN price_request_id BIGINT UNSIGNED NULL;
ALTER TABLE order_products ADD CONSTRAINT fk_order_products_price_request FOREIGN KEY (price_request_id) REFERENCES price_requests(id);

-- Owner decision D-256 (5 Nov 2026): an exact supplier price for a specific combination of
-- specification options (e.g. "30 mm · Leather = ₹4,900 per m²"). When a request matches, that
-- price is the cost for the options it names; the options it leaves as "any" still apply.
ALTER TABLE catalog_product_suppliers MODIFY COLUMN price_basis ENUM('unit','cbm','combo') NOT NULL DEFAULT 'unit';
ALTER TABLE catalog_product_suppliers ADD COLUMN combo_per ENUM('unit','cbm') NULL;      -- combo: per the product's unit, or per CBM (thick stone)
ALTER TABLE catalog_product_suppliers ADD COLUMN combo_in_use TINYINT(1) NOT NULL DEFAULT 0; -- combo: used for pricing
CREATE TABLE catalog_product_supplier_options (
  supplier_id BIGINT UNSIGNED NOT NULL,
  spec_id     BIGINT UNSIGNED NOT NULL,
  option_id   BIGINT UNSIGNED NOT NULL,
  PRIMARY KEY (supplier_id, spec_id),
  KEY idx_cpso_option (option_id),
  CONSTRAINT fk_cpso_supplier FOREIGN KEY (supplier_id) REFERENCES catalog_product_suppliers(id) ON DELETE CASCADE,
  CONSTRAINT fk_cpso_spec FOREIGN KEY (spec_id) REFERENCES spec_definitions(id),
  CONSTRAINT fk_cpso_option FOREIGN KEY (option_id) REFERENCES spec_options(id)
) ENGINE=InnoDB;

-- ================================================================
-- Owner decision D-257 (5 Nov 2026): divisions. One company, several
-- divisions. Export (EXP) is today's business and the only ACTIVE one;
-- Domestic Trade, Merchant Trade and Import & Distribution are listed as
-- "planned" and cannot be used until the owner activates them in
-- Admin > Divisions. Divisions stay invisible to staff until two or more
-- are active. Every existing record belongs to Export (id 1).
-- ================================================================
CREATE TABLE divisions (
  id            BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  code          VARCHAR(10) NOT NULL,                 -- EXP / DOM / MTT / IMP; never changes
  name          VARCHAR(100) NOT NULL,
  status        ENUM('active','planned') NOT NULL DEFAULT 'planned',
  sort_order    INT NOT NULL DEFAULT 0,
  description   VARCHAR(255) NULL,
  activated_at  DATETIME NULL,
  activated_by  BIGINT UNSIGNED NULL,
  created_at    TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_divisions_code (code),
  UNIQUE KEY uq_divisions_name (name),
  CONSTRAINT fk_divisions_activated_by FOREIGN KEY (activated_by) REFERENCES users(id)
) ENGINE=InnoDB;
INSERT INTO divisions (id, code, name, status, sort_order, description) VALUES
  (1, 'EXP', 'Export',                'active',  10, 'Export of goods from India (today''s business).'),
  (2, 'DOM', 'Domestic Trade',        'planned', 20, 'Sale to Indian resellers with GST.'),
  (3, 'MTT', 'Merchant Trade',        'planned', 30, 'Buy abroad, sell abroad (RBI merchanting).'),
  (4, 'IMP', 'Import & Distribution', 'planned', 40, 'Import into India and sell locally.');

-- Which modules each division uses. A module with no row is on.
CREATE TABLE division_modules (
  division_id   BIGINT UNSIGNED NOT NULL,
  module_key    VARCHAR(40) NOT NULL,
  is_enabled    TINYINT(1) NOT NULL DEFAULT 1,
  updated_by    BIGINT UNSIGNED NULL,
  updated_at    TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (division_id, module_key),
  CONSTRAINT fk_division_modules_division FOREIGN KEY (division_id) REFERENCES divisions(id),
  CONSTRAINT fk_division_modules_user FOREIGN KEY (updated_by) REFERENCES users(id)
) ENGINE=InnoDB;

-- A division's own value for a company / pricing / incentive setting. Empty for Export.
CREATE TABLE division_settings (
  division_id   BIGINT UNSIGNED NOT NULL,
  scope         ENUM('company','pricing','incentive') NOT NULL,
  setting_key   VARCHAR(100) NOT NULL,
  setting_value TEXT NULL,
  updated_by    BIGINT UNSIGNED NULL,
  updated_at    TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (division_id, scope, setting_key),
  CONSTRAINT fk_division_settings_division FOREIGN KEY (division_id) REFERENCES divisions(id),
  CONSTRAINT fk_division_settings_user FOREIGN KEY (updated_by) REFERENCES users(id)
) ENGINE=InnoDB;

-- Which divisions a client buys from: one shared client record, no duplicates.
-- A client with no row here belongs to Export.
CREATE TABLE client_divisions (
  client_id     BIGINT UNSIGNED NOT NULL,
  division_id   BIGINT UNSIGNED NOT NULL,
  created_at    TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (client_id, division_id),
  KEY idx_client_divisions_division (division_id),
  CONSTRAINT fk_client_divisions_client FOREIGN KEY (client_id) REFERENCES clients(id) ON DELETE CASCADE,
  CONSTRAINT fk_client_divisions_division FOREIGN KEY (division_id) REFERENCES divisions(id)
) ENGINE=InnoDB;

-- Every order belongs to one division for life (never changed after creation).
ALTER TABLE orders ADD COLUMN division_id BIGINT UNSIGNED NOT NULL DEFAULT 1;
ALTER TABLE orders ADD KEY idx_orders_division (division_id);
ALTER TABLE orders ADD CONSTRAINT fk_orders_division FOREIGN KEY (division_id) REFERENCES divisions(id);
-- The division a staff member works in; empty = company level (sees every division with "See all divisions").
ALTER TABLE users ADD COLUMN division_id BIGINT UNSIGNED NULL DEFAULT 1;
ALTER TABLE users ADD CONSTRAINT fk_users_division FOREIGN KEY (division_id) REFERENCES divisions(id);
-- Empty = a company-level department (Management, Accounts & Finance, Audit, Administration).
ALTER TABLE departments ADD COLUMN division_id BIGINT UNSIGNED NULL;
ALTER TABLE departments ADD CONSTRAINT fk_departments_division FOREIGN KEY (division_id) REFERENCES divisions(id);
ALTER TABLE associates ADD COLUMN division_id BIGINT UNSIGNED NOT NULL DEFAULT 1;
ALTER TABLE associates ADD CONSTRAINT fk_associates_division FOREIGN KEY (division_id) REFERENCES divisions(id);
ALTER TABLE price_requests ADD COLUMN division_id BIGINT UNSIGNED NOT NULL DEFAULT 1;
ALTER TABLE price_requests ADD CONSTRAINT fk_price_requests_division FOREIGN KEY (division_id) REFERENCES divisions(id);
-- A saved report remembers the division it was saved in; empty = the user's own scope.
ALTER TABLE report_definitions ADD COLUMN division_id BIGINT UNSIGNED NULL;
ALTER TABLE report_definitions ADD CONSTRAINT fk_report_definitions_division FOREIGN KEY (division_id) REFERENCES divisions(id);
-- Empty = a company-wide cost, shared out as overhead.
ALTER TABLE ca_expenses ADD COLUMN division_id BIGINT UNSIGNED NULL;
ALTER TABLE ca_expenses ADD CONSTRAINT fk_ca_expenses_division FOREIGN KEY (division_id) REFERENCES divisions(id);


-- Owner decision D-257 Phase 0B (5 Nov 2026): product-neutral groundwork. A product
-- category decides its default unit (and which units it offers), its default HS code,
-- its packing type, the quality documents its orders need, and its T&C clause set.
-- Empty = today's behaviour (any unit, HS 680293, no extra quality documents), so the
-- system category Natural Stone behaves exactly as before.
ALTER TABLE product_categories ADD COLUMN default_unit VARCHAR(20) NULL;
ALTER TABLE product_categories ADD COLUMN allowed_units VARCHAR(255) NULL;
ALTER TABLE product_categories ADD COLUMN default_hs_code VARCHAR(10) NULL;
ALTER TABLE product_categories ADD COLUMN packing_type VARCHAR(80) NULL;
ALTER TABLE product_categories ADD COLUMN quality_documents TEXT NULL;
ALTER TABLE product_categories ADD COLUMN tc_clause_set VARCHAR(40) NULL;

-- Owner decision D-257 Phase 1 (5 Nov 2026): a T&C clause can belong to one or more
-- clause sets (comma list, e.g. 'natural_stone' or 'general_goods,engineering'). It then
-- prints only on orders whose goods lines' categories use one of those sets. Empty =
-- prints on every order, as every clause did before.
ALTER TABLE tc_clauses ADD COLUMN clause_set VARCHAR(120) NULL;

-- One row per quality document a category asks for on an order (e.g. "Mill test
-- certificate 3.1"): its status and, once received, the file.
CREATE TABLE order_quality_documents (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  order_id BIGINT UNSIGNED NOT NULL,
  category_id BIGINT UNSIGNED NOT NULL,
  document_name VARCHAR(120) NOT NULL,
  status ENUM('pending','received','approved') NOT NULL DEFAULT 'pending',
  file_store_id BIGINT UNSIGNED NULL,
  note VARCHAR(255) NULL,
  updated_by BIGINT UNSIGNED NULL,
  updated_at DATETIME NULL,
  UNIQUE KEY uq_oqd_order_doc (order_id, category_id, document_name),
  CONSTRAINT fk_oqd_order FOREIGN KEY (order_id) REFERENCES orders(id),
  CONSTRAINT fk_oqd_category FOREIGN KEY (category_id) REFERENCES product_categories(id),
  CONSTRAINT fk_oqd_file FOREIGN KEY (file_store_id) REFERENCES file_store(id),
  CONSTRAINT fk_oqd_user FOREIGN KEY (updated_by) REFERENCES users(id)
) ENGINE=InnoDB;

-- ================================================================
-- Owner decision D-257 Phase 2 (5 Nov 2026): the Domestic Trade division
-- (DOM) — selling to Indian resellers with GST, in INR. Built now, used
-- only once the owner activates DOM in Admin > Divisions; until then no
-- screen changes for anyone. A DOM order is an ordinary orders row
-- (division DOM, currency INR) plus its own domestic record below, with
-- its own stages: enquiry > quotation > order confirmation > purchase >
-- dispatch > tax invoice > payment > closed. No BL, LUT, FIRC or export
-- benefits. GST rates, the e-way bill threshold and e-invoicing are
-- settings, to be confirmed by the CA.
-- ================================================================
-- Indian states and union territories with their GST state code (the first
-- two digits of a GSTIN) and the short code Zoho Books uses for place of supply.
CREATE TABLE indian_states (
  code        CHAR(2) NOT NULL PRIMARY KEY,
  name        VARCHAR(80) NOT NULL,
  abbr        VARCHAR(3) NOT NULL,
  sort_order  INT NOT NULL DEFAULT 0
) ENGINE=InnoDB;

-- A buyer's GST registration, for domestic sales (empty for an overseas buyer).
ALTER TABLE clients ADD COLUMN gstin VARCHAR(15) NULL;
ALTER TABLE clients ADD COLUMN gst_state_code CHAR(2) NULL;
ALTER TABLE clients ADD COLUMN place_of_supply_state CHAR(2) NULL;

-- GST rate per HSN (the longest matching start of the line's HSN wins) or
-- per product category; the default rate is the DOM setting dom_default_gst_rate.
CREATE TABLE gst_rates (
  id           BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  hsn_prefix   VARCHAR(8) NULL,
  category_id  BIGINT UNSIGNED NULL,
  rate_pct     DECIMAL(5,2) NOT NULL,
  note         VARCHAR(255) NULL,
  is_active    TINYINT(1) NOT NULL DEFAULT 1,
  updated_by   BIGINT UNSIGNED NULL,
  updated_at   TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  KEY idx_gst_rates_hsn (hsn_prefix),
  CONSTRAINT fk_gst_rates_category FOREIGN KEY (category_id) REFERENCES product_categories(id),
  CONSTRAINT fk_gst_rates_user FOREIGN KEY (updated_by) REFERENCES users(id)
) ENGINE=InnoDB;

-- One row per DOM order: its stage, the GST parties, purchase, dispatch,
-- e-way bill and the tax invoice (number fixed once, totals frozen then).
CREATE TABLE domestic_orders (
  order_id           BIGINT UNSIGNED NOT NULL PRIMARY KEY,
  stage              ENUM('enquiry','quotation','order_confirmation','purchase','dispatch','tax_invoice','payment','closed') NOT NULL DEFAULT 'enquiry',
  buyer_gstin        VARCHAR(15) NULL,
  buyer_state_code   CHAR(2) NULL,
  place_of_supply    CHAR(2) NOT NULL,
  seller_state_code  CHAR(2) NOT NULL,
  delivery_address   TEXT NULL,
  payment_terms_days INT NOT NULL DEFAULT 30,
  buyer_po_ref       VARCHAR(80) NULL,
  supplier_name      VARCHAR(255) NULL,
  supplier_po_ref    VARCHAR(80) NULL,
  dispatch_date      DATE NULL,
  transporter_name   VARCHAR(150) NULL,
  transporter_id     VARCHAR(15) NULL,
  vehicle_no         VARCHAR(20) NULL,
  lr_no              VARCHAR(40) NULL,
  distance_km        INT NULL,
  eway_bill_no       VARCHAR(12) NULL,
  eway_bill_date     DATE NULL,
  tax_invoice_no     VARCHAR(16) NULL,
  tax_invoice_date   DATE NULL,
  invoice_sent_on    DATE NULL,
  taxable_total      DECIMAL(14,2) NULL,
  cgst_total         DECIMAL(14,2) NULL,
  sgst_total         DECIMAL(14,2) NULL,
  igst_total         DECIMAL(14,2) NULL,
  round_off          DECIMAL(6,2) NULL,
  invoice_total      DECIMAL(14,2) NULL,
  zoho_invoice_id    VARCHAR(50) NULL,
  closed_at          DATETIME NULL,
  updated_by         BIGINT UNSIGNED NULL,
  updated_at         TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_domestic_orders_invoice (tax_invoice_no),
  CONSTRAINT fk_domestic_orders_order FOREIGN KEY (order_id) REFERENCES orders(id),
  CONSTRAINT fk_domestic_orders_user FOREIGN KEY (updated_by) REFERENCES users(id)
) ENGINE=InnoDB;

-- A DOM order's lines, in INR, each with its HSN and GST rate.
CREATE TABLE domestic_order_lines (
  id            BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  order_id      BIGINT UNSIGNED NOT NULL,
  line_no       INT NOT NULL,
  product_id    BIGINT UNSIGNED NULL,
  description   VARCHAR(500) NOT NULL,
  hsn_code      VARCHAR(10) NOT NULL,
  quantity      DECIMAL(14,3) NOT NULL,
  unit          VARCHAR(20) NOT NULL,
  rate_inr      DECIMAL(14,2) NOT NULL,
  gst_rate_pct  DECIMAL(5,2) NOT NULL,
  is_active     TINYINT(1) NOT NULL DEFAULT 1,
  created_by    BIGINT UNSIGNED NULL,
  created_at    TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_dol_order (order_id),
  CONSTRAINT fk_dol_order FOREIGN KEY (order_id) REFERENCES orders(id),
  CONSTRAINT fk_dol_user FOREIGN KEY (created_by) REFERENCES users(id)
) ENGINE=InnoDB;

-- Money received against a DOM tax invoice. The description is built by the
-- app from the facts (rule D-212) and the bank reference is required.
CREATE TABLE domestic_payments (
  id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  order_id        BIGINT UNSIGNED NOT NULL,
  received_on     DATE NOT NULL,
  amount_inr      DECIMAL(14,2) NOT NULL,
  bank_reference  VARCHAR(60) NOT NULL,
  description     VARCHAR(500) NOT NULL,
  note            VARCHAR(255) NULL,
  zoho_payment_id VARCHAR(50) NULL,            -- the Books customer payment, applied to the GST tax invoice (D-257 Zoho)
  recorded_by     BIGINT UNSIGNED NULL,
  created_at      TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_dp_order (order_id),
  CONSTRAINT fk_dp_order FOREIGN KEY (order_id) REFERENCES orders(id),
  CONSTRAINT fk_dp_user FOREIGN KEY (recorded_by) REFERENCES users(id)
) ENGINE=InnoDB;

-- The documents of a DOM order: DQT quotation, DOC order confirmation,
-- GTI GST tax invoice, DCH delivery challan. The PDF is in file_store.
CREATE TABLE domestic_documents (
  id             BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  order_id       BIGINT UNSIGNED NOT NULL,
  doc_code       ENUM('DQT','DOC','GTI','DCH') NOT NULL,
  reference      VARCHAR(30) NOT NULL,
  file_store_id  BIGINT UNSIGNED NOT NULL,
  generated_by   BIGINT UNSIGNED NULL,
  generated_at   TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_dd_order (order_id, doc_code),
  CONSTRAINT fk_dd_order FOREIGN KEY (order_id) REFERENCES orders(id),
  CONSTRAINT fk_dd_file FOREIGN KEY (file_store_id) REFERENCES file_store(id),
  CONSTRAINT fk_dd_user FOREIGN KEY (generated_by) REFERENCES users(id)
) ENGINE=InnoDB;

-- Number series of the DOM documents, per financial year (a GST tax invoice
-- number is unique in its year and at most 16 characters: DOM/26-27/0001).
CREATE TABLE domestic_counters (
  series   VARCHAR(10) NOT NULL,
  fy       CHAR(7) NOT NULL,
  last_no  INT NOT NULL DEFAULT 0,
  PRIMARY KEY (series, fy)
) ENGINE=InnoDB;

-- ================================================================
-- Owner decision D-257 Phase 3 (5 Nov 2026): the Import & Distribution
-- division (IMP) — import goods into India in a foreign currency, clear
-- them through customs, hold them in stock and sell them locally to Indian
-- resellers with GST. Built now, used only once the owner activates IMP in
-- Admin > Divisions; until then no screen changes for anyone.
--
--   import PO (foreign currency) > shipped (BL) > cleared (bill of entry,
--   duty) > received into stock > closed
--
-- NexaCrest is the LC applicant here (the reverse of Export). Landed cost
-- per item = purchase x exchange rate + freight + insurance + basic customs
-- duty + social welfare surcharge + CHA + port + other charges, spread by
-- value; IGST paid on import is input credit, so it is not a cost. The local
-- sale reuses the Domestic Trade order (GST tax invoice, challan, e-way bill,
-- payments) under IMP's own numbers. Duty rates are editable starting values,
-- to be confirmed by the CA and the customs agent.
-- ================================================================
-- Customs duty per HSN (the longest matching start of the HSN wins); without
-- a match the IMP settings imp_default_bcd_pct / _sws_pct / _igst_pct apply.
CREATE TABLE import_duty_rates (
  id           BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  hsn_prefix   VARCHAR(8) NOT NULL,
  bcd_pct      DECIMAL(5,2) NOT NULL,
  sws_pct      DECIMAL(5,2) NOT NULL DEFAULT 10.00,
  igst_pct     DECIMAL(5,2) NOT NULL,
  note         VARCHAR(255) NULL,
  is_active    TINYINT(1) NOT NULL DEFAULT 1,
  updated_by   BIGINT UNSIGNED NULL,
  updated_at   TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  KEY idx_import_duty_hsn (hsn_prefix),
  CONSTRAINT fk_import_duty_user FOREIGN KEY (updated_by) REFERENCES users(id)
) ENGINE=InnoDB;

-- One import: the PO to the foreign supplier, the LC (NexaCrest as
-- applicant), the inbound shipment, the bill of entry and its duty, the
-- charges in INR, and the frozen landed cost once cleared.
CREATE TABLE import_shipments (
  id                BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  division_id       BIGINT UNSIGNED NOT NULL,
  reference         VARCHAR(30) NOT NULL,
  stage             ENUM('ordered','shipped','cleared','received','closed') NOT NULL DEFAULT 'ordered',
  supplier_name     VARCHAR(255) NOT NULL,
  supplier_country  VARCHAR(80) NOT NULL,
  supplier_address  TEXT NULL,
  currency_code     CHAR(3) NOT NULL,
  incoterm          VARCHAR(10) NULL,
  po_date           DATE NOT NULL,
  payment_terms     VARCHAR(255) NULL,
  ipo_generated_at  DATETIME NULL,
  lc_no             VARCHAR(40) NULL,
  lc_bank           VARCHAR(150) NULL,
  lc_amount_fc      DECIMAL(14,2) NULL,
  lc_expiry         DATE NULL,
  lc_margin_inr     DECIMAL(14,2) NULL,
  bl_no             VARCHAR(40) NULL,
  bl_date           DATE NULL,
  vessel            VARCHAR(100) NULL,
  port_of_loading   VARCHAR(100) NULL,
  port_code         VARCHAR(6) NULL,
  cha_name          VARCHAR(150) NULL,
  boe_no            VARCHAR(20) NULL,
  boe_date          DATE NULL,
  customs_fx_rate   DECIMAL(12,4) NULL,
  clearance_date    DATE NULL,
  freight_inr       DECIMAL(14,2) NOT NULL DEFAULT 0,
  insurance_inr     DECIMAL(14,2) NOT NULL DEFAULT 0,
  cha_inr           DECIMAL(14,2) NOT NULL DEFAULT 0,
  port_inr          DECIMAL(14,2) NOT NULL DEFAULT 0,
  other_inr         DECIMAL(14,2) NOT NULL DEFAULT 0,
  value_total_inr   DECIMAL(14,2) NULL,
  assessable_total  DECIMAL(14,2) NULL,
  bcd_total         DECIMAL(14,2) NULL,
  sws_total         DECIMAL(14,2) NULL,
  igst_total        DECIMAL(14,2) NULL,
  landed_total      DECIMAL(14,2) NULL,
  igst_credit_on    DATE NULL,
  received_on       DATE NULL,
  zoho_bill_id      VARCHAR(50) NULL,
  zoho_duty_bill_id VARCHAR(50) NULL,
  duty_paid_on      DATE NULL,                 -- customs duty + IGST paid (ICEGATE e-payment)
  duty_bank_reference VARCHAR(60) NULL,        -- the challan / bank reference of that payment (D-212)
  duty_zoho_payment_id VARCHAR(50) NULL,       -- the Books vendor payment on the customs duty bill
  zoho_igst_journal_id VARCHAR(50) NULL,       -- the Books journal taking the import IGST as input credit
  zoho_clearance_bill_id VARCHAR(50) NULL,     -- the Books bill for the clearance charges (freight, insurance, CHA, port, other), from the CHA
  created_by        BIGINT UNSIGNED NULL,
  updated_by        BIGINT UNSIGNED NULL,
  created_at        TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at        TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_import_shipments_ref (reference),
  KEY idx_import_shipments_division (division_id, stage),
  CONSTRAINT fk_import_shipments_division FOREIGN KEY (division_id) REFERENCES divisions(id),
  CONSTRAINT fk_import_shipments_created FOREIGN KEY (created_by) REFERENCES users(id),
  CONSTRAINT fk_import_shipments_updated FOREIGN KEY (updated_by) REFERENCES users(id)
) ENGINE=InnoDB;

-- The items of an import, priced in the supplier's currency. Duty and the
-- landed cost are worked out and frozen when the shipment is cleared.
CREATE TABLE import_shipment_lines (
  id               BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  shipment_id      BIGINT UNSIGNED NOT NULL,
  line_no          INT NOT NULL,
  product_id       BIGINT UNSIGNED NOT NULL,
  description      VARCHAR(500) NOT NULL,
  hsn_code         VARCHAR(10) NOT NULL,
  quantity         DECIMAL(14,3) NOT NULL,
  unit             VARCHAR(20) NOT NULL,
  unit_price_fc    DECIMAL(14,2) NOT NULL,
  bcd_pct          DECIMAL(5,2) NOT NULL,
  sws_pct          DECIMAL(5,2) NOT NULL,
  igst_pct         DECIMAL(5,2) NOT NULL,
  value_inr        DECIMAL(14,2) NULL,
  assessable_inr   DECIMAL(14,2) NULL,
  bcd_inr          DECIMAL(14,2) NULL,
  sws_inr          DECIMAL(14,2) NULL,
  igst_inr         DECIMAL(14,2) NULL,
  landed_inr       DECIMAL(14,2) NULL,
  landed_unit_inr  DECIMAL(14,4) NULL,
  is_active        TINYINT(1) NOT NULL DEFAULT 1,
  created_by       BIGINT UNSIGNED NULL,
  created_at       TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_isl_shipment (shipment_id),
  CONSTRAINT fk_isl_shipment FOREIGN KEY (shipment_id) REFERENCES import_shipments(id),
  CONSTRAINT fk_isl_product FOREIGN KEY (product_id) REFERENCES products(id),
  CONSTRAINT fk_isl_user FOREIGN KEY (created_by) REFERENCES users(id)
) ENGINE=InnoDB;

-- Money paid abroad to the supplier (advance, balance, LC retirement). The
-- description is built by the app from the facts (rule D-212) and the
-- SWIFT / UTR reference is required.
CREATE TABLE import_payments (
  id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  shipment_id     BIGINT UNSIGNED NOT NULL,
  paid_on         DATE NOT NULL,
  kind            ENUM('advance','balance','lc') NOT NULL,
  amount_fc       DECIMAL(14,2) NOT NULL,
  fx_rate         DECIMAL(12,4) NOT NULL,
  amount_inr      DECIMAL(14,2) NOT NULL,
  bank_reference  VARCHAR(60) NOT NULL,
  description     VARCHAR(500) NOT NULL,
  note            VARCHAR(255) NULL,
  zoho_payment_id VARCHAR(50) NULL,            -- the Books vendor payment, applied to the supplier's bill (D-257 Zoho)
  recorded_by     BIGINT UNSIGNED NULL,
  created_at      TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_ip_shipment (shipment_id),
  CONSTRAINT fk_ip_shipment FOREIGN KEY (shipment_id) REFERENCES import_shipments(id),
  CONSTRAINT fk_ip_user FOREIGN KEY (recorded_by) REFERENCES users(id)
) ENGINE=InnoDB;

-- Stock on hand per division and product, valued at weighted average cost
-- (landed cost). It never goes below zero: an issue locks the row first.
CREATE TABLE stock_balances (
  division_id  BIGINT UNSIGNED NOT NULL,
  product_id   BIGINT UNSIGNED NOT NULL,
  qty_on_hand  DECIMAL(14,3) NOT NULL DEFAULT 0,
  value_inr    DECIMAL(16,2) NOT NULL DEFAULT 0,
  updated_at   TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (division_id, product_id),
  CONSTRAINT fk_stock_balances_division FOREIGN KEY (division_id) REFERENCES divisions(id),
  CONSTRAINT fk_stock_balances_product FOREIGN KEY (product_id) REFERENCES products(id)
) ENGINE=InnoDB;

-- Every movement into or out of stock: a receipt from an import, an issue
-- to a local sale.
CREATE TABLE stock_movements (
  id             BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  division_id    BIGINT UNSIGNED NOT NULL,
  product_id     BIGINT UNSIGNED NOT NULL,
  moved_on       DATE NOT NULL,
  kind           ENUM('receipt','issue') NOT NULL,
  quantity       DECIMAL(14,3) NOT NULL,
  value_inr      DECIMAL(16,2) NOT NULL,
  shipment_id    BIGINT UNSIGNED NULL,
  order_id       BIGINT UNSIGNED NULL,
  note           VARCHAR(255) NULL,
  created_by     BIGINT UNSIGNED NULL,
  created_at     TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_stock_movements_product (division_id, product_id, moved_on),
  CONSTRAINT fk_stock_movements_division FOREIGN KEY (division_id) REFERENCES divisions(id),
  CONSTRAINT fk_stock_movements_product FOREIGN KEY (product_id) REFERENCES products(id),
  CONSTRAINT fk_stock_movements_shipment FOREIGN KEY (shipment_id) REFERENCES import_shipments(id),
  CONSTRAINT fk_stock_movements_order FOREIGN KEY (order_id) REFERENCES orders(id),
  CONSTRAINT fk_stock_movements_user FOREIGN KEY (created_by) REFERENCES users(id)
) ENGINE=InnoDB;

-- ================================================================
-- Owner decision D-257 Phase 4 (5 Nov 2026): the Merchant Trade division
-- (MTT) — RBI "merchanting trade": NexaCrest buys goods from a supplier
-- abroad and sells them to a buyer abroad; the goods go straight from the
-- one to the other and never enter India. Built now, used only once the
-- owner activates MTT in Admin > Divisions; until then no screen changes.
--
--   contracted > shipped (BL) > settled (both legs paid) > closed (bank
--   documents complete)
--
-- One deal has two foreign-currency legs: the buy leg (paid to the
-- supplier) and the sell leg (received from the buyer), each in its own
-- currency. The margin is tracked in INR and USD at the rates actually
-- realised. RBI checks (whole deal within 9 months, outlay within 4
-- months, no advance above the limit unless backed by an LC/BG, the bank's
-- document checklist) are settings, TO BE CONFIRMED WITH THE AD BANK / CA.
-- ================================================================
CREATE TABLE merchant_deals (
  id                 BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  division_id        BIGINT UNSIGNED NOT NULL,
  reference          VARCHAR(30) NOT NULL,
  po_no              VARCHAR(30) NOT NULL,
  sale_invoice_no    VARCHAR(30) NULL,
  stage              ENUM('contracted','shipped','settled','closed') NOT NULL DEFAULT 'contracted',
  deal_date          DATE NOT NULL,
  supplier_name      VARCHAR(255) NOT NULL,
  supplier_country   VARCHAR(80) NOT NULL,
  supplier_address   TEXT NULL,
  purchase_currency  CHAR(3) NOT NULL,
  purchase_incoterm  VARCHAR(10) NULL,
  buyer_name         VARCHAR(255) NOT NULL,
  buyer_country      VARCHAR(80) NOT NULL,
  buyer_address      TEXT NULL,
  sale_currency      CHAR(3) NOT NULL,
  sale_incoterm      VARCHAR(10) NULL,
  origin_country     VARCHAR(80) NOT NULL,
  port_of_loading    VARCHAR(100) NULL,
  port_of_discharge  VARCHAR(100) NULL,
  advance_backing    ENUM('none','lc','bg') NOT NULL DEFAULT 'none',
  backing_ref        VARCHAR(60) NULL,
  bl_no              VARCHAR(40) NULL,
  bl_date            DATE NULL,
  vessel             VARCHAR(100) NULL,
  switch_bl          TINYINT(1) NOT NULL DEFAULT 0,
  switch_bl_no       VARCHAR(40) NULL,
  switch_bl_ref      VARCHAR(255) NULL,
  po_generated_at    DATETIME NULL,
  invoice_generated_at DATETIME NULL,
  invoice_date       DATE NULL,
  closed_on          DATE NULL,
  zoho_invoice_id    VARCHAR(50) NULL,
  zoho_bill_id       VARCHAR(50) NULL,
  created_by         BIGINT UNSIGNED NULL,
  updated_by         BIGINT UNSIGNED NULL,
  created_at         TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at         TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_merchant_deals_ref (reference),
  KEY idx_merchant_deals_division (division_id, stage),
  CONSTRAINT fk_merchant_deals_division FOREIGN KEY (division_id) REFERENCES divisions(id),
  CONSTRAINT fk_merchant_deals_created FOREIGN KEY (created_by) REFERENCES users(id),
  CONSTRAINT fk_merchant_deals_updated FOREIGN KEY (updated_by) REFERENCES users(id)
) ENGINE=InnoDB;

-- The goods of a deal: what NexaCrest pays the supplier per unit (buy, in
-- the purchase currency) and charges the buyer per unit (sell, in the sale
-- currency).
CREATE TABLE merchant_deal_lines (
  id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  deal_id         BIGINT UNSIGNED NOT NULL,
  line_no         INT NOT NULL,
  description     VARCHAR(500) NOT NULL,
  hsn_code        VARCHAR(10) NOT NULL,
  quantity        DECIMAL(14,3) NOT NULL,
  unit            VARCHAR(20) NOT NULL,
  buy_price_fc    DECIMAL(14,2) NOT NULL,
  sell_price_fc   DECIMAL(14,2) NOT NULL,
  is_active       TINYINT(1) NOT NULL DEFAULT 1,
  created_by      BIGINT UNSIGNED NULL,
  created_at      TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_mdl_deal (deal_id, is_active),
  CONSTRAINT fk_mdl_deal FOREIGN KEY (deal_id) REFERENCES merchant_deals(id),
  CONSTRAINT fk_mdl_user FOREIGN KEY (created_by) REFERENCES users(id)
) ENGINE=InnoDB;

-- Money on the two legs: 'buy' = paid to the supplier abroad, 'sell' =
-- received from the buyer abroad. The description is built by the app from
-- the facts (rule D-212) and the SWIFT / UTR reference is required.
CREATE TABLE merchant_payments (
  id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  deal_id         BIGINT UNSIGNED NOT NULL,
  leg             ENUM('buy','sell') NOT NULL,
  moved_on        DATE NOT NULL,
  amount_fc       DECIMAL(14,2) NOT NULL,
  fx_rate         DECIMAL(12,4) NOT NULL,
  amount_inr      DECIMAL(14,2) NOT NULL,
  bank_reference  VARCHAR(60) NOT NULL,
  description     VARCHAR(500) NOT NULL,
  note            VARCHAR(255) NULL,
  zoho_payment_id VARCHAR(50) NULL,            -- buy leg: Books vendor payment on the supplier's bill; sell leg: customer payment on the sale invoice (D-257 Zoho)
  recorded_by     BIGINT UNSIGNED NULL,
  created_at      TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_mp_deal (deal_id, leg, moved_on),
  KEY idx_mp_bank_ref (bank_reference),
  CONSTRAINT fk_mp_deal FOREIGN KEY (deal_id) REFERENCES merchant_deals(id),
  CONSTRAINT fk_mp_user FOREIGN KEY (recorded_by) REFERENCES users(id)
) ENGINE=InnoDB;

-- The AD bank's document checklist of a deal: which documents are with the
-- bank and when (the list itself is the MTT setting mtt_bank_documents).
CREATE TABLE merchant_deal_documents (
  deal_id      BIGINT UNSIGNED NOT NULL,
  doc_key      VARCHAR(80) NOT NULL,
  received_on  DATE NOT NULL,
  recorded_by  BIGINT UNSIGNED NULL,
  created_at   TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (deal_id, doc_key),
  CONSTRAINT fk_mdd_deal FOREIGN KEY (deal_id) REFERENCES merchant_deals(id),
  CONSTRAINT fk_mdd_user FOREIGN KEY (recorded_by) REFERENCES users(id)
) ENGINE=InnoDB;

-- The RBI-check reminders already sent (once per deal, check and level), so
-- the daily alert job never repeats one.
CREATE TABLE merchant_alerts_sent (
  deal_id    BIGINT UNSIGNED NOT NULL,
  check_key  VARCHAR(20) NOT NULL,
  level      VARCHAR(20) NOT NULL,
  sent_at    TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (deal_id, check_key, level),
  CONSTRAINT fk_mas_deal FOREIGN KEY (deal_id) REFERENCES merchant_deals(id)
) ENGINE=InnoDB;

-- D-257 Phase 5 (performance): the division profit report reads company and
-- division costs by division and date; ca_expenses already has its date index.
CREATE INDEX idx_ca_expenses_division_date ON ca_expenses (division_id, expense_date);

-- ---------------------------------------------------------------------------
-- D-259 (owner approval 6 Nov 2026, mockups mock12): team incentive eligibility
-- and caps. A person's own switch (users.incentive_eligible; NULL = follow the
-- designation) overrides their designation's default. Caps per incentive role:
-- the most one person gets per order and per calendar month (empty = no cap).
-- What is not paid (not eligible / above a cap) is kept by the company and
-- recorded per person line at lock (incentive_kept) and in total on the order.
-- Applies only to orders whose incentive is not locked yet.
-- ---------------------------------------------------------------------------
ALTER TABLE users ADD COLUMN incentive_eligible TINYINT(1) NULL;
ALTER TABLE department_designations ADD COLUMN incentive_eligible TINYINT(1) NOT NULL DEFAULT 1;
ALTER TABLE incentive_roles
  ADD COLUMN cap_per_order_inr DECIMAL(14,2) NULL,
  ADD COLUMN cap_per_month_inr DECIMAL(14,2) NULL;
ALTER TABLE order_incentives
  ADD COLUMN team_by_share_inr       DECIMAL(14,2) NULL,
  ADD COLUMN kept_not_eligible_inr   DECIMAL(14,2) NULL,
  ADD COLUMN kept_capped_inr         DECIMAL(14,2) NULL;
CREATE TABLE incentive_kept (
  id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  order_id        BIGINT UNSIGNED NOT NULL,
  user_id         BIGINT UNSIGNED NOT NULL,
  role            VARCHAR(40) NOT NULL,              -- incentive_roles.role_key
  by_share_inr    DECIMAL(14,2) NOT NULL,            -- the person's share before eligibility / caps
  paid_inr        DECIMAL(14,2) NOT NULL,            -- what the payout carries
  kept_inr        DECIMAL(14,2) NOT NULL,            -- kept by the company
  kept_reason     ENUM('not_eligible','cap_order','cap_month') NOT NULL,
  kept_note       VARCHAR(255) NULL,
  incentive_month CHAR(7) NOT NULL,
  locked_on       DATE NOT NULL,
  created_at      TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (order_id) REFERENCES orders(id),
  FOREIGN KEY (user_id) REFERENCES users(id),
  INDEX idx_incentive_kept_order (order_id),
  INDEX idx_incentive_kept_month (incentive_month)
) ENGINE=InnoDB;

-- ---------------------------------------------------------------------------
-- D-261 (owner approval 6 Nov 2026, mockups mock13): associate portal access
-- levels. Each associate is on Starter, Quoting, Full or Custom. What each
-- level shows is the MD's matrix (associate_access_level_settings); a Custom
-- associate has their own ticks (associate_access_features). An associate
-- added in the app starts on Starter; the column default stays 'full' so the
-- associates that already existed keep today's portal. Every change is logged.
-- ---------------------------------------------------------------------------
ALTER TABLE associates
  ADD COLUMN access_level ENUM('starter','quoting','full','custom') NOT NULL DEFAULT 'full',
  ADD COLUMN upgrade_dismissed_at_count INT UNSIGNED NULL;
CREATE TABLE associate_access_level_settings (
  level        ENUM('starter','quoting','full') NOT NULL,
  feature_key  VARCHAR(40) NOT NULL,
  allowed      TINYINT(1) NOT NULL DEFAULT 0,
  PRIMARY KEY (level, feature_key)
) ENGINE=InnoDB;
CREATE TABLE associate_access_features (
  associate_id BIGINT UNSIGNED NOT NULL,
  feature_key  VARCHAR(40) NOT NULL,
  allowed      TINYINT(1) NOT NULL DEFAULT 0,
  PRIMARY KEY (associate_id, feature_key),
  FOREIGN KEY (associate_id) REFERENCES associates(id)
) ENGINE=InnoDB;
CREATE TABLE associate_access_log (
  id           BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  associate_id BIGINT UNSIGNED NULL,                 -- NULL: a change to the level settings (all associates on a level)
  changed_by   BIGINT UNSIGNED NULL,
  old_value    TEXT NULL,
  new_value    TEXT NULL,
  reason       VARCHAR(500) NOT NULL,
  created_at   TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (associate_id) REFERENCES associates(id),
  FOREIGN KEY (changed_by) REFERENCES users(id),
  INDEX idx_associate_access_log_assoc (associate_id, created_at)
) ENGINE=InnoDB;

-- ---------------------------------------------------------------------------
-- Owner decision D-262 (6 Nov 2026, double-confirmed): an order is self-contained.
-- When its PI is first approved the order keeps its own copy of everything that
-- printed or decided it — T&C clause texts and sets, the tolerance and validity days,
-- the company details (bank, LUT, RCMC, IEC, address, director), the category profile,
-- the payment preset's name and "requires MD approval" flag, and the USD rate for
-- USD-per-unit commission/incentive on a non-USD order. A later edit to any of those
-- masters never changes an existing order. Before the PI is approved an order reads the
-- live values, as before. The MD can refresh the company details on one order (with a
-- reason, logged) for a real bank change.
-- ---------------------------------------------------------------------------
ALTER TABLE orders
  ADD COLUMN frozen_at DATETIME NULL,
  ADD COLUMN frozen_snapshot_json JSON NULL,
  ADD COLUMN quantity_tolerance_pct DECIMAL(5,2) NULL,
  ADD COLUMN payment_terms_requires_md_approval TINYINT(1) NULL,
  ADD COLUMN pricing_fx_rate_at_pi DECIMAL(12,4) NULL;
-- The product's Zoho item when the line was frozen (the CI's Zoho invoice never changes with the catalogue).
ALTER TABLE order_products ADD COLUMN zoho_item_id VARCHAR(64) NULL;
-- A fixed code for the checklist rows the app acts on (renaming a task type never switches its gate off).
ALTER TABLE compliance_task_types ADD COLUMN task_key VARCHAR(40) NULL, ADD UNIQUE KEY uq_compliance_task_key (task_key);
-- The vendor's name, GSTIN and PAN when the bill was recorded (Zoho bills of past orders never change with the master).
ALTER TABLE order_vendor_bills
  ADD COLUMN vendor_name_snapshot VARCHAR(255) NULL,
  ADD COLUMN vendor_gstin_snapshot VARCHAR(20) NULL,
  ADD COLUMN vendor_pan_snapshot VARCHAR(20) NULL;
-- The associate's GSTIN at lock (gst_pct is set at lock too) — a payout's GST never follows a later master edit.
ALTER TABLE incentive_payouts ADD COLUMN associate_gstin VARCHAR(20) NULL;
-- Merchant trade: the RBI settings and USD rate a deal was made under; the company details its documents print.
ALTER TABLE merchant_deals
  ADD COLUMN rbi_settings_json JSON NULL,
  ADD COLUMN company_snapshot_json JSON NULL;
-- Domestic Trade / Import: the company details frozen when the tax invoice / import PO is fixed.
ALTER TABLE domestic_orders ADD COLUMN company_snapshot_json JSON NULL;
ALTER TABLE import_shipments ADD COLUMN company_snapshot_json JSON NULL;
-- Owner decision D-264 (7 Nov 2026): an associate's commission is fixed automatically when the buyer
-- has paid in full — in rupees at the rate of all the buyer's payments — and never changes afterwards
-- (an MD correction before payment is kept apart with its reason). The payout records what it cost to pay.
ALTER TABLE order_incentives
  ADD COLUMN associate_fixed_at DATETIME NULL,
  ADD COLUMN associate_fixed_rate DECIMAL(14,6) NULL,
  ADD COLUMN associate_override_fc DECIMAL(14,2) NULL,
  ADD COLUMN associate_override_reason VARCHAR(500) NULL;
ALTER TABLE incentive_payouts
  ADD COLUMN fixed_rate DECIMAL(14,6) NULL,
  ADD COLUMN fixed_on DATE NULL,
  ADD COLUMN bank_debited_inr DECIMAL(14,2) NULL,
  ADD COLUMN bank_charges_inr DECIMAL(14,2) NULL,
  ADD COLUMN payout_difference_inr DECIMAL(14,2) NULL;
-- D-264 (owner, 7 Nov 2026: "yes add the payout difference to zoho"): the payout difference goes to Zoho Books as one
-- journal per payout (Associate payout costs against the bank) — its journal id and what was sent.
ALTER TABLE incentive_payouts
  ADD COLUMN zoho_cost_journal_id VARCHAR(40) NULL,
  ADD COLUMN zoho_cost_hash CHAR(64) NULL;

-- ================================================================
-- Owner decision D-266 (7 Nov 2026): who sees which SOP chapter.
-- A chapter file with no sop_chapters row is "New": only MD/Admin
-- (manage_company_settings) and an effective Super Admin see it until it
-- is ticked for a role or a person, or switched on. is_enabled = 0 hides it
-- from everyone else. The library switch is company setting sop_library_enabled.
-- ================================================================
CREATE TABLE sop_chapters (
  slug        VARCHAR(80) NOT NULL PRIMARY KEY,   -- docs/SOP/<slug>.md
  is_enabled  TINYINT(1) NOT NULL DEFAULT 1,      -- "on for everyone"
  updated_by  BIGINT UNSIGNED NULL,
  updated_at  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  FOREIGN KEY (updated_by) REFERENCES users(id)
) ENGINE=InnoDB;
CREATE TABLE sop_role_chapters (
  role_id  BIGINT UNSIGNED NOT NULL,
  slug     VARCHAR(80) NOT NULL,
  PRIMARY KEY (role_id, slug),
  FOREIGN KEY (role_id) REFERENCES roles(id)
) ENGINE=InnoDB;
CREATE TABLE sop_user_chapters (
  user_id   BIGINT UNSIGNED NOT NULL,
  slug      VARCHAR(80) NOT NULL,
  added_by  BIGINT UNSIGNED NULL,
  added_at  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (user_id, slug),
  FOREIGN KEY (user_id) REFERENCES users(id),
  FOREIGN KEY (added_by) REFERENCES users(id)
) ENGINE=InnoDB;

-- ---------------------------------------------------------------------------
-- D-267 (pending owner double confirmation): every image a stored render
-- context (documents.render_context_json) used to embed inline — company seal,
-- signatory seal, signature, logo, watermark — is kept here ONCE, exactly as it
-- was embedded (the same data URI string), keyed by its SHA-256. The context
-- holds only {"__image_ref":"sha256:…"}; re-rendering checks the hash and
-- refuses a missing or altered image. Insert-only: rows are never changed or
-- removed (10-year record keeping) — the triggers below refuse it.
-- ---------------------------------------------------------------------------
CREATE TABLE document_image_blobs (
  sha256      CHAR(64)     NOT NULL PRIMARY KEY,
  mime_type   VARCHAR(100) NOT NULL,
  byte_length INT UNSIGNED NOT NULL,
  data_uri    LONGTEXT     CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  created_at  TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

DELIMITER $$

CREATE TRIGGER trg_document_image_blobs_bu BEFORE UPDATE ON document_image_blobs
FOR EACH ROW
BEGIN
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Document images are kept for record: they cannot be changed.';
END$$

CREATE TRIGGER trg_document_image_blobs_bd BEFORE DELETE ON document_image_blobs
FOR EACH ROW
BEGIN
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Document images are kept for record: they cannot be deleted.';
END$$

DELIMITER ;

-- ---------------------------------------------------------------------------
-- D-270 (owner decision 11 Nov 2026, point 25 — double-confirmed): an order line
-- may be priced in any unit of its category (Natural Stone: CBM, SQM, SQFT, PCS,
-- TON, RMT). For the price check its price is converted to the product's
-- reference unit (per CBM from 50 mm) with the piece size Length × Width ×
-- Thickness in cm: PCS needs all three, RMT width and thickness, m² / sq ft the
-- thickness (or the Thickness option); m² ↔ sq ft = 10.7639. Used only for the
-- check and the totals row — the Dimensions text still prints on the documents.
-- Ton uses the weight per CBM (tonnes): set on the category (Natural Stone 2.7),
-- a product may override it. Units that cannot be converted (Set, Lot …) go to
-- the MD as "no price".
-- D-271/D-272 (points 13 and 24): a duplicated line is placed right below the line it
-- was copied from and remembers it ("copy of line N").
-- ---------------------------------------------------------------------------
ALTER TABLE order_products ADD COLUMN piece_length_cm DECIMAL(7,2) NULL;
ALTER TABLE order_products ADD COLUMN piece_width_cm DECIMAL(7,2) NULL;
ALTER TABLE order_products ADD COLUMN piece_thickness_cm DECIMAL(7,2) NULL;
ALTER TABLE order_products ADD COLUMN copied_from_id BIGINT UNSIGNED NULL;
ALTER TABLE order_products ADD CONSTRAINT fk_order_products_copied_from FOREIGN KEY (copied_from_id) REFERENCES order_products(id) ON DELETE SET NULL;
ALTER TABLE product_categories ADD COLUMN weight_t_per_cbm DECIMAL(6,3) NULL;
ALTER TABLE catalog_products ADD COLUMN weight_t_per_cbm DECIMAL(6,3) NULL;
-- D-402 (21 Nov 2026): marine insurance on CIF orders — the category's premium rate (incl. breakage) and cover wording.
ALTER TABLE product_categories ADD COLUMN insurance_rate_pct DECIMAL(7,4) NULL, ADD COLUMN insurance_cover_wording VARCHAR(80) NULL;
-- D-405 (22 Nov 2026): what a CIF order's insurance was worked out from (FOB | freight | categories).
ALTER TABLE orders ADD COLUMN insurance_basis VARCHAR(255) NULL;
-- D-410 (24 Nov 2026): the associate's own choice of what the client's price includes, and the % fixed on an order at its PI.
ALTER TABLE associates ADD COLUMN price_rule_override VARCHAR(10) NULL, ADD COLUMN price_rule_fixed_pct DECIMAL(5,2) NULL;
ALTER TABLE orders ADD COLUMN associate_included_pct DECIMAL(5,2) NULL;
-- D-410 point 8 (24 Nov 2026): the Commission Payment Advice (one per bank transfer to an associate).
CREATE TABLE associate_payment_advices (
  id               BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  associate_id     BIGINT UNSIGNED NOT NULL,
  advice_no        VARCHAR(40) NOT NULL,
  fy_yy            CHAR(2) NOT NULL,
  seq              INT UNSIGNED NOT NULL,
  revision         INT UNSIGNED NOT NULL DEFAULT 0,
  supersedes_id    BIGINT UNSIGNED NULL,
  superseded_at    DATETIME NULL,
  revision_reason  VARCHAR(300) NULL,
  paid_on          DATE NOT NULL,
  paid_reference   VARCHAR(100) NULL,
  currency_code    CHAR(3) NOT NULL DEFAULT 'INR',
  total_paid       DECIMAL(14,2) NOT NULL DEFAULT 0,
  context_json     MEDIUMTEXT NOT NULL,
  created_by       BIGINT UNSIGNED NULL,
  created_at       TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_cpa_number (associate_id, fy_yy, seq, revision),
  KEY idx_cpa_associate (associate_id, paid_on),
  CONSTRAINT fk_cpa_associate FOREIGN KEY (associate_id) REFERENCES associates(id),
  CONSTRAINT fk_cpa_supersedes FOREIGN KEY (supersedes_id) REFERENCES associate_payment_advices(id),
  CONSTRAINT fk_cpa_created_by FOREIGN KEY (created_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
ALTER TABLE incentive_payouts ADD COLUMN payment_advice_id BIGINT UNSIGNED NULL;
-- Owner decisions 11 Nov 2026, points 6 and 7 (D-290): KYC. The ID document's
-- type (Passport / National ID card / Residence permit / Driving licence) is
-- kept with the document; ID proof and Address proof are separate required
-- items. An associate accepted before this change has until
-- address_proof_due_on (60 days) before payouts are held for a missing
-- address proof.
-- ---------------------------------------------------------------------------
ALTER TABLE associate_documents ADD COLUMN id_doc_type VARCHAR(30) NULL;
ALTER TABLE associates ADD COLUMN address_proof_due_on DATE NULL;

-- ---------------------------------------------------------------------------
-- Owner decisions 11 Nov 2026, points 8, 9 and 16 (D-291): an associate's
-- commission rule — the standard ladder (default), their own ladder (a copy
-- of the standard ladder, edited; it overrides it) or a fixed level. Set by
-- the MD (manage_pricing) with a reason; applies to new orders only (an order
-- keeps the level fixed on it at its Proforma Invoice).
-- ---------------------------------------------------------------------------
ALTER TABLE associates MODIFY COLUMN commission_mode ENUM('fixed','ladder','own_ladder') NOT NULL DEFAULT 'ladder';
ALTER TABLE associates
  ADD COLUMN commission_rule_changed_at DATETIME NULL,
  ADD COLUMN commission_rule_changed_by BIGINT UNSIGNED NULL,
  ADD COLUMN commission_rule_reason VARCHAR(300) NULL,
  ADD CONSTRAINT fk_associates_commission_rule_by FOREIGN KEY (commission_rule_changed_by) REFERENCES users(id);
CREATE TABLE associate_ladder_steps (
  id           BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  associate_id BIGINT UNSIGNED NOT NULL,
  from_order   INT NOT NULL,
  to_order     INT NULL,                              -- NULL = the open-ended last step
  level_id     BIGINT UNSIGNED NOT NULL,
  updated_by   BIGINT UNSIGNED NULL,
  updated_at   TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_associate_ladder_from (associate_id, from_order),
  CONSTRAINT fk_associate_ladder_associate FOREIGN KEY (associate_id) REFERENCES associates(id),
  CONSTRAINT fk_associate_ladder_level FOREIGN KEY (level_id) REFERENCES commission_levels(id),
  CONSTRAINT fk_associate_ladder_user FOREIGN KEY (updated_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ---------------------------------------------------------------------------
-- Owner decisions 11 Nov 2026, points 10 and 18 (D-293): new bank details are
-- used only after the associate CONFIRMS them in the portal (last 4 digits +
-- a 6-digit code sent to the registered e-mail, within 7 days, else
-- cancelled) and ONE staff member other than the person who entered them
-- VERIFIES them (at least 2 of: bank proof / phone call on the registered
-- number / test payment with its reference). 'awaiting_confirmation' comes
-- before 'pending' (= confirmed, waiting for staff).
-- ---------------------------------------------------------------------------
ALTER TABLE associate_bank_accounts MODIFY COLUMN status ENUM('awaiting_confirmation','pending','verified','rejected','superseded','cancelled') NOT NULL DEFAULT 'pending';
ALTER TABLE associate_bank_accounts
  ADD COLUMN confirm_by            DATETIME NULL,
  ADD COLUMN confirm_code_hash     CHAR(64) NULL,
  ADD COLUMN confirm_code_expires  DATETIME NULL,
  ADD COLUMN confirm_code_attempts INT NOT NULL DEFAULT 0,
  ADD COLUMN confirmed_at          DATETIME NULL,
  ADD COLUMN reminded_at           DATETIME NULL,
  ADD COLUMN cancelled_at          DATETIME NULL,
  ADD COLUMN cancelled_how         VARCHAR(20) NULL,  -- not_me / expired / replaced
  ADD COLUMN check_bank_proof      TINYINT(1) NOT NULL DEFAULT 0,
  ADD COLUMN check_phone           TINYINT(1) NOT NULL DEFAULT 0,
  ADD COLUMN check_test_payment    TINYINT(1) NOT NULL DEFAULT 0,
  ADD COLUMN test_payment_ref      VARCHAR(60) NULL,
  ADD COLUMN verify_note           VARCHAR(300) NULL,
  ADD COLUMN self_verify_reason    VARCHAR(300) NULL;

-- D-294: the same rules for a supplier's or logistics partner's bank details.
-- A change waits here; the supplier record keeps the account in use until the
-- change is confirmed (link e-mailed to the registered e-mail), verified and
-- its waiting days are over — then it is copied onto the supplier.
CREATE TABLE vendor_bank_changes (
  id                    BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  vendor_kind           ENUM('supplier','logistics_partner') NOT NULL,
  vendor_id             BIGINT UNSIGNED NOT NULL,
  status                ENUM('awaiting_confirmation','pending','verified','applied','rejected','cancelled') NOT NULL DEFAULT 'awaiting_confirmation',
  bank_account_name     VARCHAR(255) NULL,
  bank_name             VARCHAR(150) NULL,
  bank_branch           VARCHAR(150) NULL,
  bank_account_number   TEXT NULL,                     -- encrypted; NULL = keeps the number on file
  account_last4         VARCHAR(4) NULL,
  bank_ifsc             VARCHAR(20) NULL,
  bank_account_type     VARCHAR(30) NULL,
  bank_upi_id           VARCHAR(100) NULL,
  entered_source        ENUM('staff','vendor') NOT NULL,
  entered_by            BIGINT UNSIGNED NULL,
  entered_at            TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  sent_to_email         VARCHAR(190) NULL,
  confirm_token_hash    CHAR(64) NULL,
  confirm_by            DATETIME NULL,
  confirmed_at          DATETIME NULL,
  reminded_at           DATETIME NULL,
  cancelled_at          DATETIME NULL,
  cancelled_how         VARCHAR(20) NULL,              -- not_me / expired / replaced
  first_checked_by      BIGINT UNSIGNED NULL,
  first_checked_at      DATETIME NULL,
  check_bank_proof      TINYINT(1) NOT NULL DEFAULT 0,
  check_phone           TINYINT(1) NOT NULL DEFAULT 0,
  check_test_payment    TINYINT(1) NOT NULL DEFAULT 0,
  test_payment_ref      VARCHAR(60) NULL,
  verify_note           VARCHAR(300) NULL,
  self_verify_reason    VARCHAR(300) NULL,
  verified_by           BIGINT UNSIGNED NULL,
  verified_at           DATETIME NULL,
  usable_from           DATE NULL,
  applied_at            DATETIME NULL,
  rejected_reason       VARCHAR(300) NULL,
  KEY idx_vendor_bank_changes_vendor (vendor_kind, vendor_id, status),
  KEY idx_vendor_bank_changes_token (confirm_token_hash),
  CONSTRAINT fk_vendor_bank_changes_entered FOREIGN KEY (entered_by) REFERENCES users(id),
  CONSTRAINT fk_vendor_bank_changes_first FOREIGN KEY (first_checked_by) REFERENCES users(id),
  CONSTRAINT fk_vendor_bank_changes_verified FOREIGN KEY (verified_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ---------------------------------------------------------------------------
-- Owner decision D-280 (11 Nov 2026, point 3): Admin › E-mail settings — one
-- switch per e-mail kind and audience (Staff / Associate / Buyer / Supplier).
-- MUST kinds (login codes, set-password invites, forgot-password links, the
-- bank-details-changed alert, the backup-code alert, the quotation
-- verification code) are always sent and have no row here.
-- ---------------------------------------------------------------------------
CREATE TABLE email_settings (
  email_kind  VARCHAR(60) NOT NULL,
  audience    ENUM('staff','associate','buyer','supplier') NOT NULL,
  is_enabled  TINYINT(1) NOT NULL DEFAULT 1,
  updated_by  BIGINT UNSIGNED NULL,
  updated_at  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (email_kind, audience),
  CONSTRAINT fk_email_settings_user FOREIGN KEY (updated_by) REFERENCES users(id)
) ENGINE=InnoDB;

-- Owner decision D-281 (11 Nov 2026): company-level compliance alerts (LUT, RCMC,
-- agreements, TDS, merchant-trade RBI limits, ECGC policy, monthly eBRC) are
-- e-mailed to a named responsible person plus a backup; empty = the department's
-- manager, then the Managing Director.
CREATE TABLE compliance_alert_owners (
  item_key             VARCHAR(40) NOT NULL PRIMARY KEY,
  responsible_user_id  BIGINT UNSIGNED NULL,
  backup_user_id       BIGINT UNSIGNED NULL,
  updated_by           BIGINT UNSIGNED NULL,
  updated_at           TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  CONSTRAINT fk_cao_responsible FOREIGN KEY (responsible_user_id) REFERENCES users(id),
  CONSTRAINT fk_cao_backup FOREIGN KEY (backup_user_id) REFERENCES users(id),
  CONSTRAINT fk_cao_updated_by FOREIGN KEY (updated_by) REFERENCES users(id)
) ENGINE=InnoDB;

-- ---------------------------------------------------------------------------
-- D-300 to D-306 (owner decisions 11 Nov 2026, points 12, 4 (exchange rate), 11,
-- 15, 14, 19 and 20 — double-confirmed): products and pricing.
-- D-300 (point 12): one supplier-price row holds every thickness — 20/30/40 mm
-- per m² and 50 mm+ per CBM (price_basis 'grid'). Only the prices staff TYPED are
-- stored (catalog_supplier_thickness_prices; thickness_mm 0 = 50 mm and above,
-- per CBM); the others are CALCULATED from the category's price rules each time
-- (30 mm = 20 mm + 35 %, 40 mm = 20 mm + 70 %, 50 mm+ per CBM = 20 mm per m² × K).
-- "Price includes packing and loading" (ticked by default) and CHA + transport per
-- container (₹, per supplier price; the product has a default) — turned into a
-- per-unit cost from what one container holds (category: 8 CBM, max 27 t; a
-- product may override), with the weight limit from weight_t_per_cbm.
-- Every change to a supplier price is kept in catalog_supplier_price_history.
-- D-301 (point 4): the USD→INR market rate is fetched daily (fx_rates); the
-- pricing rate = market × (1 − cushion %). A daily change over 2 % waits for the MD.
-- D-302/D-303 (points 11 and 15): the supplier of a product price is a record of
-- the Suppliers directory (supplier_id); a supplier added quickly from a price
-- screen is marked "Details pending".
-- ---------------------------------------------------------------------------
ALTER TABLE product_categories ADD COLUMN thick_k_factor DECIMAL(8,3) NULL;
ALTER TABLE product_categories ADD COLUMN container_cbm DECIMAL(6,2) NULL;
ALTER TABLE product_categories ADD COLUMN container_max_t DECIMAL(6,2) NULL;
ALTER TABLE catalog_products ADD COLUMN thick_k_factor DECIMAL(8,3) NULL;
ALTER TABLE catalog_products ADD COLUMN container_cbm DECIMAL(6,2) NULL;
ALTER TABLE catalog_products ADD COLUMN container_max_t DECIMAL(6,2) NULL;
ALTER TABLE catalog_products ADD COLUMN cha_transport_per_container DECIMAL(12,2) NULL;
ALTER TABLE catalog_product_suppliers MODIFY COLUMN price_basis ENUM('unit','cbm','combo','grid') NOT NULL DEFAULT 'unit';
ALTER TABLE catalog_product_suppliers ADD COLUMN supplier_id BIGINT UNSIGNED NULL;
ALTER TABLE catalog_product_suppliers ADD CONSTRAINT fk_catalog_product_suppliers_supplier FOREIGN KEY (supplier_id) REFERENCES suppliers(id) ON DELETE SET NULL;
ALTER TABLE catalog_product_suppliers ADD COLUMN includes_packing_loading TINYINT(1) NOT NULL DEFAULT 1;
ALTER TABLE catalog_product_suppliers ADD COLUMN cha_transport_per_container DECIMAL(12,2) NULL;
ALTER TABLE suppliers ADD COLUMN details_pending TINYINT(1) NOT NULL DEFAULT 0;

CREATE TABLE catalog_supplier_thickness_prices (
  id                  BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  product_supplier_id BIGINT UNSIGNED NOT NULL,
  thickness_mm        INT NOT NULL,              -- 0 = 50 mm and above (per CBM); otherwise per m²
  price_inr           DECIMAL(14,2) NOT NULL,    -- a TYPED price, or (D-335) one CALCULATED when the user ticked it (see how / calc_from_mm below)
  updated_by          BIGINT UNSIGNED NULL,
  updated_at          TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_supplier_thickness (product_supplier_id, thickness_mm),
  CONSTRAINT fk_supplier_thickness_row FOREIGN KEY (product_supplier_id) REFERENCES catalog_product_suppliers(id) ON DELETE CASCADE,
  CONSTRAINT fk_supplier_thickness_user FOREIGN KEY (updated_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE catalog_supplier_price_history (
  id                  BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  product_supplier_id BIGINT UNSIGNED NOT NULL,
  what                VARCHAR(80) NOT NULL,      -- e.g. "30 mm per m²", "CHA + transport per container"
  old_value           VARCHAR(80) NULL,
  new_value           VARCHAR(80) NULL,
  changed_by          BIGINT UNSIGNED NULL,
  changed_at          TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_supplier_price_history (product_supplier_id, changed_at),
  CONSTRAINT fk_supplier_price_history_row FOREIGN KEY (product_supplier_id) REFERENCES catalog_product_suppliers(id) ON DELETE CASCADE,
  CONSTRAINT fk_supplier_price_history_user FOREIGN KEY (changed_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE fx_rates (
  id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  rate_date       DATE NOT NULL,
  market_rate     DECIMAL(12,4) NULL,            -- ₹ per USD; NULL when the fetch failed
  source          VARCHAR(60) NULL,              -- "Frankfurter (European Central Bank)" / "open.er-api.com"
  status          ENUM('in_use','waiting_md','rejected','failed') NOT NULL,
  change_pct      DECIMAL(7,3) NULL,             -- against the rate in use before
  note            VARCHAR(255) NULL,
  fetched_at      DATETIME NOT NULL,
  decided_by      BIGINT UNSIGNED NULL,
  decided_at      DATETIME NULL,
  decision_reason VARCHAR(255) NULL,
  UNIQUE KEY uq_fx_rates_date (rate_date),
  CONSTRAINT fk_fx_rates_decided_by FOREIGN KEY (decided_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ================================================================
-- Owner decision D-310 (point 27, 11 Nov 2026): a payment that came in short
-- waits for a manager with "Approve short payment" — filed when the person
-- clearing it is refused; shown on the Approvals page until the leg is cleared
-- short or the rest is received. One row per payment leg (milestone_id 0 = the
-- advance, freight or balance leg itself).
CREATE TABLE IF NOT EXISTS short_payment_requests (
  id            BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  order_id      BIGINT UNSIGNED NOT NULL,
  leg           VARCHAR(20) NOT NULL,
  milestone_id  BIGINT UNSIGNED NOT NULL DEFAULT 0,
  owed_amount   DECIMAL(14,2) NOT NULL,
  currency_code VARCHAR(3) NULL,
  requested_by  BIGINT UNSIGNED NOT NULL,
  requested_at  DATETIME NOT NULL,
  UNIQUE KEY uq_short_payment_requests_leg (order_id, leg, milestone_id),
  CONSTRAINT fk_short_payment_requests_order FOREIGN KEY (order_id) REFERENCES orders(id),
  CONSTRAINT fk_short_payment_requests_user FOREIGN KEY (requested_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Owner decision D-312 (point 4 B, 11 Nov 2026): the ticks given on Admin ›
-- Setup checklist (pricing confirmed by the MD, commission levels, TDS and
-- benefit deadlines confirmed with the CA, this year's holidays added).
CREATE TABLE IF NOT EXISTS setup_checklist_ticks (
  item_key   VARCHAR(60) NOT NULL PRIMARY KEY,
  ticked_by  BIGINT UNSIGNED NULL,
  ticked_at  DATETIME NOT NULL,
  note       VARCHAR(300) NULL,
  CONSTRAINT fk_setup_checklist_ticks_user FOREIGN KEY (ticked_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ================================================================
-- Owner decision D-335 (12 Nov 2026; migration 2026-11-12b): a price the user TYPED
-- always wins; each supplier price for every thickness has a BASE the user chose
-- (base_thickness_mm: 0 = 50 mm and above per CBM; NULL = the category's base
-- thickness); the price rules are only a calculator — a thickness the user ticks
-- while adding a price is stored as CALCULATED (how, calc_from_mm) and can be
-- typed over; nothing is recalculated in the background. auto_fill = 1 keeps the
-- old on-the-fly completion of missing thicknesses for rows saved before D-335;
-- the app sets it to 0 the first time a price is added with the new form.
ALTER TABLE catalog_supplier_thickness_prices ADD COLUMN how ENUM('typed','calculated') NOT NULL DEFAULT 'typed';
ALTER TABLE catalog_supplier_thickness_prices ADD COLUMN calc_from_mm INT NULL;   -- CALCULATED: worked out from this thickness's price (0 = 50 mm and above)
ALTER TABLE catalog_supplier_thickness_prices ADD COLUMN quoted_on DATE NULL;     -- TYPED: the date the supplier quoted it
ALTER TABLE catalog_product_suppliers ADD COLUMN base_thickness_mm INT NULL;      -- grid: the BASE price for orders (0 = 50 mm and above per CBM; NULL = category base)
ALTER TABLE catalog_product_suppliers ADD COLUMN auto_fill TINYINT(1) NOT NULL DEFAULT 1;

-- ================================================================
-- Owner decision D-336 (12 Nov 2026, owner confirmed twice; migration 2026-11-12c):
-- an order line can say "As per annexure" (as_per_annexure = 1: no Length / Width /
-- Thickness; the documents print "Dimensions: As per Annexure A/B" and
-- "<qty> (as per Annexure A/B)"). Annexure B (as shipped) is a second annexure with
-- the same content as Annexure A (`which` = 'B' on order_annexure_products /
-- order_annexure_terms; one Additional Terms block per annexure). It is printed only
-- with the Commercial Invoice and Packing List: orders.ci_annexure chooses A, B or
-- NONE (NULL = Annexure B when included and filled in, else Annexure A when included
-- and filled in, else none). The Quotation, Buyer PO, PI and OC keep Annexure A.
ALTER TABLE order_products ADD COLUMN as_per_annexure TINYINT(1) NOT NULL DEFAULT 0;
ALTER TABLE order_annexure_products ADD COLUMN `which` CHAR(1) NOT NULL DEFAULT 'A';
ALTER TABLE order_annexure_terms ADD COLUMN `which` CHAR(1) NOT NULL DEFAULT 'A';
ALTER TABLE order_annexure_terms ADD UNIQUE KEY uq_order_annexure_terms_which (order_id, `which`);
ALTER TABLE order_annexure_terms DROP INDEX order_id;
ALTER TABLE orders ADD COLUMN include_annexure_b TINYINT(1) NOT NULL DEFAULT 0;
ALTER TABLE orders ADD COLUMN annexure_b_mode ENUM('SPEC','TERMS','BOTH') NOT NULL DEFAULT 'SPEC';
ALTER TABLE orders ADD COLUMN ci_annexure ENUM('A','B','NONE') NULL;

-- ================================================================
-- Owner decision D-337 (12 Nov 2026; migration 2026-11-12d): an order keeps its own
-- copy of the buyer's details (R25). Saving a client copies them at once onto its
-- running orders with nothing issued yet (only drafts / documents in review). An
-- order that already has an issued document (approved, sent, or superseded after
-- that) changes only through a request here, approved by a holder of
-- approve_buyer_details_change (Admin › Self-approval rules: buyer_details_change).
-- client_snapshot_hash = the client's details when the request was made; if they
-- change again before the decision the request LAPSES and nothing is applied.
CREATE TABLE IF NOT EXISTS order_buyer_detail_requests (
  id                   BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  order_id             BIGINT UNSIGNED NOT NULL,
  requested_by         BIGINT UNSIGNED NULL,
  reason               VARCHAR(500) NOT NULL,
  changes_json         TEXT NOT NULL,          -- [{field, label, old, new}] at request time
  client_snapshot_hash CHAR(64) NOT NULL,
  status               ENUM('PENDING','APPROVED','REFUSED','LAPSED') NOT NULL DEFAULT 'PENDING',
  decided_by           BIGINT UNSIGNED NULL,
  decided_at           DATETIME NULL,
  decision_note        VARCHAR(500) NULL,
  created_at           TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_order_buyer_detail_requests_status (order_id, status),
  CONSTRAINT fk_order_buyer_detail_requests_order FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE CASCADE,
  CONSTRAINT fk_order_buyer_detail_requests_req FOREIGN KEY (requested_by) REFERENCES users(id) ON DELETE SET NULL,
  CONSTRAINT fk_order_buyer_detail_requests_dec FOREIGN KEY (decided_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
-- Owner decision D-338 (12 Nov 2026; migration 2026-11-12e): a reorder request line
-- can say "As per annexure" too (as_per_annexure = 1: no Dimensions, the quantity is
-- required, never together with "Qty To Be Confirmed"); it is carried onto
-- order_products.as_per_annexure when the request becomes an order.
ALTER TABLE order_reorder_request_products ADD COLUMN as_per_annexure TINYINT(1) NOT NULL DEFAULT 0;

-- ================================================================
-- Owner decision D-339 (12 Nov 2026, owner confirmed twice; migration 2026-11-12g):
-- the detailed product table on the Quotation, PI, OC, CI, Buyer PO and Packing List
-- (# | Material / Colour | Surface / Finish | Dimensions L W H | measure per piece |
-- No. of pcs | measure of all pieces | price per unit | price per piece | total).
-- orders.line_table_layout: 'detailed' for new orders; the migration sets every order
-- that existed before it to 'classic' (its documents print exactly as before).
-- order_products.pieces_count: No. of pieces (with the size given in CBM / SQM / SQFT
-- the quantity is worked out from it; PCS: the quantity is the pieces).
-- order_products.size_note: e.g. "Random sizes, as available" (printed under the line).
ALTER TABLE orders ADD COLUMN line_table_layout ENUM('classic','detailed') NOT NULL DEFAULT 'detailed';
ALTER TABLE order_products ADD COLUMN pieces_count INT UNSIGNED NULL;
ALTER TABLE order_products ADD COLUMN size_note VARCHAR(200) NULL;

-- ================================================================
-- Owner decision D-342 (12 Nov 2026, owner confirmed twice; migration 2026-11-12h):
-- prices and products are fixed by the approved Quotation and change only through a
-- "Products & prices" amendment.
-- orders.prices_fixed_at / prices_fixed_by_document_id / pricing_fx_rate_at_qt: when the
-- first Quotation was approved, which one, and the pricing rate (₹ per USD) fixed then
-- (the PI keeps the same rate in pricing_fx_rate_at_pi).
-- orders.buyer_po_amended_by_amendment_id / _at / _by: the tick "The signed amendment
-- amends the Buyer PO" on the re-issue checklist.
-- order_products.qt_fixed_unit_price: the price the buyer accepted (the approved
-- Quotation, or the activated amendment that changed it).
-- amendments.amendment_type: 'payment_terms' (Section 8) or 'products' (D-342);
-- products_totals_json: old / new totals and the payment effect; activated_at; and
-- supplier_po_revision_needed (quantities changed on an order with a Supplier PO).
-- amendment_product_lines: the old and new figures of every line of a products amendment.
ALTER TABLE orders ADD COLUMN prices_fixed_at DATETIME NULL;
ALTER TABLE orders ADD COLUMN prices_fixed_by_document_id BIGINT UNSIGNED NULL;
ALTER TABLE orders ADD COLUMN pricing_fx_rate_at_qt DECIMAL(12,4) NULL;
ALTER TABLE orders ADD COLUMN buyer_po_amended_by_amendment_id BIGINT UNSIGNED NULL;
ALTER TABLE orders ADD COLUMN buyer_po_amended_at DATETIME NULL;
ALTER TABLE orders ADD COLUMN buyer_po_amended_by BIGINT UNSIGNED NULL;
ALTER TABLE order_products ADD COLUMN qt_fixed_unit_price DECIMAL(14,2) NULL;
-- Owner decision D-374 (14 Nov 2026): the pricing rate (₹ per USD) and the time a line's price was set,
-- recorded until the approved Quotation fixes the prices (orders.pricing_fx_rate_at_qt from then on).
ALTER TABLE order_products ADD COLUMN priced_fx_rate DECIMAL(12,4) NULL;
ALTER TABLE order_products ADD COLUMN priced_at DATETIME NULL;
ALTER TABLE amendments ADD COLUMN amendment_type ENUM('payment_terms','products') NOT NULL DEFAULT 'payment_terms';
ALTER TABLE amendments ADD COLUMN products_totals_json TEXT NULL;
ALTER TABLE amendments ADD COLUMN activated_at DATETIME NULL;
ALTER TABLE amendments ADD COLUMN supplier_po_revision_needed TINYINT(1) NOT NULL DEFAULT 0;
CREATE TABLE amendment_product_lines (
  id                  BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  amendment_id        BIGINT UNSIGNED NOT NULL,
  line_no             INT NOT NULL,
  order_product_id    BIGINT UNSIGNED NULL,
  source_line_id      BIGINT UNSIGNED NULL,
  change_kind         ENUM('none','change','add','remove') NOT NULL,
  description         VARCHAR(500) NOT NULL,
  unit                VARCHAR(20) NULL,
  old_length_cm       DECIMAL(7,2) NULL,
  old_width_cm        DECIMAL(7,2) NULL,
  old_thickness_cm    DECIMAL(7,2) NULL,
  old_pieces          INT UNSIGNED NULL,
  old_quantity        DECIMAL(14,3) NULL,
  old_unit_price      DECIMAL(14,2) NULL,
  old_line_total      DECIMAL(14,2) NULL,
  new_length_cm       DECIMAL(7,2) NULL,
  new_width_cm        DECIMAL(7,2) NULL,
  new_thickness_cm    DECIMAL(7,2) NULL,
  new_pieces          INT UNSIGNED NULL,
  new_quantity        DECIMAL(14,3) NULL,
  new_unit_price      DECIMAL(14,2) NULL,
  new_line_total      DECIMAL(14,2) NULL,
  price_lowered       TINYINT(1) NOT NULL DEFAULT 0,
  created_at          TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_amendment_product_lines_amendment (amendment_id, line_no),
  CONSTRAINT fk_amendment_product_lines_amendment FOREIGN KEY (amendment_id) REFERENCES amendments(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Owner decision D-359 (13 Nov 2026, migration 2026-11-13a): suppliers, products and the
-- configured base price (Push 1). A supplier's offer of a product can be switched off
-- (offer_active; an inactive supplier's offers are never used either). A product holds its
-- own configured base price (₹, per m² at a thickness / per CBM / per unit) which, while
-- configured_base_follows_supplier = 1, follows the supplier price "used for pricing".
-- Pricing values come from three levels: product → category → global (Pricing settings);
-- pricing_follow_global = 1 makes a product skip its category.
ALTER TABLE catalog_product_suppliers ADD COLUMN offer_active TINYINT(1) NOT NULL DEFAULT 1;
ALTER TABLE catalog_products ADD COLUMN configured_base_price_inr DECIMAL(14,2) NULL;
ALTER TABLE catalog_products ADD COLUMN configured_base_unit VARCHAR(20) NULL;          -- 'm2' (a thickness), 'CBM' (50 mm and above) or the product's unit
ALTER TABLE catalog_products ADD COLUMN configured_base_thickness_mm INT NULL;          -- 0 = 50 mm and above per CBM; NULL = a plain price per unit
ALTER TABLE catalog_products ADD COLUMN configured_base_follows_supplier TINYINT(1) NOT NULL DEFAULT 1;
ALTER TABLE catalog_products ADD COLUMN configured_at DATETIME NULL;
ALTER TABLE catalog_products ADD COLUMN configured_by BIGINT UNSIGNED NULL;
ALTER TABLE catalog_products ADD COLUMN pricing_follow_global TINYINT(1) NOT NULL DEFAULT 0;
ALTER TABLE product_categories ADD COLUMN margin_pct DECIMAL(6,2) NULL;                 -- empty = follow the global value
ALTER TABLE product_categories ADD COLUMN other_cost_pct DECIMAL(6,2) NULL;
ALTER TABLE product_categories ADD COLUMN buffer_pct DECIMAL(6,2) NULL;

-- Owner decision D-361 (13 Nov 2026, migration 2026-11-13b): products — the configured base price
-- never changes by itself (a fresh install has no products, so configured_base_follows_supplier
-- is set to 0 by the Configure screen); legacy_no_supplier = 1 marks a product that existed
-- before 13b with no linked supplier (active, quotable, red "No supplier yet" badge until a
-- supplier is linked). The Supplier PO keeps the supplier offer chosen, its quoted price and
-- the reason when staff agreed a different price.
ALTER TABLE catalog_products ADD COLUMN legacy_no_supplier TINYINT(1) NOT NULL DEFAULT 0;
ALTER TABLE order_supplier_po ADD COLUMN supplier_offer_id BIGINT UNSIGNED NULL;        -- catalog_product_suppliers.id chosen on the PO terms form
ALTER TABLE order_supplier_po ADD COLUMN quoted_unit_price_inr DECIMAL(14,2) NULL;      -- that offer's quoted price per unit
ALTER TABLE order_supplier_po ADD COLUMN price_override_reason VARCHAR(500) NULL;      -- why the agreed price differs from the quote

-- Owner decision 13 Nov 2026 (QA ZOH-005, Option A; rule D-212; migration 2026-11-13d): order
-- expenses and order costs carry the bank reference (UTR / transaction ID) — required on the form
-- when the money went out of the company account, optional for the company card or staff — and
-- their Zoho Books description names it. order_expenses.zoho_pushed_hash is what was last sent to
-- Books, so an expense already there is updated when its description changes.
ALTER TABLE order_expenses ADD COLUMN bank_reference VARCHAR(150) NULL;
ALTER TABLE order_expenses ADD COLUMN zoho_pushed_hash CHAR(64) NULL;
ALTER TABLE order_cost_entries ADD COLUMN bank_reference VARCHAR(150) NULL;

-- Owner decision D-378 (15 Nov 2026, migration 2026-11-15a): sales targets. The feature only READS
-- order data; these tables are its own. sales_target_settings: the global choices (period, multiple,
-- build-up, review, alert % and the alert recipients — NULL = the defaults, '' = nobody ticked, which
-- falls back to the MD, otherwise comma-separated user ids). sales_target_company: the company target
-- (monthly costs and profit), the row with the greatest effective_from on or before the period start
-- applies. sales_targets: designation defaults and personal / associate targets per target period.
-- sales_target_credits: the snapshot SalesTargetService::sync() keeps (confirmation, shipment and
-- reversal dates of each order — events keep their dates, so past periods never change).
-- users.joined_on (build-up), orders.lost_category (Mark Lost), orders.sales_credit_user_id (the
-- MD / ED moved an order's target credit).
CREATE TABLE IF NOT EXISTS sales_target_settings (
  setting_key   VARCHAR(60) NOT NULL PRIMARY KEY,
  setting_value TEXT NULL,
  updated_by    BIGINT UNSIGNED NULL,
  updated_at    TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS sales_target_company (
  id             BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  effective_from DATE NOT NULL,
  costs_monthly  DECIMAL(14,2) NULL,
  profit_monthly DECIMAL(14,2) NULL,
  reason         VARCHAR(500) NOT NULL,
  created_by     BIGINT UNSIGNED NULL,
  created_at     TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_sales_target_company_from (effective_from)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS sales_targets (
  id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  scope           ENUM('designation','user','associate') NOT NULL,
  ref_id          BIGINT UNSIGNED NOT NULL,
  containers      DECIMAL(6,1) NULL,
  new_buyers      INT UNSIGNED NULL,
  quotations      INT UNSIGNED NULL,
  multiple        DECIMAL(4,1) NULL,
  buildup_enabled TINYINT(1) NULL,
  reason          VARCHAR(500) NULL,
  reviewed_at     DATETIME NULL,
  updated_by      BIGINT UNSIGNED NULL,
  updated_at      TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_sales_target (scope, ref_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS sales_target_credits (
  order_id             BIGINT UNSIGNED NOT NULL PRIMARY KEY,
  client_id            BIGINT UNSIGNED NOT NULL,
  confirmed_on         DATE NOT NULL,
  how                  ENUM('advance','lc','po_pi') NOT NULL,
  containers_confirmed INT NOT NULL,
  shipped_on           DATE NULL,
  containers_shipped   INT NULL,
  reversed_on          DATE NULL,
  reversed_why         VARCHAR(20) NULL,
  is_new_buyer         TINYINT(1) NOT NULL DEFAULT 0,
  created_at           TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at           TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  KEY idx_sales_target_credits_client (client_id, confirmed_on)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
ALTER TABLE users ADD COLUMN joined_on DATE NULL;
ALTER TABLE orders ADD COLUMN lost_category VARCHAR(30) NULL;
ALTER TABLE orders ADD COLUMN sales_credit_user_id BIGINT UNSIGNED NULL;

-- Owner decision D-379 (15 Nov 2026; migration 2026-11-15b): report access per role — the level each
-- role has per report (Off / Own / Department / All; no row = Off) and one person's extra report access.
CREATE TABLE IF NOT EXISTS role_report_access (
  role_id    BIGINT UNSIGNED NOT NULL,
  report_key VARCHAR(40) NOT NULL,
  level      ENUM('off','own','department','all') NOT NULL DEFAULT 'off',
  updated_by BIGINT UNSIGNED NULL,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (role_id, report_key),
  CONSTRAINT fk_role_report_access_role FOREIGN KEY (role_id) REFERENCES roles(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS user_report_extras (
  user_id    BIGINT UNSIGNED NOT NULL,
  report_key VARCHAR(40) NOT NULL,
  level      ENUM('own','department','all') NOT NULL,
  reason     VARCHAR(500) NOT NULL,
  created_by BIGINT UNSIGNED NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (user_id, report_key),
  CONSTRAINT fk_user_report_extras_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Owner decisions D-382 … D-385 (18 Nov 2026; migration 2026-11-18a): forms of stone and their units,
-- the specification list that sets an order line's HS code, which finishes each form offers, and a
-- product's "Sold as" ticks. product_forms.spec_group is one of ProductSpecs::FORMS (block, slab,
-- tile, kerb, step, cobble), so spec_definitions.applies_to keeps working: a product's forms are the
-- groups of its ticked specifications' forms. units: comma list of LineUnits::canonical units.
-- surface_finish_forms: no rows for a form = every finish. hs_specifications.hs_code: an active code
-- of the HS Code Master, 6 or 8 digits.
CREATE TABLE IF NOT EXISTS product_forms (
  id             BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  code           VARCHAR(40) NOT NULL,
  name           VARCHAR(80) NOT NULL,
  units          VARCHAR(100) NOT NULL,
  default_unit   VARCHAR(10) NOT NULL,
  spec_group     VARCHAR(20) NOT NULL,
  default_finish VARCHAR(80) NULL,
  sort_order     INT NOT NULL DEFAULT 0,
  is_active      TINYINT(1) NOT NULL DEFAULT 1,
  updated_by     BIGINT UNSIGNED NULL,
  created_at     TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at     TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_product_forms_code (code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS hs_specifications (
  id           BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name         VARCHAR(120) NOT NULL,
  form_id      BIGINT UNSIGNED NOT NULL,
  usual_finish VARCHAR(80) NULL,
  hs_code      VARCHAR(20) NOT NULL,       -- 6 or 8 digits, no dots (checked in the app); same length as every other hs_code column
  when_to_use  VARCHAR(255) NULL,
  sort_order   INT NOT NULL DEFAULT 0,
  is_active    TINYINT(1) NOT NULL DEFAULT 1,
  updated_by   BIGINT UNSIGNED NULL,
  created_at   TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at   TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  KEY idx_hs_specifications_form (form_id),
  CONSTRAINT fk_hs_specifications_form FOREIGN KEY (form_id) REFERENCES product_forms(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS product_hs_specifications (
  product_id BIGINT UNSIGNED NOT NULL,
  hs_spec_id BIGINT UNSIGNED NOT NULL,
  PRIMARY KEY (product_id, hs_spec_id),
  KEY idx_product_hs_specifications_spec (hs_spec_id),
  CONSTRAINT fk_product_hs_specifications_product FOREIGN KEY (product_id) REFERENCES catalog_products(id) ON DELETE CASCADE,
  CONSTRAINT fk_product_hs_specifications_spec FOREIGN KEY (hs_spec_id) REFERENCES hs_specifications(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS surface_finish_forms (
  dropdown_option_id BIGINT UNSIGNED NOT NULL,
  form_id            BIGINT UNSIGNED NOT NULL,
  PRIMARY KEY (dropdown_option_id, form_id),
  KEY idx_surface_finish_forms_form (form_id),
  CONSTRAINT fk_surface_finish_forms_form FOREIGN KEY (form_id) REFERENCES product_forms(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
-- D-385: an order line's Sold as (its HS code comes from it) and why the MD / ED changed that code.
ALTER TABLE order_products ADD COLUMN hs_spec_id BIGINT UNSIGNED NULL;
ALTER TABLE order_products ADD COLUMN hs_override_reason VARCHAR(500) NULL;

-- Owner decision D-381 (18 Nov 2026; migration 2026-11-18b): CHA + transport per container (factory → port)
-- per supplier — used by its supplier-price rows that have no figure of their own (row → supplier →
-- product default → none), and the port the figure is for.
ALTER TABLE suppliers ADD COLUMN cha_transport_per_container DECIMAL(14,2) NULL;
ALTER TABLE suppliers ADD COLUMN cha_port VARCHAR(100) NULL;
-- D-382 (migration 2026-11-18b): a block price typed per tonne is stored per CBM in the usual fields;
-- what was typed is kept for display ("₹30,000.00 per tonne = ₹87,000.00 per CBM at 2.9 t/CBM").
-- NULL = typed in the stored unit.
ALTER TABLE catalog_product_suppliers ADD COLUMN entered_unit VARCHAR(10) NULL;
ALTER TABLE catalog_product_suppliers ADD COLUMN entered_price DECIMAL(14,2) NULL;

-- Owner decision D-387 (18 Nov 2026; migration 2026-11-18c): Supplier PO Section 3 "Product Form",
-- prefilled from the order lines' form, printed only when filled.
ALTER TABLE order_supplier_po ADD COLUMN product_form VARCHAR(80) NULL;

-- Owner decision D-394 (20 Nov 2026; migration 2026-11-20a): quick-quote prospects. A client created
-- with "Quick quote — the buyer has not sent their details yet" is a prospect: only the company name,
-- e-mail and country of destination are required. is_prospect goes back to 0 once every normally
-- required detail is filled in (it then never expires on its own). prospect_expires_on: the day its
-- quotation order(s) move to "Did not go ahead" and the client to Deactivated unless an order goes
-- ahead (Settings › Quick-quote prospects; nothing is ever deleted). prospect_reminded_on: the day the
-- order's owner was reminded for the current expiry date (once; cleared when the date moves).
-- prospect_expired_on / prospect_expired_reason: set when the daily job closed it automatically
-- ("Quote expired 19 Jan 2027 — no reply in 60 days"); cleared when it is reactivated.
ALTER TABLE clients
  ADD COLUMN is_prospect TINYINT(1) NOT NULL DEFAULT 0,
  ADD COLUMN prospect_expires_on DATE NULL,
  ADD COLUMN prospect_reminded_on DATE NULL,
  ADD COLUMN prospect_expired_on DATE NULL,
  ADD COLUMN prospect_expired_reason VARCHAR(255) NULL;

-- ---------------------------------------------------------------------------
-- Owner decision D-417 (25 Nov 2026): live video KYC. Staff record that they saw
-- the associate on a live video call holding the ID proof and the address proof
-- clearly (date, who, what was seen). An associate who already existed when this
-- was added has until video_kyc_due_on (60 days) before payouts wait for it.
-- ---------------------------------------------------------------------------
ALTER TABLE associates ADD COLUMN video_kyc_at DATETIME NULL, ADD COLUMN video_kyc_by BIGINT UNSIGNED NULL,
  ADD COLUMN video_kyc_note VARCHAR(300) NULL, ADD COLUMN video_kyc_due_on DATE NULL;

-- ---------------------------------------------------------------------------
-- D-431 (owner 25-26 Nov 2026): Brands for divisions — associate side only.
-- A brand is the division name an associate sees (name only, no logo) on the
-- associate login, portal, e-mails and statement, always with the line under
-- it ("a division of NexaCrest International Private Limited"). Buyers see
-- nothing of it. associates.brand_id empty = NexaCrest, exactly as before.
-- Per-brand associate rules (empty = the company setting in Associates ›
-- Settings): associate_brand_settings (minimum order value, same-client days,
-- commission in the client's price, price requests per day, price validity)
-- and associate_brand_ladder_steps (the brand's own ladder).
-- ---------------------------------------------------------------------------
CREATE TABLE associate_brands (
  id          BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  code        VARCHAR(30) NOT NULL,                 -- in the brand's login address: /associate/login/{code}
  name        VARCHAR(80) NOT NULL,
  tagline     VARCHAR(200) NOT NULL,                -- e.g. "a division of NexaCrest International Private Limited"
  products    VARCHAR(200) NULL,                    -- what it covers, e.g. "Natural Stone" (shown to staff)
  website     VARCHAR(190) NULL,
  email       VARCHAR(190) NULL,                    -- shown to the brand's associates
  status      ENUM('active','planned','inactive') NOT NULL DEFAULT 'active',
  created_by  BIGINT UNSIGNED NULL,
  updated_by  BIGINT UNSIGNED NULL,
  created_at  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_associate_brands_code (code),
  UNIQUE KEY uq_associate_brands_name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE associate_brand_settings (
  brand_id      BIGINT UNSIGNED NOT NULL,
  setting_key   VARCHAR(60) NOT NULL,
  setting_value VARCHAR(100) NOT NULL,
  updated_by    BIGINT UNSIGNED NULL,
  updated_at    TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (brand_id, setting_key),
  CONSTRAINT fk_associate_brand_settings_brand FOREIGN KEY (brand_id) REFERENCES associate_brands(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE associate_brand_ladder_steps (
  id          BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  brand_id    BIGINT UNSIGNED NOT NULL,
  from_order  INT NOT NULL,
  to_order    INT NULL,                              -- NULL = the open-ended last step
  level_id    BIGINT UNSIGNED NOT NULL,
  updated_by  BIGINT UNSIGNED NULL,
  updated_at  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_associate_brand_ladder_from (brand_id, from_order),
  CONSTRAINT fk_associate_brand_ladder_brand FOREIGN KEY (brand_id) REFERENCES associate_brands(id),
  CONSTRAINT fk_associate_brand_ladder_level FOREIGN KEY (level_id) REFERENCES commission_levels(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

ALTER TABLE associates ADD COLUMN brand_id BIGINT UNSIGNED NULL;
-- D-442 (2 Dec 2026): the associate's own number of new clients a year (empty = brand / company) and what the daily job last recorded.
ALTER TABLE associates ADD COLUMN new_client_target INT NULL;
ALTER TABLE associates ADD COLUMN top_rate_state VARCHAR(10) NULL, ADD COLUMN top_rate_band_pct DECIMAL(6,2) NULL,
  ADD COLUMN top_rate_checked_on DATE NULL, ADD COLUMN top_rate_reminded_for DATE NULL;
ALTER TABLE associates ADD CONSTRAINT fk_associates_brand FOREIGN KEY (brand_id) REFERENCES associate_brands(id);
-- The brand an applicant joins through: chosen by the MD on the associate registration link.
ALTER TABLE associate_registration_links ADD COLUMN brand_id BIGINT UNSIGNED NULL;
ALTER TABLE associate_registration_links ADD CONSTRAINT fk_associate_registration_links_brand FOREIGN KEY (brand_id) REFERENCES associate_brands(id);

-- D-432 (26 Nov 2026): brand managers — a staff member who looks after one brand (empty = all brands).
ALTER TABLE users ADD COLUMN brand_id BIGINT UNSIGNED NULL;
ALTER TABLE users ADD CONSTRAINT fk_users_brand FOREIGN KEY (brand_id) REFERENCES associate_brands(id);

-- D-435 (26 Nov 2026): brand catalogue — sub-categories, a category's brand (empty = company-wide), product approval.
ALTER TABLE product_categories ADD COLUMN parent_id BIGINT UNSIGNED NULL;
ALTER TABLE product_categories ADD CONSTRAINT fk_product_categories_parent FOREIGN KEY (parent_id) REFERENCES product_categories(id);
ALTER TABLE product_categories ADD COLUMN brand_id BIGINT UNSIGNED NULL;
ALTER TABLE product_categories ADD CONSTRAINT fk_product_categories_brand FOREIGN KEY (brand_id) REFERENCES associate_brands(id);
ALTER TABLE catalog_products ADD COLUMN approval_status ENUM('approved','pending','rejected') NOT NULL DEFAULT 'approved';
ALTER TABLE catalog_products ADD COLUMN approval_reason VARCHAR(300) NULL;
ALTER TABLE catalog_products ADD COLUMN submitted_by BIGINT UNSIGNED NULL;
ALTER TABLE catalog_products ADD COLUMN approved_by BIGINT UNSIGNED NULL;
ALTER TABLE catalog_products ADD COLUMN approved_at DATETIME NULL;

-- ---------------------------------------------------------------- D-441 destination markets (2 Dec 2026)
CREATE TABLE destination_markets (
  code        VARCHAR(20) NOT NULL PRIMARY KEY,           -- premium / standard / gulf / value
  name        VARCHAR(40) NOT NULL,
  sort_order  INT NOT NULL,                               -- positive above Standard, negative below (D-441)
  price_pct   DECIMAL(6,2) NOT NULL DEFAULT 0,            -- added to the Standard quote and lowest prices for this market
  margin_pct  DECIMAL(5,2) NULL,                          -- this market's margin; NULL = the Standard (global) margin
  updated_by  BIGINT UNSIGNED NULL,
  updated_at  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE destination_countries (
  country       VARCHAR(100) NOT NULL PRIMARY KEY,        -- the app's country list name (CountryList)
  iso3          CHAR(3) NULL,                             -- World Bank / ISO code
  wb_group      VARCHAR(20) NULL,                         -- high / upper_middle / lower_middle / low (World Bank FY2027); NULL = none
  start_market  VARCHAR(20) NOT NULL,                     -- the market the D-441 rules gave it
  market        VARCHAR(20) NOT NULL,                     -- today's market (MD / ED may change it, with a reason)
  reason        VARCHAR(255) NOT NULL,
  secure_terms  TINYINT(1) NOT NULL DEFAULT 0,              -- D-443: Value prices only on an LC or balance before shipment
  updated_by    BIGINT UNSIGNED NULL,
  updated_at    TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE destination_market_overrides (
  id          BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  scope       VARCHAR(10) NOT NULL,                       -- category / product (D-441: company → category → product)
  scope_id    BIGINT UNSIGNED NOT NULL,
  market      VARCHAR(20) NOT NULL,
  price_pct   DECIMAL(6,2) NULL,                          -- NULL = the level above
  margin_pct  DECIMAL(5,2) NULL,                          -- NULL = the level above
  updated_by  BIGINT UNSIGNED NULL,
  updated_at  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_destination_market_override (scope, scope_id, market)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
-- D-441 (2 Dec 2026): the destination market used when the line's price was set (recorded like D-374, never read back).
ALTER TABLE order_products ADD COLUMN market_code VARCHAR(20) NULL, ADD COLUMN market_price_pct DECIMAL(6,2) NULL, ADD COLUMN market_margin_pct DECIMAL(5,2) NULL,
  ADD COLUMN market_choice VARCHAR(20) NULL; -- market_choice: chosen on the quotation or switched at approval (used); market_code/_pct: recorded only
-- D-441: the Bill of Lading destination check (a warning only).
ALTER TABLE order_shipping ADD COLUMN bl_discharge_country VARCHAR(100) NULL, ADD COLUMN bl_discharge_port VARCHAR(150) NULL,
  ADD COLUMN bl_consignee_country VARCHAR(100) NULL, ADD COLUMN destination_kept_by BIGINT UNSIGNED NULL,
  ADD COLUMN destination_kept_at DATETIME NULL, ADD COLUMN destination_note VARCHAR(300) NULL;
-- D-441 point 7(b) (2 Dec 2026): the purchase price limit recorded at the award (hidden from Procurement).
ALTER TABLE purchase_requirements ADD COLUMN price_limit_inr DECIMAL(14,2) NULL, ADD COLUMN above_price_limit TINYINT(1) NOT NULL DEFAULT 0;

-- ---------------------------------------------------------------- Scheduled jobs check (owner 2 Dec 2026)
CREATE TABLE job_runs (
  job               VARCHAR(50) NOT NULL PRIMARY KEY,   -- ScheduledJobs::JOBS key, e.g. fetch_fx_rate
  last_started_at   DATETIME NULL,
  last_finished_at  DATETIME NULL,
  last_result       VARCHAR(10) NOT NULL DEFAULT 'running', -- running / ok / failed
  last_message      VARCHAR(500) NULL,
  last_ok_at        DATETIME NULL,
  updated_at        TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- 2026-12-03a — Associate commission Option 2, per-client rate card (D-450 / D-454): commission_mode 'rate_card',
-- associates.ended_for_cause_on, associate_agreement_periods, associate_client_rates.
ALTER TABLE associates MODIFY COLUMN commission_mode ENUM('fixed','ladder','own_ladder','rate_card') NOT NULL DEFAULT 'ladder';
ALTER TABLE associates ADD COLUMN ended_for_cause_on DATE NULL;
CREATE TABLE IF NOT EXISTS associate_agreement_periods (
  id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  associate_id    BIGINT UNSIGNED NOT NULL,
  period_no       INT NOT NULL,
  starts_on       DATE NOT NULL,
  ends_on         DATE NOT NULL,
  first_pct       DECIMAL(7,4) NOT NULL,
  repeat_pct      DECIMAL(7,4) NOT NULL,
  earning_months  INT NOT NULL,
  source          VARCHAR(20) NOT NULL DEFAULT 'set',    -- set (by a person) / auto (renewed automatically, D-454)
  reason          VARCHAR(300) NULL,
  set_by          BIGINT UNSIGNED NULL,
  reminded_at     DATETIME NULL,                          -- the one-month reminder was sent (D-454)
  renewed_notice_at DATETIME NULL,                        -- the "renewed" notice was sent (D-454)
  created_at      TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_associate_period (associate_id, period_no),
  KEY idx_associate_period_dates (associate_id, starts_on),
  CONSTRAINT fk_agreement_period_associate FOREIGN KEY (associate_id) REFERENCES associates(id),
  CONSTRAINT fk_agreement_period_user FOREIGN KEY (set_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS associate_client_rates (
  client_id       BIGINT UNSIGNED NOT NULL PRIMARY KEY,
  associate_id    BIGINT UNSIGNED NOT NULL,
  period_id       BIGINT UNSIGNED NULL,
  first_pct       DECIMAL(7,4) NOT NULL,
  repeat_pct      DECIMAL(7,4) NOT NULL,
  earning_months  INT NOT NULL,
  first_order_id  BIGINT UNSIGNED NULL,
  first_order_on  DATE NULL,
  earns_until     DATE NULL,                              -- first order + earning months (or as changed by the MD / ED)
  status          VARCHAR(10) NOT NULL DEFAULT 'active',  -- active / removed
  reason          VARCHAR(300) NULL,                      -- why it was changed or removed (shown to the associate)
  changed_by      BIGINT UNSIGNED NULL,
  changed_at      DATETIME NULL,
  created_at      TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_client_rates_associate (associate_id),
  CONSTRAINT fk_client_rates_client FOREIGN KEY (client_id) REFERENCES clients(id),
  CONSTRAINT fk_client_rates_associate FOREIGN KEY (associate_id) REFERENCES associates(id),
  CONSTRAINT fk_client_rates_period FOREIGN KEY (period_id) REFERENCES associate_agreement_periods(id),
  CONSTRAINT fk_client_rates_user FOREIGN KEY (changed_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
-- 2026-12-03b — Associate agreement generator (D-451): every generated copy and its agreement number.
CREATE TABLE IF NOT EXISTS associate_agreement_documents (
  id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  associate_id    BIGINT UNSIGNED NOT NULL,
  kind            VARCHAR(10) NOT NULL,                 -- agreement / addendum
  option_no       TINYINT NOT NULL,                     -- 1 = the ladder, 2 = the per-client rate card
  signature       VARCHAR(10) NOT NULL,                 -- wet / images
  file_format     VARCHAR(5) NOT NULL,                  -- docx / pdf
  agreement_no    VARCHAR(40) NOT NULL,
  effective_on    DATE NOT NULL,
  generated_by    BIGINT UNSIGNED NULL,
  generated_at    TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_agreement_docs_associate (associate_id, kind),
  KEY idx_agreement_docs_no (agreement_no),
  CONSTRAINT fk_agreement_docs_associate FOREIGN KEY (associate_id) REFERENCES associates(id),
  CONSTRAINT fk_agreement_docs_user FOREIGN KEY (generated_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
-- 2026-12-04a — Video KYC the associate records himself (D-456): the one-time code his portal shows him.
ALTER TABLE associates ADD COLUMN video_kyc_code VARCHAR(6) NULL, ADD COLUMN video_kyc_code_until DATE NULL;
-- 2026-12-04b — An associate removes his own Pending document (D-458): status 'removed' and when.
ALTER TABLE associate_documents MODIFY COLUMN status ENUM('received','accepted','rejected','removed') NOT NULL DEFAULT 'received';
ALTER TABLE associate_documents ADD COLUMN removed_at DATETIME NULL;
-- 2026-12-04c — The agreement sent to the associate's portal for signing (D-459).
ALTER TABLE associate_agreement_documents ADD COLUMN file_id BIGINT UNSIGNED NULL, ADD COLUMN sent_to_portal_at DATETIME NULL;
-- 2026-12-04d — The associate registration form asks for the full address (D-461).
ALTER TABLE associate_registrations ADD COLUMN address VARCHAR(1000) NULL;
-- 2026-12-04e — D-463: quotation requests without a code, remembered devices for buyers and associates.
ALTER TABLE client_intake_submissions ADD COLUMN email_confirm_token_hash CHAR(64) NULL, ADD COLUMN confirm_sent_count INT NOT NULL DEFAULT 0,
  ADD COLUMN confirm_sent_at DATETIME NULL, ADD COLUMN email_changed_by_associate TINYINT(1) NOT NULL DEFAULT 0,
  ADD COLUMN staff_checked_by BIGINT UNSIGNED NULL, ADD COLUMN staff_checked_at DATETIME NULL, ADD COLUMN staff_check_note VARCHAR(300) NULL;
CREATE TABLE IF NOT EXISTS outside_remembered_devices (
  id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  party           VARCHAR(10) NOT NULL,                  -- client / associate
  party_id        BIGINT UNSIGNED NOT NULL,              -- clients.id / associates.id
  selector        CHAR(24) NOT NULL,
  validator_hash  CHAR(64) NOT NULL,
  password_fp     CHAR(64) NOT NULL,                     -- a password change forgets the device
  expires_at      DATETIME NOT NULL,
  created_at      TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  last_used_at    DATETIME NULL,
  UNIQUE KEY uq_outside_devices_selector (selector),
  KEY idx_outside_devices_party (party, party_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
-- 2026-12-04g — Every associate agreement signed by both parties is kept (D-476).
CREATE TABLE IF NOT EXISTS associate_agreement_finals (
  id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  associate_id    BIGINT UNSIGNED NOT NULL,
  file_id         BIGINT UNSIGNED NOT NULL,
  agreement_no    VARCHAR(40) NULL,
  agreement_document_id BIGINT UNSIGNED NULL,          -- the copy made available that this signed copy closes (D-476)
  uploaded_by     BIGINT UNSIGNED NULL,
  uploaded_at     DATETIME NOT NULL,
  replaced_at     DATETIME NULL,
  replaced_by     BIGINT UNSIGNED NULL,
  replaced_reason VARCHAR(300) NULL,
  KEY idx_agreement_finals_associate (associate_id, id),
  CONSTRAINT fk_agreement_finals_associate FOREIGN KEY (associate_id) REFERENCES associates(id),
  CONSTRAINT fk_agreement_finals_file FOREIGN KEY (file_id) REFERENCES file_store(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
