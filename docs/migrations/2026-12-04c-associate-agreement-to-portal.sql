-- 2026-12-04c — The agreement sent to the associate's portal for signing (owner decision D-459, 4 Dec 2026, changes D-252).
--  - associate_agreement_documents.file_id: the generated copy kept when NexaCrest sends it to his portal;
--    sent_to_portal_at: when. He downloads it, signs it and uploads the signed copy; once staff accept it (with KYC
--    complete and bank details verified) he becomes Active and his code and links start working.
-- PLAIN ALTER (owner D-371): a second run stops at "#1060 Duplicate column name" (harmless).
-- Run docs/checks/check_all_migrations.sql first: this file's row says NEEDED until it has run.
SET NAMES utf8mb4;
ALTER TABLE associate_agreement_documents ADD COLUMN file_id BIGINT UNSIGNED NULL, ADD COLUMN sent_to_portal_at DATETIME NULL;
