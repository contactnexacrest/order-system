-- 2026-12-04a — Video KYC the associate records himself (owner decision D-456, 4 Dec 2026, changes D-417).
--  - associates.video_kyc_code / video_kyc_code_until: the one-time code his portal shows him (4 digits, valid 7 days);
--    he says it in the video. A new code is made after each upload or when it runs out.
--  - Upload context associate_video_self: MP4, MOV or WebM up to 50 MB, uploaded by the associate in his portal.
-- The live call recorded by staff (D-417) stays as it is; either one completes the Video KYC item.
-- PLAIN ALTER (owner D-371): a second run stops at "#1060 Duplicate column name" (harmless) — the INSERT … WHERE NOT
-- EXISTS line below it is safe to run again on its own.
-- Run docs/checks/check_all_migrations.sql first: this file's row says NEEDED until it has run.
SET NAMES utf8mb4;
ALTER TABLE associates ADD COLUMN video_kyc_code VARCHAR(6) NULL, ADD COLUMN video_kyc_code_until DATE NULL;
INSERT INTO file_upload_contexts (context_key, allowed_extensions, max_size_bytes, description)
SELECT 'associate_video_self', 'mp4,mov,webm', 52428800, 'Video KYC recorded by the associate himself (D-456) — seen by the associate and by manage_associates / manage_associate_bank only.'
WHERE NOT EXISTS (SELECT 1 FROM file_upload_contexts WHERE context_key = 'associate_video_self');
