-- 2026-12-04d — The associate registration form asks for the full address (owner 4 Dec 2026, register D-461): it is needed
-- for his agreement. associate_registrations.address (NULL for registrations sent before this change); copied to
-- associates.address when the registration is accepted.
-- PLAIN ALTER (owner D-371): a second run stops at "#1060 Duplicate column name" (harmless).
-- Run docs/checks/check_all_migrations.sql first: this file's row says NEEDED until it has run.
SET NAMES utf8mb4;
ALTER TABLE associate_registrations ADD COLUMN address VARCHAR(1000) NULL;
