# Database migrations

## Go-live (first install): no migrations

The first live installation needs **no migration**. Load the stack's own two
files into an empty database, in this order:

```bash
mysql -u <user> -p -e "CREATE DATABASE nexacrest CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
mysql -u <user> -p nexacrest < <stack>/docs/schema.sql
mysql -u <user> -p nexacrest < <stack>/docs/seed.sql
```

A fresh install never needs a migration — the tests FreshInstallCompleteTest / freshInstallComplete.test.js check that every file in docs/migrations is already in schema.sql/seed.sql.

`<stack>` is `PHP_MySQL_Version` or `NODE_MySQL_Version`. Then follow the
stack README (storage path replacement in `assets`, `user_signature_assets`
and `reference_library_documents`, the reference-library files, the admin
password, `.env`, the scheduled jobs).

Before go-live, every change made during development (120 migration files,
8 Oct – 2 Nov 2026) was folded into `schema.sql` and `seed.sql` and the files
were removed from this folder (decision D-241; they remain in git history).
A database built from `schema.sql` + `seed.sql` was compared with a
development database that had every migration applied: same tables, columns,
indexes, foreign keys and the same reference data (roles, permissions,
settings, drop-down lists, document types, clauses, departments, rules).
The same was done again on 14 Nov 2026 (D-372) after the live site was
installed fresh: the 25 migration files of 11–13 Nov 2026 were removed.

## After go-live: every change ships as a migration

From the day the live database holds real data, a schema or configuration
change must be delivered in **two places in the same change**:

1. a new file here, named `YYYY-MM-DD<letter>-short-name.sql` (letters keep
   several files of one day in order), which brings an existing database up to
   date; and
2. the same change in **both** stacks' `docs/schema.sql` / `docs/seed.sql`, so a
   fresh install never needs the migration.

Run new files on the live database in filename order, after a backup:

```bash
mysql -u <user> -p <database> < docs/migrations/<file>.sql
```

### Files in this folder (run in this order)

Since the fresh install: the files in the table below. The live site was installed fresh from `schema.sql` + `seed.sql` on
14 Nov 2026 (owner decision D-372). Those two files already hold every earlier
change, so the 25 files of 11–13 Nov 2026 (`2026-11-11a` … `2026-11-13g`) were
removed from this folder; git history keeps them (last commit with them:
`cca06df3`). Numbering starts again with the next change, e.g.
`2026-12-01a-short-name.sql`, with a row in the table below and a row in
`docs/checks/check_all_migrations.sql`.

