<?php

declare(strict_types=1);

namespace App\Helpers;

/**
 * Owner decision D-332 (12 Nov 2026): Settings › Company shows every setting with a
 * plain-English name and a plain section title. The technical key stays only as
 * small grey text (useful when talking to support). A help sentence here replaces
 * a stored description that was written for developers; null = show the stored
 * description. A key or section not listed falls back to a readable form of its
 * name. Same wording in the Node stack (src/helpers/settingLabels.js) — the
 * parity test compares the two.
 */
final class SettingLabels
{
    /** category => section title */
    public const SECTIONS = [
        'alerts' => 'Reminders and alerts',
        'bank' => 'Company bank account',
        'capexil' => 'CAPEXIL membership (RCMC)',
        'clients' => 'Client portal',
        'company' => 'Company details',
        'compliance' => 'Export benefits and ECGC',
        'defaults' => 'Quotation defaults',
        'disputes' => 'Disputes and working days',
        'document_cleanup' => 'Document copies clean-up',
        'documents' => 'Documents',
        'formats' => 'Reference number formats',
        'lut' => 'LUT (Letter of Undertaking)',
        'mail' => 'E-mail',
        'mail_redirect' => 'E-mail copies and redirect',
        'order_defaults' => 'New order defaults',
        'orders' => 'Orders',
        'products' => 'Products and brands', // D-435
        'prospects' => 'Quick-quote prospects', // D-394
        'rbi' => 'RBI purpose codes',
        'security' => 'Security and logging in',
        'shipping' => 'Bill of Lading instructions',
        'sop_access' => 'SOP library',
        'system' => 'System',
        'tolerances' => 'Tolerances',
        'ui' => 'Screen layout',
        'workflow' => 'Signed copies',
        'zoho' => 'Zoho Mail',
        'zoho_books' => 'Zoho Books',
    ];

