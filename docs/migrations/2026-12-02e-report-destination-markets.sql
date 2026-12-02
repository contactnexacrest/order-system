-- 2026-12-02e — Owner decision D-441 (2 Dec 2026): the report "Prices by destination market" (Reports › Management) — the
--  monthly MD / ED review. Report access (D-379): All for the Managing Director and the Executive Director roles; Admin ›
--  Roles › Reports can give it to others. Plain INSERT … WHERE NOT EXISTS (safe to run twice), no ALTER.
-- Run docs/checks/check_all_migrations.sql first: this file's row says NEEDED until it has run.
SET NAMES utf8mb4;
INSERT INTO role_report_access (role_id, report_key, level)
SELECT r.id, 'destination_markets', 'all' FROM roles r
 WHERE r.name IN ('Managing Director', 'Founder & Managing Director', 'Executive Director', 'Founder & Executive Director')
   AND NOT EXISTS (SELECT 1 FROM role_report_access x WHERE x.role_id = r.id AND x.report_key = 'destination_markets');
