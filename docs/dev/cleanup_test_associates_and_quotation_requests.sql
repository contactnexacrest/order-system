-- =====================================================================================================================
-- DEV / TEST SITE ONLY — never run on the live site.
-- Removes the associates, associate registrations / links and buyer quotation requests created on or after @since,
-- so the same e-mail addresses can be used again for testing (owner request, 4 Dec 2026).
--
-- Works with or without Test Mode: it picks the data by date (@since), not by the Test Mode flag.
-- What it does NOT remove: clients that were already accepted from a request (they are unlinked from the associate
-- instead — to remove them too, see STEP 5 at the end), orders, brands, settings, the Audit Log.
--
-- HOW TO RUN (phpMyAdmin, on the dev database):
--   1. Set @since below to the first day of your test data (e.g. '2026-12-04 00:00:00').
--   2. Run the whole file once with @confirm = 'NO' — it only shows what it WOULD remove (STEP 1).
--   3. If the list is right, change @confirm to 'YES-DEV-ONLY' and run the whole file again.
-- Every DELETE / UPDATE below also checks @confirm, so nothing changes unless it is 'YES-DEV-ONLY'.
-- MySQL 5.7-safe: no CTEs, no window functions, no PREPARE. Works whichever of the 2026-12-04 migrations have run.
-- Safe to run again: a second run removes whatever an interrupted first run left.
-- =====================================================================================================================
SET NAMES utf8mb4;
SET @since   = '2026-12-04 00:00:00';
SET @confirm = 'NO';   -- change to 'YES-DEV-ONLY' to really delete

-- The associates in scope.
DROP TEMPORARY TABLE IF EXISTS tmp_cleanup_associates;
CREATE TEMPORARY TABLE tmp_cleanup_associates (id BIGINT UNSIGNED PRIMARY KEY);
INSERT INTO tmp_cleanup_associates (id) SELECT id FROM associates WHERE created_at >= @since;

-- ---------------------------------------------------------------- STEP 1: what will be removed (always shown)
SELECT 'Associates' AS what, COUNT(*) AS how_many, GROUP_CONCAT(CONCAT(a.name, ' <', IFNULL(a.email, '-'), '>') SEPARATOR ' | ') AS which
  FROM associates a JOIN tmp_cleanup_associates t ON t.id = a.id
UNION ALL
SELECT 'Associate registrations', COUNT(*), GROUP_CONCAT(CONCAT(name, ' <', email, '>') SEPARATOR ' | ')
  FROM associate_registrations WHERE created_at >= @since
UNION ALL
SELECT 'Quotation requests (not yet accepted)', COUNT(*), GROUP_CONCAT(CONCAT(company_legal_name, ' <', IFNULL(email, '-'), '>') SEPARATOR ' | ')
  FROM client_intake_submissions WHERE submitted_at >= @since AND status <> 'converted';
SELECT 'Clients already accepted from these associates (only unlinked, see STEP 5)' AS what, COUNT(*) AS how_many, GROUP_CONCAT(company_legal_name SEPARATOR ' | ') AS which
  FROM clients WHERE associate_id IN (SELECT id FROM tmp_cleanup_associates);

-- ---------------------------------------------------------------- STEP 2: rows that belong to those associates
UPDATE order_products SET price_request_id = NULL
 WHERE @confirm = 'YES-DEV-ONLY' AND price_request_id IN (SELECT id FROM price_requests WHERE associate_id IN (SELECT id FROM tmp_cleanup_associates));
UPDATE associate_payment_advices SET supersedes_id = NULL
 WHERE @confirm = 'YES-DEV-ONLY' AND associate_id IN (SELECT id FROM tmp_cleanup_associates);