    /** setting_key => [label, help sentence or null] */
    public const LABELS = [
        'fdn_overdue_days_c' => ['Freight payment overdue after … days', 'Days after the date on the freight debit note (FDN) before its payment shows as overdue (calendar days). Keep it the same as the "payable within 3 Calendar Days" in the freight clause of the Quotation and Proforma.'],
        'fema_realization_alert_days' => ['FIRC / eBRC still missing: alert after … days', 'Days after a payment is marked cleared before it is flagged because its FIRC / eBRC reference is still missing (270 days = the 9-month RBI realisation period).'],
        'lut_alert_days_x' => ['LUT expiry: first alert … days before', null],
        'lut_escalation_days_y' => ['LUT expiry: tell the MD … days before', null],
        'rcmc_alert_days_a' => ['RCMC expiry: first alert … days before', null],
        'rcmc_escalation_days_b' => ['RCMC expiry: tell the MD … days before', null],
        'bank_account_no' => ['Account number', null],
        'bank_address' => ['Branch address', null],
        'bank_branch' => ['Branch name', null],
        'bank_name' => ['Bank name', null],
        'bank_pincode' => ['Branch PIN code', null],
        'ifsc' => ['IFSC code', null],
        'swift_bic' => ['SWIFT / BIC code', null],
        'rcmc_number' => ['RCMC number', 'CAPEXIL Registration-cum-Membership Certificate (RCMC) number, printed on the Certificate of Origin preparation sheet.'],
        'rcmc_valid_until' => ['RCMC valid until', 'Expiry date of the CAPEXIL RCMC certificate (renewed every year). The reminders follow the RCMC days under "Reminders and alerts".'],
        'client_impersonation_enabled' => ['Staff may "Log in as this client"', 'Off = no staff member can open a client\'s portal as that client, whatever is set on the client or the role.'],
        'client_portal_show_document_downloads' => ['Clients can download their documents', 'On (default) = clients can download the approved documents of their own orders from the portal. Off = the Documents section is hidden, unless a client\'s own setting says otherwise.'],
        'client_portal_show_order_history' => ['Clients see their full order history', 'On (default) = clients see all their orders, including completed and lost ones. Off = only active and disputed orders, unless a client\'s own setting says otherwise.'],
        'corporate_office' => ['Corporate / working office address', null],
        'cin' => ['CIN (Corporate Identity Number)', 'Corporate Identity Number (CIN), printed on associate agreements.'], // D-451
        'agreement_place' => ['Place of signing (associate agreements)', 'Place of signing printed on associate agreements.'], // D-451
        'director_name' => ['Director name (for a director signature)', 'Name of the director, used only if a document carries a director\'s signature (Quotation, Proforma and OC show the Managing Director only).'],
        'director_title' => ['Director title', null],
        'email' => ['Company e-mail address', null],
        'gstin' => ['GSTIN', null],
        'iec_pan' => ['IEC / PAN', null],
        'legal_name' => ['Legal company name', null],
        'md_name' => ['Managing Director name', null],
        'md_title' => ['Managing Director title', null],
        'phone' => ['Company phone number', null],
        'registered_office' => ['Registered office address', null],
        'benefit_deadline_days_duty_drawback' => ['Duty Drawback: claim deadline (days)', null],
        'benefit_deadline_days_other' => ['Other export schemes: claim deadline (days)', null],
        'benefit_deadline_days_rodtep' => ['RoDTEP: claim deadline (days)', null],
        'benefit_deadline_days_rosctl' => ['RoSCTL: claim deadline (days)', null],
        'ecgc_declaration_day' => ['ECGC: monthly declaration due by day', null],
        'ecgc_policy_cover_pct' => ['ECGC: cover %', null],
        'ecgc_policy_no' => ['ECGC policy number', null],
        'ecgc_policy_valid_to' => ['ECGC policy valid until', null],
        'default_currency' => ['Default quotation currency', null],
        'dispute_response_days_n' => ['Disputes: answer within … working days', 'Working days allowed to answer a buyer\'s dispute before it is escalated. Keep it the same as the "ten (10) working days" in the dispute clause printed on the Quotation, Proforma, OC and Buyer PO. Weekly days off and company holidays are not counted.'],
        'weekly_off_days' => ['Weekly days off', 'Days of the week that never count as working days, in small letters and separated by commas (e.g. sunday).'],
        'doc_cleanup_cafin_mode' => ['Old CAFIN copies', null],
        'doc_cleanup_draft_days' => ['Remove DRAFT copies after … days', null],
        'doc_cleanup_superseded_days' => ['Remove unsent superseded copies after … days', null],
        'always_show_consignee_section' => ['Always print the Consignee section', 'On = the CONSIGNEE DETAILS section prints on the Quotation, Proforma, OC, Packing List and Commercial Invoice even when the consignee is the buyer. Off = it prints only when the consignee is different.'],
        'always_show_notify_party_section' => ['Always print the Notify Party section', 'On = the NOTIFY PARTY section prints on the Proforma, Packing List and Commercial Invoice even when the notify party is the buyer. Off = it prints only when the notify party is different.'],
        'annexure_product_note' => ['Annexure A: product note', null],
        'generated_document_disclaimer_text' => ['"System-generated document" note: wording', 'The wording printed under the signature block when the "system-generated document" note is switched on.'],
        'pi_validity_days' => ['Proforma Invoice valid for … days', 'Days a Proforma Invoice stays valid from its issue date.'],
        'quotation_validity_days' => ['Quotation valid for … days', 'Days a Quotation stays valid from its issue date.'],
        // Owner decision D-394 (20 Nov 2026): quick-quote prospects — their own expiry, separate from the Quotation's validity above.
        'brand_products_need_approval' => ['New products added by brand managers need approval', 'On (default) = a product a brand manager adds waits in Approvals › New products until someone with "Approve new products" (MD, ED) approves it; until then it cannot be quoted, ordered or seen by associates. Off = it is live at once (the Audit Log still records it).'],
        'prospect_expiry_days' => ['Close a prospect\'s quotation after (days)', 'Days after a prospect is added (or kept, or reactivated) before its quotation order moves to "Did not go ahead" and the client to Deactivated, unless an order goes ahead. 7 to 365; default 60. Nothing is deleted, and a client can be activated again. Separate from "Quotation valid for … days", which prints on the Quotation.'],
        'prospect_reminder_days' => ['Remind the order\'s owner before (days)', 'Days before that date the order\'s owner gets one reminder: a notification, a line in My tasks and an e-mail. 1 to 30; default 7.'],
        'prospect_auto_close' => ['Automatic closing', 'On = on that date the daily job moves the order to "Did not go ahead" and the client to Deactivated. Off = only remind; nothing closes on its own.'],
        'revision_start_number' => ['First revision number', null],
        'show_generated_document_disclaimer' => ['Print the "system-generated document" note', 'On = documents that carry a signature or seal image show the "system-generated document" note under the signature block. Off by default.'],
        'master_tracking_ref_format' => ['Buyer inquiry reference format', null],
        'order_ref_format' => ['Order reference format', 'The pattern of order reference numbers: a daily counter, e.g. NC/SC/ORD/26/0411001.'],
        'lut_expiry_date' => ['LUT expiry date', 'The date the current LUT expires — check it against the LUT certificate.'],
        'lut_number' => ['LUT number (ARN)', null],
        'lut_valid_fy' => ['LUT financial year', null],
        'email_testing_mode' => ['Testing mode — hold e-mails to buyers and suppliers', 'On = e-mails to buyers and suppliers are held; staff and associate e-mails and every MUST e-mail still go out. Set on Settings › E-mail.'],
        'mail_approval_queue_enabled' => ['Document e-mails need a second person\'s approval', 'On (default) = every document e-mail to a buyer is approved by a second person before it goes out. Off = one staff member who can generate documents sends it directly.'],
        'mailbox_sales' => ['Sales mailbox', 'Quotation, Buyer PO, Proforma Invoice, Order Confirmation, amendments and buyer links and messages are sent from this address, buyers\' replies come back to it, and it gets a copy. A Zoho group mailbox that only Sales can read. Empty = the main address.'],
        'mailbox_accounts' => ['Accounts mailbox', 'Commercial Invoice, Final Debit Note, payment follow-ups and receipts are sent from this address, replies come back to it, and it gets a copy. Only Accounts & Finance can read it. Empty = the main address.'],
        'mailbox_purchase' => ['Purchase mailbox', 'Supplier purchase orders and supplier links are sent from this address, suppliers\' replies come back to it, and it gets a copy. Only Procurement can read it. Empty = the main address.'],
        'mailbox_logistics' => ['Logistics mailbox', 'Shipment readiness, Bill of Lading copies and shipping sheets are sent from this address, replies come back to it, and it gets a copy. Only Logistics can read it. Empty = the main address.'],
        'reply_to_email' => ['Reply-to address for customer e-mails', 'Where buyers\' replies go — a sales mailbox someone reads. Leave empty to use the company e-mail address.'],
        'mail_cc_emails' => ['Copy every e-mail to (list)', 'Extra addresses, separated by commas, copied on every e-mail except login codes and password links. Only a Super Admin can change this.'],
        'mail_default_cc_email' => ['Copy every e-mail to (one address)', 'One address copied on every e-mail except login codes and password links, besides the list above. Only a Super Admin can change this.'],
        'mail_redirect_address' => ['Send redirected e-mails to', 'While redirect is on, e-mails go to this address instead of their real recipient. If it is empty, redirected e-mails are only logged, not sent.'],
        'mail_redirect_enabled' => ['Redirect all e-mails to one address', 'On = every e-mail except login codes and password links goes to the address below instead of its real recipient (separate from Test Mode).'],
        'default_estimated_gross_weight_kg' => ['New order: gross weight (kg) to start with', null],
        'default_estimated_net_weight_kg' => ['New order: net weight (kg) to start with', null],
        'default_estimated_total_cbm' => ['New order: total CBM to start with', null],
        'lead_time_display_unit' => ['Show lead times in days or weeks', 'How the production and sailing lead times show on the order page. Only the display changes; they are always entered and kept in days.'],
        'oc_ack_auto_confirm_hours' => ['Order Confirmation: confirmed automatically after … hours', 'Hours after the Order Confirmation e-mail is sent before the order confirms itself if the buyer has not answered (48 on the live site).'],
        // Owner decision item 10a (13 Nov 2026): the per-unit large-quantity levels.
        'quantity_warning_level_sqm' => ['Large quantity: confirm a line above … SQM', 'One order line above this many SQM or M2 (about 20 containers) saves only with "I confirm this quantity" ticked; the confirmation is logged. Any line above 1,000,000 is refused in every unit. 1 to 1,000,000; default 30,000.'],
        'quantity_warning_level_sqft' => ['Large quantity: confirm a line above … SQFT', 'One order line above this many SQFT (about 20 containers) saves only with "I confirm this quantity" ticked; the confirmation is logged. Any line above 1,000,000 is refused in every unit. 1 to 1,000,000; default 300,000.'],
        'quantity_warning_level_cbm' => ['Large quantity: confirm a line above … CBM', 'One order line above this many CBM (about 20 containers) saves only with "I confirm this quantity" ticked; the confirmation is logged. Any line above 1,000,000 is refused in every unit. 1 to 1,000,000; default 500.'],
        'quantity_warning_level_ton' => ['Large quantity: confirm a line above … TON', 'One order line above this many TON or MT (about 20 containers) saves only with "I confirm this quantity" ticked; the confirmation is logged. Any line above 1,000,000 is refused in every unit. 1 to 1,000,000; default 600.'],
        'quantity_warning_level_pcs' => ['Large quantity: confirm a line above … PCS', 'One order line above this many PCS or NOS (about 20 containers) saves only with "I confirm this quantity" ticked; the confirmation is logged. Any line above 1,000,000 is refused in every unit. 1 to 1,000,000; default 600,000.'],
        'quantity_warning_level_rmt' => ['Large quantity: confirm a line above … RMT', 'One order line above this many RMT (about 20 containers) saves only with "I confirm this quantity" ticked; the confirmation is logged. Any line above 1,000,000 is refused in every unit. 1 to 1,000,000; default 60,000.'],
        'oc_ack_override_restricted' => ['Only permitted roles may record the buyer\'s OC acknowledgement', 'Off (default) = anyone who manages orders can record the buyer\'s acknowledgement of the Order Confirmation by hand. On = only roles given the "Override buyer acknowledgement" permission.'],
        'rbi_purpose_code_advance' => ['Purpose code — advance payments', null],
        'rbi_purpose_code_balance' => ['Purpose code — balance payments', null],
        'rbi_purpose_code_freight' => ['Purpose code — freight / insurance payments', null],
        'failed_login_lockout_count' => ['Lock the account after … failed logins', null],
        'lockout_duration_minutes' => ['Account stays locked for … minutes', 'How many minutes an account stays locked after too many failed logins.'],
        'login_remember_browser_days' => ['Remember an office computer for … days', 'Staff who tick "This is my own office computer" skip the e-mailed login code on that computer for this many days (0 to 90; default 7; 0 = always ask). A password change or "Forget all remembered computers" ends it.'],
        'login_remember_device_outside_days' => ['Buyers and associates: remember a device for … days', 'A buyer or an associate enters the e-mailed login code once on a device; it is then remembered for this many days (0 to 180; default 90; 0 = always ask). A password change forgets every remembered device. Staff use "Remember an office computer" instead.'],
        'password_complexity_json' => ['Password rules', null],
        'password_expiry_days' => ['Passwords expire after … days', 'Staff must change their password after this many days; 0 = never (the default, as staff log in with an e-mailed code).'],
        'password_min_length' => ['Minimum password length', null],
        'session_absolute_staff_hours' => ['Staff: log in again at least every … hours', 'Staff must log in again after this many hours, however active they are (1 to 24; default 12).'],
        'session_timeout_associate_minutes' => ['Associates: log out after … minutes idle', 'Associates are logged out of their portal after this many minutes without activity (5 to 1440; default 120 = 2 hours).'],
        'session_timeout_client_minutes' => ['Buyers: log out after … minutes idle', 'Buyers are logged out of their portal after this many minutes without activity (5 to 1440; default 120 = 2 hours).'],
        'session_timeout_staff_minutes' => ['Staff: log out after … minutes idle', 'Staff are logged out after this many minutes without activity (5 to 1440; default 240 = 4 hours). A "Stay logged in" warning shows 2 minutes before.'],
        'bl_consignee_instruction' => ['BL consignee instruction', 'Printed on every BL Instruction Sheet: the BL is made out to the company\'s order, so the buyer cannot use it until the company releases it. {company} becomes the company\'s legal name.'],
        'bl_type_instruction' => ['BL type instruction', 'Printed on every BL Instruction Sheet: an original Bill of Lading only — no Sea Waybill or Express BL, which would let the buyer collect the goods before paying the balance.'],
        'sop_library_enabled' => ['SOP library on for staff', 'Off = only the MD and Admin see the SOP library; Getting Started stays open. Set on Settings › SOP access.'],
        'storage_base_path' => ['File storage folder (for information only)', 'For information only — the app reads the real folder from the server\'s .env file, not from here.'],
        'max_bank_charges_pct' => ['Bank charges allowed (% of the amount due)', null],
        'non_usd_price_buffer_pct' => ['Price buffer for non-USD quotes (%)', 'A suggested extra margin shown (not added automatically) on quotes in a currency other than USD.'],
        'quantity_shortfall_tolerance_pct' => ['Quantity shortfall allowed (%)', null],
        'default_ui_template' => ['Default screen layout', 'The layout (Standard or Kanban Board) a user sees until they choose their own on My Account. Only active layouts can be picked.'],
        'wet_signature_required_buyer_po' => ['Buyer PO: signed copy required', 'On (default) = the Buyer PO step cannot be confirmed until the buyer\'s signed PO copy is uploaded; a reference number alone is not enough.'],
        'wet_signature_required_supplier_po' => ['Supplier PO: signed copy required', 'On (default) = the Supplier PO cannot be confirmed as signed until the supplier\'s signed copy of the current version is uploaded.'],
        'zoho_account_id' => ['Zoho Mail account ID', 'The number Zoho gives the mail account that e-mails are sent from.'],
        'zoho_accounts_domain' => ['Zoho login server', 'Zoho\'s login address for your region, e.g. accounts.zoho.in for India.'],
        'zoho_api_domain' => ['Zoho Mail server', 'Zoho Mail\'s address for the same region, e.g. mail.zoho.in.'],
        'zoho_client_id' => ['Zoho Mail client ID', 'The client ID of the "self client" in the Zoho API Console.'],
        'zoho_client_secret' => ['Zoho Mail client secret', 'The client secret of the "self client" in the Zoho API Console.'],
        'zoho_from_address' => ['Send from (Zoho mailbox)', 'The Zoho mailbox e-mails are sent from; it must be one of the account\'s verified addresses.'],
        'zoho_mail_enabled' => ['Send e-mails through Zoho Mail', 'Off by default. When off, or when Zoho fails, e-mails go out through the normal mail server.'],
        'zoho_refresh_token' => ['Zoho Mail refresh token', 'The long-lasting key from the Zoho API Console that lets the app send e-mail.'],
        'zoho_api_daily_limit' => ['Zoho calls per day (at most)', null],
        'zoho_api_minute_limit' => ['Zoho calls per minute (at most)', null],
        'zoho_books_accounts_domain' => ['Zoho Books login server', 'Zoho\'s login address for your region, e.g. accounts.zoho.in for India.'],
        'zoho_books_api_domain' => ['Zoho Books server', 'Zoho Books\' address for the same region, e.g. www.zohoapis.in.'],
        'zoho_books_client_id' => ['Zoho Books client ID', 'The client ID of the "self client" in the Zoho API Console.'],
        'zoho_books_client_secret' => ['Zoho Books client secret', 'The client secret of the "self client" in the Zoho API Console.'],
        'zoho_books_deposit_account_id' => ['Zoho Books bank account for payments received', 'The ID of the account in Zoho Books (your bank account there) that buyer payments are recorded into.'],
        'zoho_books_enabled' => ['Send accounts to Zoho Books', 'Off by default. While off, "Sync now" and the scheduled sync only note "skipped — not set up" and send nothing.'],
        'zoho_books_organization_id' => ['Zoho Books organisation ID', 'Your organisation\'s ID in Zoho Books.'],
        'zoho_books_refresh_token' => ['Zoho Books refresh token', 'The long-lasting key from the Zoho API Console that lets the app work in Zoho Books.'],
        'zoho_books_restore_checked_at' => ['Last full check of Zoho Books (set by the app)', null],
        'zoho_books_sync_start_date' => ['Zoho Books start date', 'Only invoices, debit notes, payments, bills and expenses dated on or after this day are sent to Zoho Books; earlier ones are the CA\'s opening position. Needed on the live site — without it nothing is sent.'],
        'zoho_sync_clients' => ['Send clients to Zoho Books as customers', null],
        'zoho_sync_products' => ['Send products to Zoho Books as items', null],
    ];

