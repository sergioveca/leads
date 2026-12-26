-- Dec 26, 2026 (Sat, Sergio picked "Hold 2 and 3 today"): follow-ups 1-3 wait so their spam blocks can't trip the brake
-- and stop first texts. Release on /sms (untick "Hold follow-ups") or with a later migration.
INSERT INTO settings (`key`, `value`) VALUES ('sms_hold_steps', '1,2,3') ON DUPLICATE KEY UPDATE `value` = VALUES(`value`);
