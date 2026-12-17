-- DealMachine retry before Tracerfy (v1.23.0, src/DmRetry.php): each DealMachine miss gets one more try on DealMachine
-- (cleaned address with people anchor + require_phone, then owner-name search in the mailing ZIP) before /tracerfy offers it.
ALTER TABLE properties ADD COLUMN dm_retry_at DATETIME NULL, ADD COLUMN dm_retry_found TINYINT(1) NULL, ADD KEY idx_dm_retry (dm_retry_at);
INSERT INTO settings (`key`, `value`) VALUES ('dm_retry_on', '1'), ('dm_retry_daily_credits', '300')
ON DUPLICATE KEY UPDATE `value` = `value`;