    /**
     * QA UI-012 (owner rule 2026-11-01, placeholders on every input): an example or
     * the expected format for each typed setting. Role addresses and placeholder
     * numbers only (no PII). A key not listed gets one from its value type
     * (placeholder()). Same list in settingLabels.js.
     */
    public const PLACEHOLDERS = [
        'prospect_expiry_days' => 'e.g. 60', // D-394
        'prospect_reminder_days' => 'e.g. 7',
        'quantity_warning_level_sqm' => 'e.g. 30000',
        'quantity_warning_level_sqft' => 'e.g. 300000',
        'quantity_warning_level_cbm' => 'e.g. 500',
        'quantity_warning_level_ton' => 'e.g. 600',
        'quantity_warning_level_pcs' => 'e.g. 600000',
        'quantity_warning_level_rmt' => 'e.g. 60000',
        'bank_account_no' => 'e.g. 001234567890',
        'bank_address' => 'e.g. Branch building, street, city, PIN',
        'bank_branch' => 'e.g. Main branch',
        'bank_name' => 'e.g. State Bank of India',
        'bank_pincode' => 'e.g. 400001',
        'ifsc' => 'e.g. SBIN0001234',
        'swift_bic' => 'e.g. SBININBB123',
        'rcmc_number' => 'e.g. RCMC/CAPEXIL/00000/2026-2027',
        'corporate_office' => 'e.g. Office no., building, street, city, PIN',
        'cin' => 'e.g. U12345KA2020PTC123456',
        'agreement_place' => 'e.g. Bengaluru, Karnataka, India',
        'registered_office' => 'e.g. Office no., building, street, city, PIN',
        'director_name' => "The director's full name, as it should print",
        'director_title' => 'e.g. Director',
        'md_name' => "The Managing Director's full name, as it should print",
        'md_title' => 'e.g. Managing Director',
        'email' => 'e.g. info@email.com',
        'phone' => 'e.g. +91-0000000000',
        'gstin' => 'e.g. 27ABCDE1234F1Z5',
        'iec_pan' => 'e.g. ABCDE1234F',
        'legal_name' => 'e.g. Company Name Private Limited',
        'ecgc_policy_no' => 'e.g. ECGC/SCR/2026/00',
        'default_currency' => 'e.g. USD',
        'weekly_off_days' => 'e.g. sunday (or saturday,sunday)',
        'annexure_product_note' => 'Type the note printed under the products in the annexure',
        'generated_document_disclaimer_text' => 'Type the disclaimer printed on generated documents',
        'master_tracking_ref_format' => 'e.g. NC/SC/{YY}/{DDMM}{NNN}',
        'order_ref_format' => 'e.g. NC/SC/ORD/{YY}/{DDMM}{NNN}',
        'lut_number' => 'e.g. AD000000000000X',
        'lut_valid_fy' => 'e.g. FY 2026-27',
        'mailbox_sales' => 'e.g. sales@email.com',
        'mailbox_accounts' => 'e.g. accounts@email.com',
        'mailbox_purchase' => 'e.g. purchase@email.com',
        'mailbox_logistics' => 'e.g. logistics@email.com',
        'reply_to_email' => 'e.g. info@email.com',
        'mail_cc_emails' => 'e.g. md@email.com, ed@email.com',
        'mail_default_cc_email' => 'e.g. admin@email.com',
        'mail_redirect_address' => 'e.g. admin@email.com',
        'password_complexity_json' => 'e.g. {"require_upper":true,"require_number":true,"require_symbol":false}',
        'bl_consignee_instruction' => 'e.g. TO ORDER OF {company}',
        'bl_type_instruction' => 'e.g. ORIGINAL NEGOTIABLE BILL OF LADING',
        'zoho_account_id' => 'e.g. 1000000000000000',
        'zoho_accounts_domain' => 'e.g. accounts.zoho.in',
        'zoho_api_domain' => 'e.g. mail.zoho.in',
        'zoho_from_address' => 'e.g. info@email.com',
        'zoho_books_accounts_domain' => 'e.g. accounts.zoho.in',
        'zoho_books_api_domain' => 'e.g. www.zohoapis.in',
        'zoho_books_deposit_account_id' => 'e.g. 1000000000000000000',
        'zoho_books_organization_id' => 'e.g. 60000000000',
        'zoho_books_restore_checked_at' => 'Set by the app, e.g. 2026-11-13 10:00:00',
    ];

