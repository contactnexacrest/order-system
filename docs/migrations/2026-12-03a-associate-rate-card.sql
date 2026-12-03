-- 2026-12-03a — Associate commission Option 2, "per-client rate card" (owner decisions D-450 and D-454, 3 Dec 2026).
--  - associates.commission_mode gains 'rate_card' (Option 2; the ladder modes stay as they are).
--  - associates.ended_for_cause_on: the day NexaCrest ended the agreement for cause (Clause 13.3) — all commission stops.
--  - associate_agreement_periods: each agreement period of an associate with its rate card (first-order %, repeat %,
--    earning months); renewals continue automatically on the same rates (D-454).
--  - associate_client_rates: each client's rate card, copied when the client is registered with the associate (it never
--    changes afterwards, except by the MD / ED / "Manage associate rules" with a reason), his first order and the last day
--    his orders earn.
--  - Company defaults (incentive_settings): new associates get Option 2; 3 % first order, 2 % repeat, 36 months, 12-month
--    agreements, highest 5 %, no minimum order for Option 2.
-- PLAIN ALTER (owner D-371): a second run stops at "#1060 Duplicate column name" (harmless) — the CREATE TABLE IF NOT
-- EXISTS and INSERT … WHERE NOT EXISTS lines below it are safe to run again on their own.
-- Run docs/checks/check_all_migrations.sql first: this file's row says NEEDED until it has run.
SET NAMES utf8mb4;
ALTER TABLE associates MODIFY COLUMN commission_mode ENUM('fixed','ladder','own_ladder','rate_card') NOT NULL DEFAULT 'ladder';
ALTER TABLE associates ADD COLUMN ended_for_cause_on DATE NULL;
CREATE TABLE IF NOT EXISTS associate_agreement_periods (
  id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  associate_id    BIGINT UNSIGNED NOT NULL,
  period_no       INT NOT NULL,
  starts_on       DATE NOT NULL,
  ends_on         DATE NOT NULL,
  first_pct       DECIMAL(7,4) NOT NULL,
  repeat_pct      DECIMAL(7,4) NOT NULL,
  earning_months  INT NOT NULL,
  source          VARCHAR(20) NOT NULL DEFAULT 'set',    -- set (by a person) / auto (renewed automatically, D-454)
  reason          VARCHAR(300) NULL,
  set_by          BIGINT UNSIGNED NULL,
  reminded_at     DATETIME NULL,                          -- the one-month reminder was sent (D-454)
  renewed_notice_at DATETIME NULL,                        -- the "renewed" notice was sent (D-454)
  created_at      TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_associate_period (associate_id, period_no),
  KEY idx_associate_period_dates (associate_id, starts_on),
  CONSTRAINT fk_agreement_period_associate FOREIGN KEY (associate_id) REFERENCES associates(id),
  CONSTRAINT fk_agreement_period_user FOREIGN KEY (set_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS associate_client_rates (
  client_id       BIGINT UNSIGNED NOT NULL PRIMARY KEY,
  associate_id    BIGINT UNSIGNED NOT NULL,
  period_id       BIGINT UNSIGNED NULL,
  first_pct       DECIMAL(7,4) NOT NULL,
  repeat_pct      DECIMAL(7,4) NOT NULL,
  earning_months  INT NOT NULL,
  first_order_id  BIGINT UNSIGNED NULL,
  first_order_on  DATE NULL,
  earns_until     DATE NULL,                              -- first order + earning months (or as changed by the MD / ED)
  status          VARCHAR(10) NOT NULL DEFAULT 'active',  -- active / removed
  reason          VARCHAR(300) NULL,                      -- why it was changed or removed (shown to the associate)
  changed_by      BIGINT UNSIGNED NULL,
  changed_at      DATETIME NULL,
  created_at      TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_client_rates_associate (associate_id),
  CONSTRAINT fk_client_rates_client FOREIGN KEY (client_id) REFERENCES clients(id),
  CONSTRAINT fk_client_rates_associate FOREIGN KEY (associate_id) REFERENCES associates(id),
  CONSTRAINT fk_client_rates_period FOREIGN KEY (period_id) REFERENCES associate_agreement_periods(id),
  CONSTRAINT fk_client_rates_user FOREIGN KEY (changed_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
INSERT INTO incentive_settings (setting_key, setting_value)
  SELECT * FROM (SELECT 'associate_default_mode' AS k, 'rate_card' AS v
    UNION ALL SELECT 'rc_first_pct', '3.00' UNION ALL SELECT 'rc_repeat_pct', '2.00'
    UNION ALL SELECT 'rc_earning_months', '36' UNION ALL SELECT 'rc_agreement_months', '12'
    UNION ALL SELECT 'rc_max_pct', '5.00' UNION ALL SELECT 'rc_min_order_inr', '0') AS d
  WHERE NOT EXISTS (SELECT 1 FROM incentive_settings s WHERE s.setting_key = d.k);
