-- Dec 21, 2026 (Sergio: "Raise follow ups to 500"). Follow-ups a day 150 -> 500 (field on /sms).
INSERT INTO settings (`key`, `value`) VALUES ('sms_fu_daily_max', '500') ON DUPLICATE KEY UPDATE `value` = VALUES(`value`);
