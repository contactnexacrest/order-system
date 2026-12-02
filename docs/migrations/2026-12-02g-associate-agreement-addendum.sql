-- 2026-12-02g — Owner decision D-445 (2 Dec 2026, confirmed twice): the Associate Agreement template is updated for
-- D-440 / D-441 / D-442, and a one-page Addendum is added to the Reference Library for associates who signed the earlier
-- template. Upload BOTH files with the code first (they replace / join the files in storage/assets/reference_library/):
--   associate_agreement_template.docx (replaced) and associate_agreement_addendum_template.docx (new).
-- No ALTER, no PREPARE (owner D-371): plain INSERT … WHERE NOT EXISTS; a second run changes nothing.
-- Run docs/checks/check_all_migrations.sql first: this file's row says NEEDED until it has run.
SET NAMES utf8mb4;
INSERT INTO reference_library_documents (title, file_path, file_original_name, file_mime_type)
SELECT 'Associate Agreement — Addendum (D-440 / D-441 / D-442) (Template)',
       '__STORAGE_BASE_PATH__/assets/reference_library/associate_agreement_addendum_template.docx',
       'Associate Agreement - Addendum (Template).docx',
       'application/vnd.openxmlformats-officedocument.wordprocessingml.document'
WHERE NOT EXISTS (SELECT 1 FROM reference_library_documents x
                   WHERE x.title = 'Associate Agreement — Addendum (D-440 / D-441 / D-442) (Template)');
