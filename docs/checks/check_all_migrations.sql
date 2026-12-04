-- NexaCrest: which migrations does this database still need?
-- READ-ONLY: it only looks; it changes nothing and shows no business data.
-- How: phpMyAdmin > click your database > SQL tab > paste all of this > Go.
-- Then send a screenshot of the result table.
--
-- Fresh install of 14 Nov 2026 (owner decision D-372): the live database was installed from
-- schema.sql + seed.sql, which already hold every earlier change, so every older migration file
-- (2026-11-11a ... 2026-11-13g) was removed from docs/migrations (git history keeps them).
-- From now on every new file in docs/migrations gets ONE row below, in the same commit
-- (tests MigrationCheckScriptCoverageTest / migrationCheckScriptCoverage.test.js enforce it).
-- How to add a row: copy the example under the first SELECT, take out the "-- ", and put in the
-- file's id (e.g. 2026-12-01a), what it does, and a check that is 1 once the file has run
-- (a new column, a new table, or a new setting row). Plain SELECTs only (no variables, no PREPARE).
SET NAMES utf8mb4; -- QA R11-N02: the titles compared below contain an em dash; a latin1 connection would not match them

SELECT q.migration AS `Migration`, q.what AS `What it does`, q.status AS `Status`
FROM (
  SELECT '2026-11-14a' AS migration,
         'Order lines remember the rate their price was set at (D-374)' AS what,
         CASE (SELECT COUNT(*) FROM information_schema.columns
                WHERE table_schema = DATABASE() AND table_name = 'order_products'
                  AND column_name IN ('priced_fx_rate', 'priced_at'))
              WHEN 2 THEN 'already done' WHEN 0 THEN 'NEEDED' ELSE 'PARTLY done - run it again' END AS status
  UNION ALL
  SELECT '2026-11-15a',
         'Sales targets: 4 new tables, users.joined_on, orders.lost_category / sales_credit_user_id (D-378)',
         CASE (SELECT COUNT(*) FROM information_schema.tables
                WHERE table_schema = DATABASE()
                  AND table_name IN ('sales_target_settings', 'sales_target_company', 'sales_targets', 'sales_target_credits'))
            + (SELECT COUNT(*) FROM information_schema.columns
                WHERE table_schema = DATABASE()
                  AND ((table_name = 'users' AND column_name = 'joined_on')
                    OR (table_name = 'orders' AND column_name IN ('lost_category', 'sales_credit_user_id'))))
              WHEN 7 THEN 'already done' WHEN 0 THEN 'NEEDED' ELSE 'PARTLY done - run it again' END
  UNION ALL
  SELECT '2026-11-15b',
         'Report access per role: 2 new tables and the permission Manage report access (D-379)',
         CASE (SELECT COUNT(*) FROM information_schema.tables
                WHERE table_schema = DATABASE()
                  AND table_name IN ('role_report_access', 'user_report_extras'))
            + (SELECT COUNT(*) FROM permissions WHERE permission_key = 'manage_report_access')
              WHEN 3 THEN 'already done' WHEN 0 THEN 'NEEDED' ELSE 'PARTLY done - run it again' END
  UNION ALL
  SELECT '2026-11-18a',
         'Forms of stone, Specifications (HS), Sold as: 4 new tables, finishes Roughly trimmed / Sawn, order_products.hs_spec_id / hs_override_reason and default HS 68029300, permission to change a line''s HS code (D-382 to D-385, D-389)',
         CASE (SELECT COUNT(*) FROM information_schema.tables
                WHERE table_schema = DATABASE()
                  AND table_name IN ('product_forms', 'hs_specifications', 'product_hs_specifications', 'surface_finish_forms'))
            + (SELECT COUNT(*) FROM information_schema.columns
                WHERE table_schema = DATABASE() AND table_name = 'order_products'
                  AND column_name IN ('hs_spec_id', 'hs_override_reason'))
            + (SELECT COUNT(*) FROM information_schema.columns
                WHERE table_schema = DATABASE() AND table_name = 'order_products'
                  AND column_name = 'hs_code' AND column_default LIKE '%68029300%')
            + (SELECT COUNT(*) FROM permissions WHERE permission_key = 'override_line_hs_code')
            + (SELECT COUNT(*) FROM dropdown_options WHERE list_key = 'surface_finish' AND option_value IN ('Roughly trimmed', 'Sawn'))
              WHEN 10 THEN 'already done' WHEN 0 THEN 'NEEDED' ELSE 'PARTLY done - run it again' END
  UNION ALL
  SELECT '2026-11-18b',
         'CHA + transport per supplier: suppliers.cha_transport_per_container / cha_port; a block price typed per tonne: catalog_product_suppliers.entered_unit / entered_price (D-381, D-382)',
         CASE (SELECT COUNT(*) FROM information_schema.columns
                WHERE table_schema = DATABASE()
                  AND ((table_name = 'suppliers' AND column_name IN ('cha_transport_per_container', 'cha_port'))
                    OR (table_name = 'catalog_product_suppliers' AND column_name IN ('entered_unit', 'entered_price'))))
              WHEN 4 THEN 'already done' WHEN 0 THEN 'NEEDED' ELSE 'PARTLY done - run it again' END
  UNION ALL
  SELECT '2026-11-18c',
         'Bill of Lading wording: T&C clause 95 and the reference-library checklists (full set of originals, HS 68029300); Supplier PO order_supplier_po.product_form (D-380, D-387)',
         CASE (SELECT COUNT(*) FROM information_schema.columns
                WHERE table_schema = DATABASE() AND table_name = 'order_supplier_po' AND column_name = 'product_form')
            + (SELECT COUNT(*) FROM tc_clauses
                WHERE clause_title = 'Bill of Lading Release' AND INSTR(clause_text, 'Original negotiable BL (3 originals)') = 0)
            + IF((SELECT COUNT(*) FROM internal_reference_docs
                   WHERE INSTR(content, '3 Originals ONLY') > 0 OR INSTR(content, 'all 3 originals') > 0 OR INSTR(content, '6802.93 for all') > 0) = 0, 1, 0)
              WHEN 3 THEN 'already done' WHEN 0 THEN 'NEEDED' ELSE 'PARTLY done - run it again' END
  UNION ALL
  SELECT '2026-11-20a',
         'Quick-quote prospects: 5 new client columns (is_prospect, prospect_expires_on ...), 3 settings in Settings > Quick-quote prospects, the Sales task "Quotation expiring" (D-394)',
         CASE (SELECT COUNT(*) FROM information_schema.columns
                WHERE table_schema = DATABASE() AND table_name = 'clients'
                  AND column_name IN ('is_prospect', 'prospect_expires_on', 'prospect_reminded_on', 'prospect_expired_on', 'prospect_expired_reason'))
            + (SELECT COUNT(*) FROM company_settings WHERE setting_key IN ('prospect_expiry_days', 'prospect_reminder_days', 'prospect_auto_close'))
            + (SELECT COUNT(*) FROM department_task_types WHERE task_key = 'prospect_quote_expiring')
              WHEN 9 THEN 'already done' WHEN 0 THEN 'NEEDED' ELSE 'PARTLY done - run it again' END
  UNION ALL
  SELECT '2026-11-20b',
         'The role "Merchant Trade Executive": Sales/Export Manager permissions + manage_purchasing, view_purchase_prices; report access and SOP chapters (D-399)',
         CASE (SELECT COUNT(*) FROM roles WHERE name = 'Merchant Trade Executive')
            + (SELECT COUNT(*) FROM role_permissions rp JOIN roles r ON r.id = rp.role_id JOIN permissions p ON p.id = rp.permission_id
                WHERE r.name = 'Merchant Trade Executive' AND p.permission_key IN ('manage_purchasing', 'view_purchase_prices'))
            + (SELECT COUNT(*) FROM sop_role_chapters c JOIN roles r ON r.id = c.role_id WHERE r.name = 'Merchant Trade Executive' AND c.slug = '31-merchant-trade')
              WHEN 4 THEN 'already done' WHEN 0 THEN 'NEEDED' ELSE 'PARTLY done - run it again' END
  UNION ALL
  SELECT '2026-11-21a',
         'Marine insurance on CIF orders: product_categories.insurance_rate_pct and insurance_cover_wording; Natural Stone 0.30 % ICC (A) incl. breakage; 6 settings in Global pricing settings > Marine Insurance (D-402)',
         CASE (SELECT COUNT(*) FROM information_schema.columns
                WHERE table_schema = DATABASE() AND table_name = 'product_categories'
                  AND column_name IN ('insurance_rate_pct', 'insurance_cover_wording'))
            + (SELECT COUNT(*) FROM pricing_settings WHERE setting_key IN ('insurance_cover_pct', 'insurance_rate_pct', 'insurance_cover_wording', 'insurance_min_premium', 'insurance_rounding', 'insurance_add_gst'))
              WHEN 8 THEN 'already done' WHEN 0 THEN 'NEEDED' ELSE 'PARTLY done - run it again' END
  UNION ALL
  SELECT '2026-11-22a',
         'CIF insurance recalculated when products or freight change: orders.insurance_basis (D-405)',
         IF((SELECT COUNT(*) FROM information_schema.columns
             WHERE table_schema = DATABASE() AND table_name = 'orders' AND column_name = 'insurance_basis') = 1,
            'already done', 'NEEDED')
  UNION ALL
  SELECT '2026-11-24a',
         'New associate commission rules: every order of 5 lakh or more earns, 15-day ladder steps, what the client price includes (5 %); associates.price_rule_override/price_rule_fixed_pct, orders.associate_included_pct (D-410)',
         CASE (SELECT COUNT(*) FROM information_schema.columns
                WHERE table_schema = DATABASE() AND ((table_name = 'associates' AND column_name IN ('price_rule_override', 'price_rule_fixed_pct'))
                   OR (table_name = 'orders' AND column_name = 'associate_included_pct')))
            + (SELECT COUNT(*) FROM pricing_settings WHERE setting_key IN ('associate_price_rule', 'associate_price_fixed_pct'))
            + (SELECT COUNT(*) FROM incentive_settings WHERE setting_key IN ('associate_group_days', 'associate_rules_from'))
              WHEN 7 THEN 'already done' WHEN 0 THEN 'NEEDED' ELSE 'PARTLY done - run it again' END
  UNION ALL
  SELECT '2026-11-24b',
         'Commission Payment Advice: table associate_payment_advices, incentive_payouts.payment_advice_id (D-410 point 8)',
         CASE (SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'associate_payment_advices')
            + (SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'incentive_payouts' AND column_name = 'payment_advice_id')
              WHEN 2 THEN 'already done' WHEN 0 THEN 'NEEDED' ELSE 'PARTLY done - run it again' END
  UNION ALL
  SELECT '2026-11-24c',
         'New permission "Manage associate rules" for the MD and the ED (D-411)',
         CASE (SELECT COUNT(*) FROM permissions WHERE permission_key = 'manage_associate_rules')
            + (SELECT COUNT(*) FROM role_permissions rp JOIN permissions p ON p.id = rp.permission_id JOIN roles r ON r.id = rp.role_id
                WHERE p.permission_key = 'manage_associate_rules' AND r.name IN ('Managing Director', 'Executive Director'))
              WHEN 3 THEN 'already done' WHEN 0 THEN 'NEEDED' ELSE 'PARTLY done - run it again' END
  UNION ALL
  SELECT '2026-11-25a',
         'Live video KYC for associates: associates.video_kyc_at/video_kyc_by/video_kyc_note/video_kyc_due_on (D-417)',
         CASE (SELECT COUNT(*) FROM information_schema.columns
                WHERE table_schema = DATABASE() AND table_name = 'associates' AND column_name IN ('video_kyc_at', 'video_kyc_by', 'video_kyc_note', 'video_kyc_due_on'))
              WHEN 4 THEN 'already done' WHEN 0 THEN 'NEEDED' ELSE 'PARTLY done - run it again' END
  UNION ALL
  SELECT '2026-11-25b',
         'Associate payout cut-off day (20th) and no waiting days: incentive_settings.associate_payout_cutoff_day (D-421)',
         IF((SELECT COUNT(*) FROM incentive_settings WHERE setting_key = 'associate_payout_cutoff_day') = 1, 'already done', 'NEEDED')
  UNION ALL
  SELECT '2026-11-25c',
         'Video KYC recording upload: file_upload_contexts.associate_video_kyc (D-417)',
         IF((SELECT COUNT(*) FROM file_upload_contexts WHERE context_key = 'associate_video_kyc') = 1, 'already done', 'NEEDED')
  UNION ALL
  SELECT '2026-11-26a',
         'Brands for divisions (associate side): associate_brands, associate_brand_settings, associate_brand_ladder_steps, associates.brand_id, associate_registration_links.brand_id (D-431)',
         CASE (SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name IN ('associate_brands', 'associate_brand_settings', 'associate_brand_ladder_steps'))
            + (SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name IN ('associates', 'associate_registration_links') AND column_name = 'brand_id')
              WHEN 5 THEN 'already done' WHEN 0 THEN 'NEEDED' ELSE 'PARTLY done - run it again' END
  UNION ALL
  SELECT '2026-11-26b',
         'Brand managers: users.brand_id (D-432)',
         IF((SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'users' AND column_name = 'brand_id') = 1, 'already done', 'NEEDED')
  UNION ALL
  SELECT '2026-11-26c',
         'Brand catalogue: product_categories.parent_id / brand_id, catalog_products approval columns, permission approve_new_products, setting brand_products_need_approval (D-435)',
         CASE (SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'product_categories' AND column_name IN ('parent_id', 'brand_id'))
            + (SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'catalog_products' AND column_name IN ('approval_status', 'approval_reason', 'submitted_by', 'approved_by', 'approved_at'))
              WHEN 7 THEN 'already done' WHEN 0 THEN 'NEEDED' ELSE 'PARTLY done - run it again' END
  UNION ALL
  SELECT '2026-11-26d',
         'Associate Agreement template in the Reference Library; Price Answer valid 30 days (D-437, D-438)',
         IF((SELECT COUNT(*) FROM reference_library_documents WHERE title = 'Associate Agreement — Commission Structure (Template)') >= 1,
            'already done', 'NEEDED')
  UNION ALL
  SELECT '2026-12-02a',
         'Below the associate''s lowest price the extra discount comes out of the commission: order_products.price_approval_assoc_floor (D-440)',
         IF((SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'order_products' AND column_name = 'price_approval_assoc_floor') = 1, 'already done', 'NEEDED')
  UNION ALL
  SELECT '2026-12-02b',
         'Associate commission: minimum ₹13 lakh, highest % 10, new clients a year — settings and associates.new_client_target / top_rate_* (D-442)',
         CASE (SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'associates'
                AND column_name IN ('new_client_target', 'top_rate_state', 'top_rate_band_pct', 'top_rate_checked_on', 'top_rate_reminded_for'))
              + (SELECT COUNT(*) FROM incentive_settings WHERE setting_key IN ('associate_new_client_target', 'associate_new_client_reminder_months', 'associate_max_commission_pct'))
              WHEN 8 THEN 'already done' WHEN 0 THEN 'NEEDED' ELSE 'PARTLY done - run it again' END
  UNION ALL
  SELECT '2026-12-02c',
         'Prices by destination market: destination_markets / destination_countries / destination_market_overrides, order_products.market_*, order_shipping BL destination (D-441)',
         CASE (SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name IN ('destination_markets', 'destination_countries', 'destination_market_overrides'))
            + (SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'order_products' AND column_name IN ('market_code', 'market_price_pct', 'market_margin_pct', 'market_choice'))
            + (SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'order_shipping' AND column_name IN ('bl_discharge_country', 'bl_discharge_port', 'bl_consignee_country', 'destination_kept_by', 'destination_kept_at', 'destination_note'))
              WHEN 13 THEN 'already done' WHEN 0 THEN 'NEEDED' ELSE 'PARTLY done - run it again' END
  UNION ALL
  SELECT '2026-12-02d',
         'Purchase price limit hidden from Procurement: permission see_purchase_limits, purchase_requirements.price_limit_inr / above_price_limit (D-441)',
         CASE (SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'purchase_requirements' AND column_name IN ('price_limit_inr', 'above_price_limit'))
            + (SELECT COUNT(*) FROM permissions WHERE permission_key = 'see_purchase_limits')
              WHEN 3 THEN 'already done' WHEN 0 THEN 'NEEDED' ELSE 'PARTLY done - run it again' END
  UNION ALL
  SELECT '2026-12-02e',
         'Report access for Prices by destination market — MD / ED (D-441)',
         -- QA R11-N01: the rows themselves are checked in docs/checks/check_data_after_migrations.sql (this one must not name a table that an
         -- earlier pending migration creates).
         IF((SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'role_report_access') = 1,
            'RUN IT (safe to run again; confirm with check_data_after_migrations.sql)', 'NEEDED')
  UNION ALL
  SELECT '2026-12-04l',
         'Buyer payments Finance only: Sales roles lose view_buyer_payments and manage_payments (D-497)',
         IF((SELECT COUNT(*) FROM role_permissions rp JOIN roles r ON r.id = rp.role_id JOIN permissions p ON p.id = rp.permission_id
              WHERE r.name IN ('Export Executive', 'Sales/Export Manager', 'Sales Director') AND p.permission_key IN ('view_buyer_payments', 'manage_payments')) = 0,
            'already done', 'NEEDED')
  UNION ALL
  SELECT '2026-12-04k',
         'Buyer invoices (CI, FDN) get their own permission view_buyer_invoices — not Sales (D-496)',
         IF((SELECT COUNT(*) FROM permissions WHERE permission_key = 'view_buyer_invoices') = 1, 'already done', 'NEEDED')
  UNION ALL
  SELECT '2026-12-04j',
         'E-mails by department: the four mailbox settings mailbox_sales / _accounts / _purchase / _logistics (D-496)',
         IF((SELECT COUNT(*) FROM company_settings WHERE setting_key IN ('mailbox_sales','mailbox_accounts','mailbox_purchase','mailbox_logistics')) = 4,
            'already done', 'NEEDED')
  UNION ALL
  SELECT '2026-12-04i',
         'Optional buyer e-mail on each associate buyer link: associate_invitations.buyer_email (D-485)',
         IF((SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'associate_invitations' AND column_name = 'buyer_email') = 1,
            'already done', 'NEEDED')
  UNION ALL
  SELECT '2026-12-04h',
         'Copy of the agreement signed by both: PDF, photo or Word (D-477)',
         IF((SELECT COUNT(*) FROM file_upload_contexts WHERE context_key = 'associate_agreement' AND allowed_extensions LIKE '%docx%') = 1,
            'already done', 'NEEDED')
  UNION ALL
  SELECT '2026-12-04g',
         'Every associate agreement signed by both is kept: associate_agreement_finals (D-476)',
         IF((SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'associate_agreement_finals') = 1,
            'already done', 'NEEDED')
  UNION ALL
  SELECT '2026-12-04f',
         'Associate notices up to 1,000 characters: associate_events.message VARCHAR(1000) (D-470)',
         IF((SELECT character_maximum_length FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'associate_events' AND column_name = 'message') >= 1000,
            'already done', 'NEEDED')
  UNION ALL
  SELECT '2026-12-04e',
         'No code for buyers on the quotation form, remembered devices for buyers and associates: client_intake_submissions confirm/staff-check columns, outside_remembered_devices, setting login_remember_device_outside_days (D-463)',
         CASE (SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'client_intake_submissions' AND column_name IN ('email_confirm_token_hash', 'confirm_sent_count', 'confirm_sent_at', 'email_changed_by_associate', 'staff_checked_by', 'staff_checked_at', 'staff_check_note'))
            + (SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'outside_remembered_devices')
            + (SELECT COUNT(*) FROM company_settings WHERE setting_key = 'login_remember_device_outside_days')
              WHEN 9 THEN 'already done' WHEN 0 THEN 'NEEDED' ELSE 'PARTLY done - run it again' END
  UNION ALL
  SELECT '2026-12-04d',
         'Associate registration asks for the full address: associate_registrations.address (D-461)',
         IF((SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'associate_registrations' AND column_name = 'address') = 1,
            'already done', 'NEEDED')
  UNION ALL
  SELECT '2026-12-04c',
         'Agreement sent to the associate portal for signing: associate_agreement_documents.file_id / sent_to_portal_at (D-459)',
         CASE (SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'associate_agreement_documents' AND column_name IN ('file_id', 'sent_to_portal_at'))
              WHEN 2 THEN 'already done' WHEN 0 THEN 'NEEDED' ELSE 'PARTLY done - run it again' END
  UNION ALL
  SELECT '2026-12-04b',
         'An associate removes his own Pending document: associate_documents.status ''removed'' and removed_at (D-458)',
         CASE (SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'associate_documents' AND column_name = 'removed_at')
            + (SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'associate_documents' AND column_name = 'status' AND COLUMN_TYPE LIKE '%removed%')
              WHEN 2 THEN 'already done' WHEN 0 THEN 'NEEDED' ELSE 'PARTLY done - run it again' END
  UNION ALL
  SELECT '2026-12-04a',
         'Video KYC recorded by the associate: associates.video_kyc_code / video_kyc_code_until, upload context associate_video_self (D-456)',
         CASE (SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'associates' AND column_name IN ('video_kyc_code', 'video_kyc_code_until'))
            + (SELECT COUNT(*) FROM file_upload_contexts WHERE context_key = 'associate_video_self')
              WHEN 3 THEN 'already done' WHEN 0 THEN 'NEEDED' ELSE 'PARTLY done - run it again' END
  UNION ALL
  SELECT '2026-12-03b',
         'Associate agreement generator: associate_agreement_documents, company settings cin and agreement_place, four Reference Library templates (D-451)',
         CASE (SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'associate_agreement_documents')
            + (SELECT COUNT(*) FROM company_settings WHERE setting_key IN ('cin', 'agreement_place'))
            + (SELECT COUNT(*) FROM reference_library_documents WHERE file_path LIKE '%associate_agreement_template_wet.docx' OR file_path LIKE '%associate_agreement_option2_template%' OR file_path LIKE '%associate_agreement_addendum_template_wet.docx')
              WHEN 7 THEN 'already done' WHEN 0 THEN 'NEEDED' ELSE 'PARTLY done - run it again' END
  UNION ALL
  SELECT '2026-12-03a',
         'Associate commission Option 2 (per-client rate card): associate_agreement_periods, associate_client_rates, associates.ended_for_cause_on, rate_card mode, settings (D-450 / D-454)',
         CASE (SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name IN ('associate_agreement_periods', 'associate_client_rates'))
            + (SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'associates' AND column_name = 'ended_for_cause_on')
            + (SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'associates' AND column_name = 'commission_mode' AND COLUMN_TYPE LIKE '%rate_card%')
            + (SELECT COUNT(*) FROM incentive_settings WHERE setting_key IN ('associate_default_mode', 'rc_first_pct', 'rc_repeat_pct', 'rc_earning_months', 'rc_agreement_months', 'rc_max_pct', 'rc_min_order_inr'))
              WHEN 11 THEN 'already done' WHEN 0 THEN 'NEEDED' ELSE 'PARTLY done - run it again' END
  UNION ALL
  SELECT '2026-12-02i',
         'order_cost_entries.description widened to TEXT (QA R11-N06: long associate commission descriptions)',
         IF((SELECT DATA_TYPE FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'order_cost_entries' AND column_name = 'description') = 'text',
            'already done', 'NEEDED')
  UNION ALL
  SELECT '2026-12-02h',
         'Scheduled jobs check: table job_runs (owner 2 Dec 2026)',
         IF((SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'job_runs') = 1, 'already done', 'NEEDED')
  UNION ALL
  SELECT '2026-12-02g',
         'Associate Agreement Addendum template in the Reference Library (D-445)',
         IF((SELECT COUNT(*) FROM reference_library_documents WHERE title = 'Associate Agreement — Addendum (D-440 / D-441 / D-442) (Template)') >= 1,
            'already done', 'NEEDED')
  UNION ALL
  SELECT '2026-12-02f',
         'Gulf margin 12 %, Value margin 8 %, destination_countries.secure_terms (D-443)',
         -- QA R11-N01: only information_schema here — naming a table a pending migration creates (destination_markets)
         -- would stop the whole check on a database that still needs it. The margins are listed in the second query below.
         IF((SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'destination_countries' AND column_name = 'secure_terms') = 1,
            'already done', 'NEEDED')
  -- UNION ALL
  -- SELECT '2026-12-01a', 'Example: new column orders.example_col',
  --        IF((SELECT COUNT(*) FROM information_schema.columns
  --            WHERE table_schema = DATABASE() AND table_name = 'orders' AND column_name = 'example_col') = 1,
  --           'already done', 'NEEDED')
) q;

-- The data checks that read tables created by a migration (destination_markets, role_report_access) are in
-- docs/checks/check_data_after_migrations.sql — run it only once every row above says "already done".