    /** The placeholder of a typed setting field (UI-012). */
    public static function placeholder(string $key, ?string $valueType): string
    {
        if (isset(self::PLACEHOLDERS[$key])) {
            return self::PLACEHOLDERS[$key];
        }
        return match ((string) $valueType) {
            'number' => 'e.g., 30',
            'email' => 'e.g. info@email.com',
            'email_list' => 'e.g. md@email.com, ed@email.com',
            'json' => 'e.g. {"key": "value"}',
            default => 'Type the ' . (preg_match('/^[A-Z][a-z]/', $label = self::label($key)) ? lcfirst($label) : $label),
        };
    }

    public static function humanise(string $key): string
    {
        return ucfirst(trim(preg_replace('/\s+/', ' ', str_replace('_', ' ', $key)) ?? $key));
    }

    public static function sectionTitle(string $category): string
    {
        return self::SECTIONS[$category] ?? self::humanise($category);
    }

    public static function label(string $key): string
    {
        return self::LABELS[$key][0] ?? self::humanise($key);
    }

    /** The plain help sentence, or the stored description when there is none. */
    public static function help(string $key, ?string $storedDescription): string
    {
        return self::LABELS[$key][1] ?? (string) $storedDescription;
    }

    /**
     * The sections in the order of their plain titles (A to Z).
     * @param array<string,array<int,array<string,mixed>>> $grouped
     * @return array<string,array<int,array<string,mixed>>>
     */
    public static function sortSections(array $grouped): array
    {
        uksort($grouped, static fn (string $a, string $b): int => strcmp(strtolower(self::sectionTitle($a)), strtolower(self::sectionTitle($b))));
        return $grouped;
    }

