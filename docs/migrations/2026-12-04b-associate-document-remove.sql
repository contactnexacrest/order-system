-- 2026-12-04b — An associate removes his own document while it is still Pending (owner 4 Dec 2026, register D-458).
--  - associate_documents.status gains 'removed'; associate_documents.removed_at records when. The file is kept (D-260)
--    and the Audit Log records who removed it; a removed document is no longer listed.
-- PLAIN ALTER (owner D-371): a second run stops at "#1060 Duplicate column name" (harmless).
-- Run docs/checks/check_all_migrations.sql first: this file's row says NEEDED until it has run.
SET NAMES utf8mb4;
ALTER TABLE associate_documents MODIFY COLUMN status ENUM('received','accepted','rejected','removed') NOT NULL DEFAULT 'received';
ALTER TABLE associate_documents ADD COLUMN removed_at DATETIME NULL;
