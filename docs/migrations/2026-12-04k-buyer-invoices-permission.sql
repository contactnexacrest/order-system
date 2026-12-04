-- 2026-12-04k — owner decision D-496 (4 Dec 2026, "sale executive no need to see the buyer invoices OR supplier PO etc at any
-- cost"): the Commercial Invoice and Final Debit Note get their own permission "See buyer invoices", given to Finance,
-- management, auditors, CA, Logistics, Export Compliance and Merchant Trade — not to Sales. Plain INSERT … WHERE NOT EXISTS
-- (owner D-371) — safe to run again. Run docs/checks/check_all_migrations.sql first.
SET NAMES utf8mb4;
INSERT INTO permissions (permission_key, name, description, category)
  SELECT 'view_buyer_invoices', 'See buyer invoices', 'The Commercial Invoice and the Final Debit Note (and their files). D-496: Finance, management, auditors, CA, Logistics, Export Compliance, Merchant Trade — not Sales.', 'money' FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM permissions WHERE permission_key = 'view_buyer_invoices');
INSERT INTO role_permissions (role_id, permission_id, is_enabled)
  SELECT r.id, p.id, 1 FROM roles r CROSS JOIN permissions p
  WHERE p.permission_key = 'view_buyer_invoices'
    AND r.name IN ('Admin', 'Managing Director', 'Executive Director', 'Accounts Executive', 'Finance Manager', 'Finance Director',
                   'Viewer / Auditor', 'CA / Chartered Accountant', 'Logistics Executive', 'Logistics Manager', 'Logistics Director',
                   'Export Compliance Executive', 'Export Compliance Manager', 'Export Compliance Director', 'Merchant Trade Executive')
    AND NOT EXISTS (SELECT 1 FROM role_permissions x WHERE x.role_id = r.id AND x.permission_id = p.id);
UPDATE permissions SET description = 'Unit prices, FOB and order values, and the sales documents that carry them (QT, PI, OC, AMD; the CI and Debit Note need See buyer invoices, D-496). D-214: Sales, Finance, management, auditors, CA.'
  WHERE permission_key = 'view_selling_prices';