    /**
     * Settings redesign (owner "approve all", 5 Dec 2026, mockup s2): the sections are grouped in
     * tabs (sitewide D-472 tab style). tab panel id => [tab title, categories]. A category not
     * listed here lands in "Documents & orders". Same map in settingLabels.js.
     */
    public const TABS = [
        'settings-company' => ['Company & bank', ['company', 'bank', 'capexil', 'rbi']],
        'settings-documents' => ['Documents & orders', ['documents', 'defaults', 'order_defaults', 'orders', 'formats', 'shipping', 'workflow', 'tolerances', 'disputes', 'prospects', 'products', 'system']],
        'settings-email' => ['E-mail', ['mail', 'mail_redirect']],
        'settings-security' => ['Security', ['security', 'clients']],
        'settings-zoho' => ['Zoho', ['zoho', 'zoho_books']],
        'settings-export' => ['Export & tax', ['compliance', 'lut', 'alerts']],
        'settings-layout' => ['Screen layout', ['ui']],
    ];
    public const FALLBACK_TAB = 'settings-documents';

    /** Password rules (password_complexity_json): the tick-box wording for each rule PasswordPolicyService checks. */
    public const PASSWORD_RULES = [
        'require_upper' => 'At least one capital letter (A–Z)',
        'require_number' => 'At least one number (0–9)',
        'require_symbol' => 'At least one symbol (e.g. ! @ #)',
    ];

