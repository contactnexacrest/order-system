-- Read-only. Data checks that read tables created by a migration (QA R11-N01). Run it ONLY after
-- docs/checks/check_all_migrations.sql shows 2026-11-15b and 2026-12-02c as "already done". Before that, phpMyAdmin
-- stops with "#1146 Table … doesn't exist" — that only means those migrations are still NEEDED, nothing is broken.
SELECT '2026-12-02e' AS `Migration`, 'Report access rows for Prices by destination market (MD / ED)' AS `What it checks`,
       IF((SELECT COUNT(*) FROM role_report_access WHERE report_key = 'destination_markets') >= 1, 'already done', 'NEEDED') AS `Status`
UNION ALL
SELECT '2026-12-02f', 'Gulf margin 12 %, Value margin 8 % (D-443)',
       IF((SELECT COUNT(*) FROM destination_markets WHERE (code = 'gulf' AND margin_pct = 12.00) OR (code = 'value' AND margin_pct = 8.00)) = 2,
          'already done', 'NEEDED');
