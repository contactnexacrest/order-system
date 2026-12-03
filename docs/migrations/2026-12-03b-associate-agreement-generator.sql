-- 2026-12-03b — Owner decision D-451 (3 Dec 2026, confirmed twice): "Generate agreement" on the associate page — the
-- Agreement (Option 1 or Option 2) or the Addendum, NexaCrest's signature in wet ink or as printed images, Word or PDF,
-- every field filled from Company Settings and the associate's profile. With D-452 / D-453 / D-454 wording.
--  - associate_agreement_documents: every generated copy (who, when, which choices) and its agreement number
--    ("<brand code>/ASA/<year>/<nnn>", next in the series; the same associate keeps his number when it is generated again).
--  - Company Settings: cin and agreement_place (printed on the agreement). Enter the real CIN in Admin › Settings.
--  - Reference Library: the four new templates. Upload ALL SIX files with the code first (they replace / join the files in
--    storage/assets/reference_library/): associate_agreement_template.docx (replaced), associate_agreement_template_wet.docx,
--    associate_agreement_option2_template.docx, associate_agreement_option2_template_wet.docx,
--    associate_agreement_addendum_template.docx (replaced), associate_agreement_addendum_template_wet.docx.
-- No ALTER, no PREPARE (owner D-371): CREATE TABLE IF NOT EXISTS and INSERT … WHERE NOT EXISTS; a second run changes nothing.
-- Run docs/checks/check_all_migrations.sql first: this file's row says NEEDED until it has run.
SET NAMES utf8mb4;
CREATE TABLE IF NOT EXISTS associate_agreement_documents (
  id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  associate_id    BIGINT UNSIGNED NOT NULL,
  kind            VARCHAR(10) NOT NULL,                 -- agreement / addendum
  option_no       TINYINT NOT NULL,                     -- 1 = the ladder, 2 = the per-client rate card
  signature       VARCHAR(10) NOT NULL,                 -- wet / images
  file_format     VARCHAR(5) NOT NULL,                  -- docx / pdf
  agreement_no    VARCHAR(40) NOT NULL,
  effective_on    DATE NOT NULL,
  generated_by    BIGINT UNSIGNED NULL,
  generated_at    TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_agreement_docs_associate (associate_id, kind),
  KEY idx_agreement_docs_no (agreement_no),
  CONSTRAINT fk_agreement_docs_associate FOREIGN KEY (associate_id) REFERENCES associates(id),
  CONSTRAINT fk_agreement_docs_user FOREIGN KEY (generated_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
INSERT INTO company_settings (setting_key, setting_value, value_type, category, description, is_sensitive)
  SELECT * FROM (SELECT 'cin' AS k, 'U00000KA0000PTC000000' AS v, 'string' AS t, 'company' AS c, 'Corporate Identity Number (CIN), printed on associate agreements (D-451).' AS d, 0 AS s
    UNION ALL SELECT 'agreement_place', 'Bengaluru, Karnataka, India', 'string', 'company', 'Place of signing printed on associate agreements (D-451).', 0) AS x
  WHERE NOT EXISTS (SELECT 1 FROM company_settings cs WHERE cs.setting_key = x.k);
INSERT INTO reference_library_documents (title, file_path, file_original_name, file_mime_type)
  SELECT * FROM (
    SELECT 'Associate Agreement — wet ink (Template)' AS t, '__STORAGE_BASE_PATH__/assets/reference_library/associate_agreement_template_wet.docx' AS p, 'Associate Agreement - wet ink (Template).docx' AS n, 'application/vnd.openxmlformats-officedocument.wordprocessingml.document' AS m
    UNION ALL SELECT 'Associate Agreement — Option 2, per-client rate card (Template)', '__STORAGE_BASE_PATH__/assets/reference_library/associate_agreement_option2_template.docx', 'Associate Agreement - Option 2 (Template).docx', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'
    UNION ALL SELECT 'Associate Agreement — Option 2, per-client rate card, wet ink (Template)', '__STORAGE_BASE_PATH__/assets/reference_library/associate_agreement_option2_template_wet.docx', 'Associate Agreement - Option 2 - wet ink (Template).docx', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'
    UNION ALL SELECT 'Associate Agreement — Addendum, wet ink (Template)', '__STORAGE_BASE_PATH__/assets/reference_library/associate_agreement_addendum_template_wet.docx', 'Associate Agreement - Addendum - wet ink (Template).docx', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'
  ) AS x
  WHERE NOT EXISTS (SELECT 1 FROM reference_library_documents r WHERE r.title = x.t);
