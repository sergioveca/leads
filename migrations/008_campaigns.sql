-- Campaigns: every "Export for SMS" is saved as a named batch, so you can see who was texted and when,
-- and later exports skip numbers already texted. (docs/campaigns.md)
CREATE TABLE IF NOT EXISTS campaigns (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  client_id INT UNSIGNED NULL,
  name VARCHAR(120) NOT NULL,
  source VARCHAR(255) NOT NULL DEFAULT '',
  filters TEXT NULL,
  properties INT NOT NULL DEFAULT 0,
  numbers INT NOT NULL DEFAULT 0,
  created_by INT UNSIGNED NULL,
  created_at DATETIME NOT NULL,
  KEY idx_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS campaign_numbers (
  campaign_id INT UNSIGNED NOT NULL,
  phone VARCHAR(10) NOT NULL,
  parcel_id VARCHAR(40) NOT NULL,
  PRIMARY KEY (campaign_id, phone, parcel_id),
  KEY idx_phone (phone),
  KEY idx_parcel (parcel_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Back-fill: everything exported before Campaigns existed (the Nov 25, 2026 blasts) becomes one campaign.
INSERT INTO campaigns (name, source, properties, numbers, created_at)
SELECT 'SMS exports before Campaigns', 'Earlier "Export for SMS" downloads',
       COUNT(DISTINCT parcel_id), COUNT(DISTINCT phone), MIN(exported_at)
FROM sms_export_log
HAVING COUNT(*) > 0;

INSERT IGNORE INTO campaign_numbers (campaign_id, phone, parcel_id)
SELECT c.id, l.phone, l.parcel_id
FROM sms_export_log l
JOIN campaigns c ON c.name = 'SMS exports before Campaigns' AND c.created_by IS NULL;
