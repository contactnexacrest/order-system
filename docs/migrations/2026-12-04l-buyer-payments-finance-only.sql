-- 2026-12-04l — owner decision D-497 (4 Dec 2026, "Finance only, sales doesn't need buyers payment"; "A, MD/ED can be the
-- second person"): the Sales roles (Export Executive, Sales/Export Manager, Sales Director) no longer see or record buyer
-- payments. Finance records; a different person clears (a second Finance person, or the MD / ED — D-076). Plain DELETE,
-- safe to run again. Run docs/checks/check_all_migrations.sql first.
SET NAMES utf8mb4;
DELETE rp FROM role_permissions rp
  JOIN roles r ON r.id = rp.role_id
  JOIN permissions p ON p.id = rp.permission_id
 WHERE r.name IN ('Export Executive', 'Sales/Export Manager', 'Sales Director')
   AND p.permission_key IN ('view_buyer_payments', 'manage_payments');
UPDATE permissions SET description = 'What the buyer has paid and still owes: the payment snapshot, the remittances and their screenshots. D-497: Finance, management, auditors, CA — not Sales.'
 WHERE permission_key = 'view_buyer_payments';

-- D-497: "Clear a buyer payment whose receipts they recorded" defaults to the MD and ED, like every self-approval rule (D-221).
INSERT INTO self_approval_rules (rule_key, role_id)
SELECT 'payment_clear', r.id FROM roles r
 WHERE r.name IN ('Managing Director', 'Executive Director')
   AND NOT EXISTS (SELECT 1 FROM self_approval_rules x WHERE x.rule_key = 'payment_clear' AND x.role_id = r.id);