| File | Owner decisions | What it does |
|---|---|---|
| `2026-11-14a-line-priced-rate.sql` | D-374 | New empty columns `order_products.priced_fx_rate` and `priced_at`: the pricing rate (₹ per USD) and the time a line's price was set, until the approved Quotation fixes the prices. **Plain ALTER (D-371):** a second run only says "Duplicate column name". Existing lines show "Rate not recorded". |
| `2026-11-15a-sales-targets.sql` | D-378 | Sales targets: new tables `sales_target_settings` (with the default settings), `sales_target_company`, `sales_targets`, `sales_target_credits`; new empty columns `users.joined_on`, `orders.lost_category`, `orders.sales_credit_user_id`; permission "Manage sales targets" for the MD and the ED. **Plain ALTER (D-371):** the column ALTERs come last; a second run only says "Duplicate column name". Order data is only read. |
| `2026-11-15b-report-access.sql` | D-379 | Report access per role: new tables `role_report_access` (the level of each role for each report: Off / Own / Department / All; no row = Off) and `user_report_extras` (a person's extra level for one report, with the reason); the default levels of every role; permission "Manage report access" for the MD and the ED. No column is added (no ALTER); every statement is guarded (`CREATE TABLE IF NOT EXISTS`, `INSERT … WHERE NOT EXISTS`), so a second run changes nothing and a level already set is never overwritten. Order data is only read. |
| `2026-11-18a-product-forms-and-hs.sql` | D-382, D-383, D-384, D-385, D-389 | Forms of stone and the specification list that sets an order line's HS code: new tables `product_forms` (8 forms with their units, starting unit, group and default finish), `hs_specifications` (10 specifications with their HS codes), `product_hs_specifications` (a product's "Sold as" ticks, mapped once from today's `catalog_products.forms`; none = every specification) and `surface_finish_forms` (which finishes a form offers); finishes "Roughly trimmed" and "Sawn" in Settings › Lists with their Surface finish options at no price change; HS 68022310 described "Granite blocks or tiles"; permission "Change a line's HS code from its specification, with a reason" for the MD, Founder & MD, ED and Founder & ED; "Monument (cut to size)" first in every Size / format; `order_products.hs_code` default `68029300` and new empty columns `hs_spec_id`, `hs_override_reason`. **Plain ALTER (D-371):** the column ALTERs come last; a second run only says "Duplicate column name". Lines already saved keep their HS code. |
| `2026-11-18b-cha-per-supplier.sql` | D-381, D-382 | CHA + transport per container per supplier: new empty columns `suppliers.cha_transport_per_container` (₹, factory → port) and `suppliers.cha_port`; a supplier-price row without its own figure uses its supplier's, else the product default; an older "computed" price never gets the CHA added. New empty columns `catalog_product_suppliers.entered_unit` / `entered_price` keep a block price typed per tonne (stored per CBM as before). **Plain ALTER (D-371):** a second run only says "Duplicate column name". No existing price changes until a supplier figure is entered. |
| `2026-11-18c-documents-bl-and-po.sql` | D-380, D-387 | Bill of Lading wording: the live master T&C clause 95 starts "The full set of original negotiable Bills of Lading, as issued by the shipping line, will be released to the buyer only after" (rest unchanged; documents already issued keep their text); the reference-library checklists say "full set of originals", "the balance" (no fixed 60 %) and HS code 68029300 (`REPLACE()` on the exact old text — a second run changes nothing). New empty column `order_supplier_po.product_form` (Supplier PO Section 3 "Product Form"). **Plain ALTER (D-371):** the column ALTER comes last; a second run only says "Duplicate column name". |
| `2026-11-20a-quick-quote-prospects.sql` | D-394 | Quick-quote prospects: new client columns `is_prospect` (0 for every existing client), `prospect_expires_on`, `prospect_reminded_on`, `prospect_expired_on`, `prospect_expired_reason`; settings `prospect_expiry_days` (60), `prospect_reminder_days` (7) and `prospect_auto_close` (On) in Settings › Quick-quote prospects; the Sales task "Quotation expiring — no reply from the prospect". **Plain ALTER (D-371):** the five columns are one ALTER that comes last; a second run only says "Duplicate column name". Nothing is deleted; no document changes. After running it, add the daily job `prospect_expiry.php` (PHP) — the Node app runs it itself (README, scheduled jobs). |
| `2026-11-20b-merchant-trade-executive-role.sql` | D-399 | New role **Merchant Trade Executive** (a whole Merchant Trade deal: buyer and supplier side, purchase prices, payments): the permissions, report access and SOP chapters of Sales/Export Manager except its two approvals (`approve_payment_terms`, `approve_documents`) plus `manage_purchasing` and `view_purchase_prices`, and SOP chapter 31. No other role changes, no user moved. All INSERTs guarded with WHERE NOT EXISTS; a second run changes nothing. |
| `2026-11-21a-marine-insurance.sql` | D-402 | Marine insurance on CIF orders: new product-category columns `insurance_rate_pct` and `insurance_cover_wording`; the system category (Natural Stone) gets 0.30 % and "ICC (A) incl. breakage", other categories stay empty (default rate). Six settings in Admin › Global pricing settings › Marine Insurance (cover 110 %, default rate 0.20 %, cover wording, minimum premium, rounding, GST), INSERT IGNORE. **Plain ALTER (D-371):** settings INSERT IGNORE first, then the ALTER, then the UPDATE; a second run only says "Duplicate column name". Existing orders keep their saved insurance; documents print the new lines (D-403, D-404) from the next generation. |
| `2026-11-22a-insurance-basis.sql` | D-405 | New column `orders.insurance_basis` (what the CIF insurance was worked out from). The insurance of a CIF order is recalculated whenever the products or the freight change, until the actual premium is billed. **Plain ALTER (D-371):** a second run only says "Duplicate column name". Existing orders keep their figures until their products or freight next change. |
| `2026-11-24a-associate-rules.sql` | D-410 | New associate commission rules: settings `associate_group_days` (15) and `associate_rules_from` (the day it runs — orders with an earlier Proforma Invoice keep the old rule), `associate_price_rule` = fixed and `associate_price_fixed_pct` = 5.00; new columns `associates.price_rule_override`, `associates.price_rule_fixed_pct`, `orders.associate_included_pct`. **Plain ALTER (D-371):** a second run only says "Duplicate column name". Staff prices and prices for clients without an associate do not change. |
| `2026-11-24b-associate-payment-advices.sql` | D-410 (8) | New table `associate_payment_advices` (the Commission Payment Advice, one per bank transfer to an associate, numbered `NC/SC/CPA/A0000/YY/NNN` per associate per financial year, content frozen in `context_json`, "Rev 1" for MD corrections) and column `incentive_payouts.payment_advice_id`. **Plain ALTER (D-371):** a second run only says "Duplicate column name". |
| `2026-11-24c-manage-associate-rules.sql` | D-411 | New permission `manage_associate_rules` ("Manage associate rules") for the Managing Director and the Executive Director: changes the associate commission rules (levels and ladder, what the client's price includes, an associate's own rule, Associates › Settings, payment advice corrections, a client's associate, portal access levels). Plain INSERT … WHERE NOT EXISTS and one UPDATE of a permission description; safe to run twice. |
| `2026-11-25a-associate-video-kyc.sql` | D-417 | Live video KYC for associates: `associates.video_kyc_at`, `video_kyc_by`, `video_kyc_note`, `video_kyc_due_on`; existing associates get 60 days before payouts wait for it. PLAIN ALTER (D-371). |
| `2026-11-25b-associate-payout-cutoff.sql` | D-421 | Associate payout cut-off day: `incentive_settings.associate_payout_cutoff_day` = 20, waiting days (`associate_commission_due_days`) = 0. Plain INSERT/UPDATE. |
| `2026-11-25c-associate-video-kyc-upload.sql` | D-417 | Upload context `associate_video_kyc` (mp4, mov, webm, 3gp, jpg, jpeg, png, pdf; 25 MB) for the optional video KYC recording / screenshots. Plain INSERT. Needs the server's PHP upload limit ≥ 25 MB. |
| `2026-11-26a-associate-brands.sql` | D-431 | Brands for divisions (associate side): tables `associate_brands`, `associate_brand_settings`, `associate_brand_ladder_steps`; `associates.brand_id` and `associate_registration_links.brand_id` (with foreign keys). PLAIN ALTER (owner D-371) — a second run stops at "#1060 Duplicate column name", which is harmless. Check row '2026-11-26a' in `docs/checks/check_all_migrations.sql`. |
| `2026-11-26b-brand-managers.sql` | D-432 | Brand managers: `users.brand_id` (with a foreign key to `associate_brands`); empty = all brands, as before. Run after 2026-11-26a. PLAIN ALTER (owner D-371). Check row '2026-11-26b'. |
| `2026-11-26c-brand-catalogue.sql` | D-435 | Brand catalogue: `product_categories.parent_id` / `brand_id` (foreign keys), `catalog_products.approval_status` (default approved) / `approval_reason` / `submitted_by` / `approved_by` / `approved_at`, permission `approve_new_products` (MD, ED), setting `brand_products_need_approval` = 1. Run after 2026-11-26b. PLAIN ALTER (owner D-371). Check row '2026-11-26c'. |
| `2026-11-26d-associate-agreement-template.sql` | D-437, D-438 | Price Answer validity `price_request_valid_days` 7 → 30 (only if still 7); Reference Library row 'Associate Agreement — Commission Structure (Template)' (upload `storage/assets/reference_library/associate_agreement_template.docx` first). Plain UPDATE / INSERT … WHERE NOT EXISTS, no ALTER. Check row '2026-11-26d'. |
| `2026-12-02a-below-lowest-commission.sql` | D-440 | `order_products.price_approval_assoc_floor` (DECIMAL(14,4) NULL): the associate's lowest price stored when the MD/ED approves a line below it; the extra discount then comes out of the commission on that line (never below 0). Lines approved earlier keep it empty and their old result. PLAIN ALTER (owner D-371). Check row '2026-12-02a'. |
| `2026-12-02b-associate-new-clients.sql` | D-442 | Minimum order for commission and ladder steps ₹5,00,000 → ₹13,00,000 (only if still 500000); settings `associate_new_client_target` 4, `associate_new_client_reminder_months` 3, `associate_max_commission_pct` 10; `associates.new_client_target` and `top_rate_state` / `top_rate_band_pct` / `top_rate_checked_on` / `top_rate_reminded_for`. Settings first (safe twice), then PLAIN ALTER (owner D-371). Check row '2026-12-02b'. Add the daily cron `associate_top_rate.php` (06:50 IST). |
| `2026-12-02c-destination-markets.sql` | D-441 | Prices by destination market: tables `destination_markets` (4 markets, % and own margin), `destination_countries` (220 countries, World Bank FY2027 group and market), `destination_market_overrides` (category / product); settings `market_lowest_margin_pct` 5, `market_quote_choice` 0; columns `order_products.market_choice` (chosen / switched — used) and `market_code` / `market_price_pct` / `market_margin_pct` (recorded only), `order_shipping.bl_discharge_country` / `bl_discharge_port` / `bl_consignee_country` / `destination_kept_by` / `destination_kept_at` / `destination_note`. Tables and rows first (safe twice), then PLAIN ALTER (owner D-371). Check row '2026-12-02c'. |
| `2026-12-02d-purchase-price-limit.sql` | D-441 | Purchase price limit hidden from Procurement: permission `see_purchase_limits` (MD, ED); `purchase_requirements.price_limit_inr` / `above_price_limit`. Permission rows first (safe twice), then PLAIN ALTER (owner D-371). Check row '2026-12-02d'. |
| `2026-12-02i-cost-entry-description.sql` | QA R11-N06 | `order_cost_entries.description` VARCHAR(255) → TEXT (the associate commission description with several lines below the lowest price passed 255 characters and stopped the incentive lock). PLAIN ALTER MODIFY (safe twice). Check row '2026-12-02i'. |
| `2026-12-03a-associate-rate-card.sql` | D-450 / D-454 | Associate commission Option 2 (per-client rate card): `associates.commission_mode` + 'rate_card', `associates.ended_for_cause_on`, tables `associate_agreement_periods` and `associate_client_rates`, `incentive_settings` `associate_default_mode`, `rc_first_pct`, `rc_repeat_pct`, `rc_earning_months`, `rc_agreement_months`, `rc_max_pct`, `rc_min_order_inr`. PLAIN ALTER (owner D-371). Check row '2026-12-03a'. |
| `2026-12-03b-associate-agreement-generator.sql` | D-451 | Generate agreement: table `associate_agreement_documents`, Company Settings `cin` and `agreement_place`, four Reference Library rows (Option 2 and wet-ink templates). Upload the six associate templates first. No ALTER. Check row '2026-12-03b'. |
| `2026-12-04a-associate-self-recorded-video-kyc.sql` | D-456 | Video KYC recorded by the associate: `associates.video_kyc_code` / `video_kyc_code_until` and upload context `associate_video_self` (MP4 / MOV / WebM, 50 MB). PLAIN ALTER (D-371): a second run stops at #1060 (harmless). Check row '2026-12-04a'. |
| `2026-12-04b-associate-document-remove.sql` | D-458 | An associate removes his own Pending document: `associate_documents.status` gains 'removed', column `removed_at`. PLAIN ALTER (D-371): a second run stops at #1060 (harmless). Check row '2026-12-04b'. |
| `2026-12-04c-associate-agreement-to-portal.sql` | D-459 | Agreement sent to the associate's portal for signing: `associate_agreement_documents.file_id`, `sent_to_portal_at`. PLAIN ALTER (D-371): a second run stops at #1060 (harmless). Check row '2026-12-04c'. |
| `2026-12-04d-associate-registration-address.sql` | D-461 | The associate registration form asks for the full address: `associate_registrations.address`. PLAIN ALTER (D-371): a second run stops at #1060 (harmless). Check row '2026-12-04d'. |
| `2026-12-04e-outside-devices-and-quotation-requests.sql` | D-463 | Quotation requests without a code (confirm-link and staff-check columns on `client_intake_submissions`), table `outside_remembered_devices`, setting `login_remember_device_outside_days` = 90. PLAIN ALTER (D-371): a second run stops at #1060 (harmless); the CREATE TABLE / INSERT lines are safe to run again. Check row '2026-12-04e'. |
| `2026-12-04f-associate-notice-length.sql` | D-470 | Associate notices up to 1,000 characters: `associate_events.message` VARCHAR(600) → VARCHAR(1000) (the "commission fixed" notice abroad is about 700 characters). Safe to run again. |
| `2026-12-04g-associate-agreement-finals.sql` | D-476 | Every associate agreement signed by both parties is kept: new table `associate_agreement_finals` (current copy, copies the MD / ED replaced, earlier agreements); existing signed agreements copied in once. Safe to run again. |
| `2026-12-04h-associate-agreement-file-types.sql` | D-477 | The copy of an associate agreement signed by both (and the signed agreement on the Edit page) may be a PDF, a photo (JPG / PNG) or a Word file: `file_upload_contexts.associate_agreement` pdf → pdf,jpg,jpeg,png,doc,docx. Safe to run again. |
| `2026-12-04l-buyer-payments-finance-only.sql` | D-497 | Plain DELETE: the Sales roles lose `view_buyer_payments` and `manage_payments`; Finance records buyer payments and a different person (second Finance person, or MD / ED) clears them. Safe to run again. |
| `2026-12-04k-buyer-invoices-permission.sql` | D-496 | INSERT … WHERE NOT EXISTS (D-371): permission `view_buyer_invoices` (CI, FDN) and its grants to Finance, management, auditors, CA, Logistics, Export Compliance, Merchant Trade — not Sales. Safe to run again. |
| `2026-12-04j-department-mailboxes.sql` | D-496 | INSERT … WHERE NOT EXISTS (D-371): the settings `mailbox_sales`, `mailbox_accounts`, `mailbox_purchase`, `mailbox_logistics` (empty). Each department's e-mails then go from, reply to and are copied only to its mailbox. Safe to run again. |
| `2026-12-04i-associate-link-buyer-email.sql` | D-485 | PLAIN ALTER (D-371): `associate_invitations.buyer_email` VARCHAR(255) NULL — the buyer's e-mail an associate may give with a buyer link, for NexaCrest only. A second run stops with #1060 (harmless). |
| `2026-12-02h-scheduled-jobs.sql` | owner 2 Dec 2026 | Scheduled jobs check: table `job_runs` (one row per job: last start / finish, OK / failed, message, last good run). CREATE TABLE IF NOT EXISTS. Check row '2026-12-02h'; then `docs/checks/check_cron_jobs.sql` lists every job's last run. |
| `2026-12-02g-associate-agreement-addendum.sql` | D-445 | Reference Library: "Associate Agreement — Addendum (D-440 / D-441 / D-442) (Template)". Upload `associate_agreement_template.docx` (replaced) and `associate_agreement_addendum_template.docx` (new) first. Plain INSERT … WHERE NOT EXISTS. Check row '2026-12-02g'. |
| `2026-12-02f-market-margins-secure-terms.sql` | D-443 | Gulf margin 12 %, Value margin 8 %; `destination_countries.secure_terms` (Value prices only on an LC or balance before shipment) ticked for Pakistan, Sri Lanka, Egypt, Nigeria, Ethiopia, Kenya, Bangladesh. UPDATEs plus PLAIN ALTER (owner D-371). Check row '2026-12-02f'. |
| `2026-12-02e-report-destination-markets.sql` | D-441 | Report access (D-379) for "Prices by destination market": All for the MD and ED roles. Plain INSERT … WHERE NOT EXISTS, no ALTER. Check row '2026-12-02e'. |

### Rules for every migration file (enforced by tests)

- Header comment: what changes, which owner decision (D-number), and that it is
  safe to run twice.
- First statement after the header: `SET NAMES utf8mb4;` — without it the
  mysql client can store non-ASCII text (—, ₹, curly quotes) double-encoded.
  (`MigrationFileConventionsTest`)
- **MySQL-compatible**: the live host runs MySQL, development runs MariaDB.
  Never `ADD/DROP/CHANGE/MODIFY COLUMN IF [NOT] EXISTS` or
  `CREATE INDEX IF NOT EXISTS`. Guard through `information_schema` +
  `PREPARE` instead (see the pattern below). (`MigrationFileConventionsTest`,
  `mysqlCompatibleDdl.test.js`)
- **Safe to run twice**: every statement guarded (`CREATE TABLE IF NOT EXISTS`,
  `INSERT … WHERE NOT EXISTS`, `INSERT IGNORE`, `ON DUPLICATE KEY UPDATE`, or an
  information_schema check). (`MigrationIdempotencyTest` applies every file
  twice.)
- Queries must pass `ONLY_FULL_GROUP_BY`.
- Data the app needs (permissions, role grants, settings, drop-down options)
  goes in the migration **and** in `seed.sql`.

### Guarded column pattern

```sql
SET NAMES utf8mb4;
SET @db := DATABASE();

SET @s := (SELECT IF(COUNT(*) = 0,
  'ALTER TABLE some_table ADD COLUMN new_column VARCHAR(30) NULL',
  'SELECT 1') FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'some_table' AND COLUMN_NAME = 'new_column');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

INSERT INTO permissions (permission_key, name, description, category)
SELECT 'new_permission', 'New permission', 'What it allows.', 'orders'
WHERE NOT EXISTS (SELECT 1 FROM permissions WHERE permission_key = 'new_permission');
```

The same pattern works for indexes (`information_schema.STATISTICS`) and
foreign keys (`information_schema.TABLE_CONSTRAINTS`).

## Which migrations does the live site still need?

Run `docs/checks/check_all_migrations.sql` in phpMyAdmin (your database › SQL › paste › Go). It only reads, changes nothing, and shows one row per migration: **already done**, **NEEDED** or **PARTLY done – run it again**. Every new migration gets a row in it in the same commit (D-371).
