-- 2026-12-02a — Owner decision D-440 (26 Nov 2026, confirmed again 2 Dec 2026): below the associate's lowest price the
--  extra discount comes out of the associate's commission on that line (never below 0), instead of the commission being 0.
--  - New column order_products.price_approval_assoc_floor: the associate's lowest price (per unit) when the MD/ED approved
--    the line below it. Lines approved before this migration keep it empty and keep their old result (commission 0).
--  - No data is changed.
-- PLAIN ALTER (owner D-371): a second run stops with "Duplicate column name", which is harmless.
-- Run docs/checks/check_all_migrations.sql first: this file's row says NEEDED until it has run.
SET NAMES utf8mb4;
ALTER TABLE order_products ADD COLUMN price_approval_assoc_floor DECIMAL(14,4) NULL AFTER price_approval_incentive_cut;
