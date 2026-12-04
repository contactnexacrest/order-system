-- 2026-12-04h — The copy of an associate agreement signed by both may be a PDF, a photo or a Word file
-- (owner 4 Dec 2026, register D-477: "this can be pdf or image or word file..etc"). Before: PDF only.
-- file_upload_contexts.associate_agreement: allowed types pdf → pdf, jpg, jpeg, png, doc, docx (size limit unchanged, 15 MB).
-- Plain UPDATE, safe to run again. No PREPARE, no information_schema (owner D-371).
-- Run docs/checks/check_all_migrations.sql first: this file's row says NEEDED until it has run.
SET NAMES utf8mb4;
UPDATE file_upload_contexts SET allowed_extensions = 'pdf,jpg,jpeg,png,doc,docx' WHERE context_key = 'associate_agreement';
