-- Dec 21, 2026 (Sergio: "Ok run follow ups only today"). Carriers blocked most first texts today (DealMachine numbers
-- 20 of 50 delivered) while follow-ups went through (29 of 30). First texts off ("Send first texts" on /sms).
INSERT INTO settings (`key`, `value`) VALUES ('sms_first_enabled', '0') ON DUPLICATE KEY UPDATE `value` = VALUES(`value`);