DELETE FROM associate_payment_advices    WHERE @confirm = 'YES-DEV-ONLY' AND associate_id IN (SELECT id FROM tmp_cleanup_associates);
DELETE FROM associate_client_rates       WHERE @confirm = 'YES-DEV-ONLY' AND associate_id IN (SELECT id FROM tmp_cleanup_associates);
DELETE FROM associate_agreement_periods  WHERE @confirm = 'YES-DEV-ONLY' AND associate_id IN (SELECT id FROM tmp_cleanup_associates);
DELETE FROM associate_agreement_documents WHERE @confirm = 'YES-DEV-ONLY' AND associate_id IN (SELECT id FROM tmp_cleanup_associates);
DELETE FROM associate_access_features    WHERE @confirm = 'YES-DEV-ONLY' AND associate_id IN (SELECT id FROM tmp_cleanup_associates);
DELETE FROM associate_access_log         WHERE @confirm = 'YES-DEV-ONLY' AND associate_id IN (SELECT id FROM tmp_cleanup_associates);
DELETE FROM associate_bank_accounts      WHERE @confirm = 'YES-DEV-ONLY' AND associate_id IN (SELECT id FROM tmp_cleanup_associates);
DELETE FROM associate_codes              WHERE @confirm = 'YES-DEV-ONLY' AND associate_id IN (SELECT id FROM tmp_cleanup_associates);
DELETE FROM associate_documents          WHERE @confirm = 'YES-DEV-ONLY' AND associate_id IN (SELECT id FROM tmp_cleanup_associates);
DELETE FROM associate_events             WHERE @confirm = 'YES-DEV-ONLY' AND associate_id IN (SELECT id FROM tmp_cleanup_associates);
DELETE FROM associate_invitations        WHERE @confirm = 'YES-DEV-ONLY' AND associate_id IN (SELECT id FROM tmp_cleanup_associates);
DELETE FROM associate_ladder_steps       WHERE @confirm = 'YES-DEV-ONLY' AND associate_id IN (SELECT id FROM tmp_cleanup_associates);
DELETE FROM associate_messages           WHERE @confirm = 'YES-DEV-ONLY' AND associate_id IN (SELECT id FROM tmp_cleanup_associates);
DELETE FROM associate_price_access       WHERE @confirm = 'YES-DEV-ONLY' AND associate_id IN (SELECT id FROM tmp_cleanup_associates);
DELETE FROM associate_tokens             WHERE @confirm = 'YES-DEV-ONLY' AND associate_id IN (SELECT id FROM tmp_cleanup_associates);
DELETE FROM price_requests               WHERE @confirm = 'YES-DEV-ONLY' AND associate_id IN (SELECT id FROM tmp_cleanup_associates);
DELETE FROM order_incentives             WHERE @confirm = 'YES-DEV-ONLY' AND associate_id IN (SELECT id FROM tmp_cleanup_associates);
DELETE FROM incentive_payouts            WHERE @confirm = 'YES-DEV-ONLY' AND associate_id IN (SELECT id FROM tmp_cleanup_associates);
-- (Remembered devices of a deleted associate are left: they can never sign anyone in, and the table only exists after migration 2026-12-04e.)

-- ---------------------------------------------------------------- STEP 3: unlink what stays, then remove the associates
UPDATE clients                   SET associate_id = NULL WHERE @confirm = 'YES-DEV-ONLY' AND associate_id IN (SELECT id FROM tmp_cleanup_associates);
UPDATE orders                    SET associate_id = NULL WHERE @confirm = 'YES-DEV-ONLY' AND associate_id IN (SELECT id FROM tmp_cleanup_associates);
UPDATE client_intake_submissions SET associate_id = NULL WHERE @confirm = 'YES-DEV-ONLY' AND associate_id IN (SELECT id FROM tmp_cleanup_associates);
UPDATE associate_registrations   SET associate_id = NULL WHERE @confirm = 'YES-DEV-ONLY' AND associate_id IN (SELECT id FROM tmp_cleanup_associates);
DELETE FROM associates WHERE @confirm = 'YES-DEV-ONLY' AND id IN (SELECT id FROM tmp_cleanup_associates);

-- ---------------------------------------------------------------- STEP 4: registrations, registration links, quotation requests
DELETE FROM associate_registrations      WHERE @confirm = 'YES-DEV-ONLY' AND created_at >= @since;
DELETE FROM associate_registration_links WHERE @confirm = 'YES-DEV-ONLY' AND created_at >= @since
   AND id NOT IN (SELECT link_id FROM (SELECT link_id FROM associate_registrations) AS still_used);
UPDATE associate_invitations SET submission_id = NULL
 WHERE @confirm = 'YES-DEV-ONLY' AND submission_id IN (SELECT id FROM (SELECT id FROM client_intake_submissions WHERE submitted_at >= @since AND status <> 'converted') AS gone);
DELETE FROM client_intake_submissions WHERE @confirm = 'YES-DEV-ONLY' AND submitted_at >= @since AND status <> 'converted';

-- ---------------------------------------------------------------- STEP 5 (optional): clients already accepted from those requests
-- Clients are removed with the app's own Test Mode clean-up, which also removes their orders and files correctly:
--   a) uncomment and run the UPDATE below (it marks the clients created on or after @since as test data), then
--   b) Admin › Settings › Test Mode › "Clear all test data".
-- UPDATE clients SET is_test_data = 1 WHERE @confirm = 'YES-DEV-ONLY' AND created_at >= @since;

DROP TEMPORARY TABLE IF EXISTS tmp_cleanup_associates;
SELECT IF(@confirm = 'YES-DEV-ONLY', 'Done — test associates and quotation requests removed.', 'Preview only — nothing changed. Set @confirm = ''YES-DEV-ONLY'' to remove them.') AS result;
