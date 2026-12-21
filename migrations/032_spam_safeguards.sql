-- Dec 21, 2026: restart after the Dec 16-18 spam blocks. No fast-pause catch-up bursts, follow-ups 150 a day at most
-- (was 500), Tracerfy numbers 75 first texts a day (defaults in Sms::DEFAULTS); all editable on /sms.
INSERT INTO settings (`key`, `value`) VALUES ('sms_allow_fast', '0') ON DUPLICATE KEY UPDATE `value` = VALUES(`value`);
INSERT INTO settings (`key`, `value`) VALUES ('sms_fu_daily_max', '150') ON DUPLICATE KEY UPDATE `value` = VALUES(`value`);
DELETE FROM settings WHERE `key` = 'sms_pace_day';
