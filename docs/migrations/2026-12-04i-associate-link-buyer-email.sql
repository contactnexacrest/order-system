-- 2026-12-04i — PLAIN ALTER (owner D-371). An associate may give the buyer's e-mail with each buyer link, for NexaCrest
-- only (owner 4 Dec 2026, register D-485: "can't we ask for email id for client?"; mockups approved). Never e-mailed
-- automatically (D-480); the buyer still registers with their own details (D-217).
-- associate_invitations.buyer_email VARCHAR(255) NULL. A second run stops with "#1060 Duplicate column name" — harmless.
-- Run docs/checks/check_all_migrations.sql first: this file's row says NEEDED until it has run.
SET NAMES utf8mb4;
ALTER TABLE associate_invitations ADD COLUMN buyer_email VARCHAR(255) NULL AFTER country;
