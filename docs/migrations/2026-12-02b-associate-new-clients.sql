-- 2026-12-02b — Owner decision D-442 (2 Dec 2026): associate commission — minimum order ₹13 lakh, the highest commission %
--  allowed, and the new-clients rule from the top rate.
--  - Settings: associate_counting_threshold_inr 5,00,000 → 13,00,000 (only if still 500000; a value the MD changed stays);
--    associate_new_client_target 4; associate_new_client_reminder_months 3; associate_max_commission_pct 10.
--  - New columns on associates: new_client_target (the associate's own number; empty = brand / company), and what the
--    daily job last recorded (top_rate_state, top_rate_band_pct, top_rate_checked_on, top_rate_reminded_for).
-- PLAIN ALTER (owner D-371): a second run stops at the first ALTER with "Duplicate column name", which is harmless —
--  the settings lines come first and are safe to run twice (UPDATE … WHERE / INSERT … WHERE NOT EXISTS).
-- Run docs/checks/check_all_migrations.sql first: this file's row says NEEDED until it has run.
SET NAMES utf8mb4;
UPDATE incentive_settings SET setting_value = '1300000' WHERE setting_key = 'associate_counting_threshold_inr' AND setting_value IN ('500000', '500000.00');
INSERT INTO incentive_settings (setting_key, setting_value)
SELECT k, v FROM (
  SELECT 'associate_new_client_target' AS k, '4' AS v UNION ALL SELECT 'associate_new_client_reminder_months', '3'
  UNION ALL SELECT 'associate_max_commission_pct', '10.00') d
WHERE NOT EXISTS (SELECT 1 FROM incentive_settings s WHERE s.setting_key = d.k);
ALTER TABLE associates ADD COLUMN new_client_target INT NULL;
ALTER TABLE associates ADD COLUMN top_rate_state VARCHAR(10) NULL, ADD COLUMN top_rate_band_pct DECIMAL(6,2) NULL,
  ADD COLUMN top_rate_checked_on DATE NULL, ADD COLUMN top_rate_reminded_for DATE NULL;
