-- Follow-ups from Leads for numbers the SMS app texted (CSV campaigns before SMS moved into Leads), docs/sms.md.
-- sms_imports: the numbers waiting to be checked against the SMS app's history (who replied, how many texts they got).
-- sms_threads.anchor_at: the date the follow-up schedule counts from for an imported thread, so the remaining
-- follow-ups keep their spacing; first_sent_at stays the real date of the first text. imported = 1 for these threads.

ALTER TABLE sms_threads
  ADD COLUMN anchor_at DATETIME NULL AFTER first_sent_at,
  ADD COLUMN imported TINYINT(1) NOT NULL DEFAULT 0 AFTER anchor_at;

CREATE TABLE IF NOT EXISTS sms_imports (
  phone VARCHAR(10) NOT NULL PRIMARY KEY,
  campaign_id INT UNSIGNED NOT NULL,
  parcel_id VARCHAR(40) NOT NULL,
  state VARCHAR(10) NOT NULL DEFAULT 'pending',       -- pending, queued, skipped
  result VARCHAR(120) NULL,
  tries INT NOT NULL DEFAULT 0,
  created_at DATETIME NOT NULL,
  checked_at DATETIME NULL,
  KEY idx_state (state, created_at),
  KEY idx_campaign (campaign_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
