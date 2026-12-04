-- 2026-12-04e — Owner decision D-463 (4 Dec 2026): no code for buyers on the quotation form, a remembered device for
-- buyers and associates, and associates able to act on a stuck client.
--  - client_intake_submissions: the one-click confirm link (token hash, how often sent, when), whether the associate
--    changed the buyer's e-mail, and the staff check that lets staff accept without the buyer's click.
--  - outside_remembered_devices: a buyer's or associate's device remembered after one e-mailed code.
--  - company_settings login_remember_device_outside_days = 90 ("Buyers and associates: remember a device for … days").
-- PLAIN ALTER (owner D-371): a second run stops at "#1060 Duplicate column name" (harmless) — the CREATE TABLE IF NOT
-- EXISTS and INSERT … WHERE NOT EXISTS lines below it are safe to run again on their own.
-- Run docs/checks/check_all_migrations.sql first: this file's row says NEEDED until it has run.
SET NAMES utf8mb4;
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
INSERT INTO company_settings (setting_key, setting_value, value_type, category, description, is_sensitive)
SELECT 'login_remember_device_outside_days', '90', 'number', 'security', 'A buyer or an associate enters the e-mailed login code once on a device; it is then remembered for this many days (0 to 180; default 90; 0 = always ask). A password change forgets every remembered device. Staff use "Remember an office computer" instead.', 0
WHERE NOT EXISTS (SELECT 1 FROM company_settings WHERE setting_key = 'login_remember_device_outside_days');
