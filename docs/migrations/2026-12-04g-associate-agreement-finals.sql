-- 2026-12-04g — Every associate agreement signed by both parties is kept (owner 4 Dec 2026, register D-476):
-- the copy NexaCrest uploads after signing (D-475) is one row here; associates.agreement_file_id still points to the
-- current one. A copy replaced by the MD / ED keeps its row with when, who and why; a later agreement (an Addendum or a
-- renewal) adds a new row and the earlier one stays as "earlier agreement". Existing signed agreements are copied in once.
-- Safe to run again: CREATE TABLE IF NOT EXISTS and INSERT … WHERE NOT EXISTS. No PREPARE, no information_schema (owner D-371).
-- Run docs/checks/check_all_migrations.sql first: this file's row says NEEDED until it has run.
SET NAMES utf8mb4;
CREATE TABLE IF NOT EXISTS associate_agreement_finals (
  id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  associate_id    BIGINT UNSIGNED NOT NULL,
  file_id         BIGINT UNSIGNED NOT NULL,
  agreement_no    VARCHAR(40) NULL,
  agreement_document_id BIGINT UNSIGNED NULL,          -- the copy made available that this signed copy closes (D-476)
  uploaded_by     BIGINT UNSIGNED NULL,
  uploaded_at     DATETIME NOT NULL,
  replaced_at     DATETIME NULL,
  replaced_by     BIGINT UNSIGNED NULL,
  replaced_reason VARCHAR(300) NULL,
  KEY idx_agreement_finals_associate (associate_id, id),
  CONSTRAINT fk_agreement_finals_associate FOREIGN KEY (associate_id) REFERENCES associates(id),
  CONSTRAINT fk_agreement_finals_file FOREIGN KEY (file_id) REFERENCES file_store(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
INSERT INTO associate_agreement_finals (associate_id, file_id, agreement_no, uploaded_by, uploaded_at)
SELECT a.id, a.agreement_file_id, NULL, f.uploaded_by, f.uploaded_at
  FROM associates a JOIN file_store f ON f.id = a.agreement_file_id
 WHERE a.agreement_file_id IS NOT NULL
   AND NOT EXISTS (SELECT 1 FROM associate_agreement_finals x WHERE x.associate_id = a.id AND x.file_id = a.agreement_file_id);
