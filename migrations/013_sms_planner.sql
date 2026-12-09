-- SMS planner (docs/sms.md, v1.16.0): every sending day Leads decides how to reach the daily Podio-lead goal.
-- sms_plans: the day's decision, recomputed every cron run (goal, expected leads, capacity, pace, credits, why short).
-- sms_imports.texts / reply_step: what the SMS app's history says about each past-campaign number (texts it got
-- before replying, and the step it replied to), so follow-up yields are measured from real data.

CREATE TABLE IF NOT EXISTS sms_plans (
  day DATE NOT NULL PRIMARY KEY,
  goal INT NOT NULL,
  expected DECIMAL(7,2) NOT NULL DEFAULT 0,
  expected_sent DECIMAL(7,2) NOT NULL DEFAULT 0,
  capacity INT NOT NULL DEFAULT 0,
  pace VARCHAR(8) NOT NULL DEFAULT 'normal',
  credits_budget INT NOT NULL DEFAULT 0,
  credits_spent INT NOT NULL DEFAULT 0,
  short_reason VARCHAR(255) NULL,
  detail TEXT NULL,
  created_at DATETIME NOT NULL,
  updated_at DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

ALTER TABLE sms_imports
  ADD COLUMN texts TINYINT UNSIGNED NULL AFTER result,
  ADD COLUMN reply_step TINYINT UNSIGNED NULL AFTER texts;

-- the fixed knobs the planner replaces
DELETE FROM settings WHERE `key` IN ('sms_ramp', 'sms_new_min', 'sms_new_max', 'sms_auto_approval', 'sms_plan_hour', 'sms_max_per_run', 'sms_pace',
  'sms_auto_built', 'sms_auto_notified', 'sms_auto_target', 'sms_auto_topups');
UPDATE settings SET `value` = '2000' WHERE `key` = 'sms_daily_cap';