    /**
     * The "Password rules" setting as tick-boxes instead of code text. The stored value stays the same
     * JSON object; null when it is not a plain {"rule": true/false} object (the screen then shows the text as before).
     *
     * @return list<array{rule: string, label: string, checked: bool}>|null
     */
    public static function passwordRuleFields(?string $json): ?array
    {
        $json = trim((string) $json);
        if ($json === '' || $json[0] !== '{') {
            return null;
        }
        $decoded = json_decode($json, true);
        if (!is_array($decoded)) {
            return null;
        }
        foreach ($decoded as $value) {
            if (!is_bool($value)) {
                return null;
            }
        }
        $fields = [];
        foreach (self::PASSWORD_RULES as $rule => $text) {
            $fields[] = ['rule' => $rule, 'label' => $text, 'checked' => !empty($decoded[$rule])];
        }
        foreach ($decoded as $rule => $value) {
            if (!isset(self::PASSWORD_RULES[$rule])) {
                $fields[] = ['rule' => (string) $rule, 'label' => self::humanise((string) $rule), 'checked' => $value];
            }
        }
        return $fields;
    }

    /**
     * The (already sorted) sections split into the tabs, each tab keeping the A-Z order.
     *
     * @param array<string, list<array<string, mixed>>> $grouped
     * @return list<array{id: string, title: string, sections: array<string, list<array<string, mixed>>>}>
     */
    public static function tabs(array $grouped): array
    {
        $tabOf = [];
        foreach (self::TABS as $id => [, $categories]) {
            foreach ($categories as $category) {
                $tabOf[$category] = $id;
            }
        }
        $out = [];
        foreach (self::TABS as $id => [$title]) {
            $out[$id] = ['id' => $id, 'title' => $title, 'sections' => []];
        }
        foreach ($grouped as $category => $rows) {
            $out[$tabOf[(string) $category] ?? self::FALLBACK_TAB]['sections'][$category] = $rows;
        }
        return array_values($out);
    }
}
