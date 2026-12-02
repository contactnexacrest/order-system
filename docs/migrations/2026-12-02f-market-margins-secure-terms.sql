-- 2026-12-02f — Owner decision D-443 (2 Dec 2026, "yes" on the research report "Gulf and Value market margins"):
--  - Gulf margin 12 %, Value margin 8 % (company level; the Gulf −5 % and Value −10 % then work as decided in D-441).
--  - destination_countries.secure_terms: Value prices for these countries only on secure payment terms (an LC, or the
--    balance paid before shipment); otherwise the order is priced as Standard. Ticked to start: Pakistan, Sri Lanka,
--    Egypt, Nigeria, Ethiopia, Kenya and Bangladesh (owner 2 Dec 2026: Bangladesh ticked too — ECGC B2 since Aug 2024; the MD / ED may untick it on Pricing › Destination markets › Countries).
-- The margin rows are plain UPDATEs (safe twice); the column is PLAIN ALTER (owner D-371) and comes before the UPDATE that
-- uses it — a second run stops at the ALTER with "#1060 Duplicate column name", which is harmless.
-- Run docs/checks/check_all_migrations.sql first: this file's row says NEEDED until it has run.
SET NAMES utf8mb4;
UPDATE destination_markets SET margin_pct = 12.00 WHERE code = 'gulf';
UPDATE destination_markets SET margin_pct = 8.00 WHERE code = 'value';
ALTER TABLE destination_countries ADD COLUMN secure_terms TINYINT(1) NOT NULL DEFAULT 0;
UPDATE destination_countries SET secure_terms = 1 WHERE country IN ('Pakistan', 'Sri Lanka', 'Egypt', 'Nigeria', 'Ethiopia', 'Kenya', 'Bangladesh');
