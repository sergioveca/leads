-- Draft campaigns: collect leads from several lists into one campaign, skip trace the ones that need it,
-- then export the SMS CSV once (docs/campaigns.md). Existing campaigns are already sent.
ALTER TABLE campaigns
  ADD COLUMN status VARCHAR(10) NOT NULL DEFAULT 'sent' AFTER name,
  ADD COLUMN sent_at DATETIME NULL AFTER created_at;

UPDATE campaigns SET sent_at = created_at WHERE sent_at IS NULL;

-- the leads added to a campaign (traced or not); campaign_numbers stays the record of what was texted
CREATE TABLE IF NOT EXISTS campaign_leads (
  campaign_id INT UNSIGNED NOT NULL,
  parcel_id VARCHAR(40) NOT NULL,
  added_by INT UNSIGNED NULL,
  added_at DATETIME NOT NULL,
  PRIMARY KEY (campaign_id, parcel_id),
  KEY idx_parcel (parcel_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
