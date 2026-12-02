-- 2026-12-02d — Owner decision D-441 point 7(b) (2 Dec 2026): the purchase price limit, hidden from Procurement.
--  - Permission see_purchase_limits ("See purchase limits"): sees the price limit of a purchase and approves an award above
--    it. Given to the Managing Director and the Executive Director (Admin › Roles can give it to anyone else).
--  - purchase_requirements.price_limit_inr / above_price_limit: recorded when an award is made — the highest supplier
--    price per unit that keeps the order line's market margin, and whether the award is above it.
-- The permission rows are safe to run twice (INSERT IGNORE); the columns are PLAIN ALTER (owner D-371) and come last.
-- Run docs/checks/check_all_migrations.sql first: this file's row says NEEDED until it has run.
SET NAMES utf8mb4;
INSERT IGNORE INTO permissions (permission_key, name, description, category) VALUES
  ('see_purchase_limits', 'See purchase limits', 'See the price limit of a purchase (the highest supplier price that keeps the order''s margin) beside the negotiated price, and approve an award above it. D-441: MD, ED.', 'procurement');
INSERT IGNORE INTO role_permissions (role_id, permission_id, is_enabled)
SELECT r.id, p.id, 1 FROM roles r CROSS JOIN permissions p
WHERE p.permission_key = 'see_purchase_limits' AND r.name IN ('Managing Director', 'Executive Director');
ALTER TABLE purchase_requirements ADD COLUMN price_limit_inr DECIMAL(14,2) NULL, ADD COLUMN above_price_limit TINYINT(1) NOT NULL DEFAULT 0;
