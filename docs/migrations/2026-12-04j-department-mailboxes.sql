-- 2026-12-04j — owner decision D-496 (4 Dec 2026): e-mails by department. Adds the four mailbox settings (empty until set
-- on Settings › Mail, so nothing changes until then). Plain INSERT … WHERE NOT EXISTS (owner D-371) — safe to run again.
-- Run docs/checks/check_all_migrations.sql first: this file's row says NEEDED until it has run.
SET NAMES utf8mb4;
INSERT INTO company_settings (setting_key, setting_value, value_type, category, description, is_sensitive, requires_super_admin)
  SELECT 'mailbox_sales', '', 'email', 'mail', 'Quotation, Buyer PO, Proforma Invoice, Order Confirmation, amendments and buyer links and messages are sent from this address, buyers'' replies come back to it, and it gets a copy. A Zoho group mailbox that only Sales can read. Empty = the main address (D-496).', 0, 0 FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM company_settings WHERE setting_key = 'mailbox_sales');
INSERT INTO company_settings (setting_key, setting_value, value_type, category, description, is_sensitive, requires_super_admin)
  SELECT 'mailbox_accounts', '', 'email', 'mail', 'Commercial Invoice, Final Debit Note, payment follow-ups and receipts are sent from this address, replies come back to it, and it gets a copy. Only Accounts & Finance can read it. Empty = the main address (D-496).', 0, 0 FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM company_settings WHERE setting_key = 'mailbox_accounts');
INSERT INTO company_settings (setting_key, setting_value, value_type, category, description, is_sensitive, requires_super_admin)
  SELECT 'mailbox_purchase', '', 'email', 'mail', 'Supplier purchase orders and supplier links are sent from this address, suppliers'' replies come back to it, and it gets a copy. Only Procurement can read it. Empty = the main address (D-496).', 0, 0 FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM company_settings WHERE setting_key = 'mailbox_purchase');
INSERT INTO company_settings (setting_key, setting_value, value_type, category, description, is_sensitive, requires_super_admin)
  SELECT 'mailbox_logistics', '', 'email', 'mail', 'Shipment readiness, Bill of Lading copies and shipping sheets are sent from this address, replies come back to it, and it gets a copy. Only Logistics can read it. Empty = the main address (D-496).', 0, 0 FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM company_settings WHERE setting_key = 'mailbox_logistics');
