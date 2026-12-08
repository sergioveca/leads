-- SMS inside Leads for Home Detroit (docs/sms.md): Telnyx sends, webhook events, one thread per phone with the
-- day 0 / 3 / 7 / 14 sequence, and campaigns that Leads texts itself (sms_mode = 'leads') instead of a CSV export.

CREATE TABLE IF NOT EXISTS sms_threads (
  phone VARCHAR(10) NOT NULL PRIMARY KEY,
  workspace_id INT UNSIGNED NOT NULL DEFAULT 1,
  campaign_id INT UNSIGNED NULL,
  parcel_id VARCHAR(40) NULL,
  first_name VARCHAR(80) NULL,
  address VARCHAR(190) NULL,
  step TINYINT UNSIGNED NOT NULL DEFAULT 0,          -- messages of the sequence already sent (0-4)
  state VARCHAR(12) NOT NULL DEFAULT 'active',        -- active, replied, stopped, failed, done
  stop_reason VARCHAR(40) NULL,
  next_at DATETIME NULL,                              -- UTC: when the next message of the sequence is due
  first_sent_at DATETIME NULL,
  last_out_at DATETIME NULL,
  last_in_at DATETIME NULL,
  unread TINYINT(1) NOT NULL DEFAULT 0,
  created_at DATETIME NOT NULL,
  KEY idx_due (state, next_at),
  KEY idx_campaign (campaign_id),
  KEY idx_parcel (parcel_id),
  KEY idx_last_in (last_in_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS sms_messages (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  phone VARCHAR(10) NOT NULL,
  direction VARCHAR(8) NOT NULL,                      -- outbound, inbound
  body TEXT NOT NULL,
  step TINYINT UNSIGNED NULL,                         -- outbound: 0-3 = sequence message, NULL = manual reply
  status VARCHAR(24) NOT NULL,                        -- sent, delivered, failed, received, ...
  telnyx_id VARCHAR(64) NULL,
  from_number VARCHAR(20) NULL,
  error VARCHAR(255) NULL,
  campaign_id INT UNSIGNED NULL,
  user_id INT UNSIGNED NULL,
  created_at DATETIME NOT NULL,
  delivered_at DATETIME NULL,
  UNIQUE KEY uq_telnyx (telnyx_id),
  KEY idx_phone (phone, id),
  KEY idx_created (created_at),
  KEY idx_status (status, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- every Telnyx webhook, kept for the forward to sms.4-return.com (retried by the cron) and for debugging
CREATE TABLE IF NOT EXISTS sms_webhooks (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  event_id VARCHAR(64) NULL,
  event_type VARCHAR(60) NULL,
  verified TINYINT(1) NOT NULL DEFAULT 0,
  body MEDIUMTEXT NOT NULL,
  headers TEXT NULL,
  forward_status SMALLINT NULL,                       -- HTTP status from the forward, 0 = failed to connect
  forward_tries TINYINT UNSIGNED NOT NULL DEFAULT 0,
  forwarded_at DATETIME NULL,
  created_at DATETIME NOT NULL,
  KEY idx_event (event_id),
  KEY idx_forward (forwarded_at, forward_tries),
  KEY idx_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

ALTER TABLE campaigns
  ADD COLUMN sms_mode VARCHAR(8) NOT NULL DEFAULT 'csv' AFTER status,
  ADD COLUMN auto TINYINT(1) NOT NULL DEFAULT 0 AFTER sms_mode;
