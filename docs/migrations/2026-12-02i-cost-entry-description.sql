-- 2026-12-02i — QA Round 11, R11-N06: order_cost_entries.description VARCHAR(255) → TEXT.
-- The associate commission cost line carries the full D-212 description; with D-440 it names every line approved below
-- the associate's lowest price, so it passed 255 characters and locking the order's incentive failed ("Data too long",
-- MySQL strict mode), stopping "Lock all ready" at that order. The data is unchanged.
-- PLAIN ALTER (owner D-371): MODIFY is safe to run twice (the second run changes nothing).
-- Run docs/checks/check_all_migrations.sql first: this file's row says NEEDED until it has run.
SET NAMES utf8mb4;
ALTER TABLE order_cost_entries MODIFY COLUMN description TEXT NULL;
