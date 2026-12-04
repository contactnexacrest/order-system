-- 2026-12-04f — Associate notices up to 1,000 characters (owner 4 Dec 2026, register D-470): the "commission fixed"
-- notice for an associate abroad (rupees, exchange rate, SWIFT, who pays which bank charges) is about 700 characters
-- and was cut off at 600. associate_events.message VARCHAR(600) → VARCHAR(1000); existing rows are kept as they are.
-- Safe to run again (MODIFY to the same size changes nothing). No PREPARE, no information_schema (owner D-371).
-- Run docs/checks/check_all_migrations.sql first: this file's row says NEEDED until it has run.
SET NAMES utf8mb4;
ALTER TABLE associate_events MODIFY COLUMN message VARCHAR(1000) NOT NULL;
