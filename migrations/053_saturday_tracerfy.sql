-- Dec 26, 2026 (Sat, Sergio: "Let's text today ... Lets use what's already traced, we spent money on tracerfy").
-- Saturdays join the sending days (9am-5pm Detroit) and Tracerfy-found numbers are texted again, at most 75 first texts a day
-- (a small batch first: on Dec 18 most spam blocks were Tracerfy numbers). Follow-up 1 stays on hold (migration 051).
INSERT INTO settings (`key`, `value`) VALUES ('sms_days', '1,2,3,4,5,6') ON DUPLICATE KEY UPDATE `value` = VALUES(`value`);
INSERT INTO settings (`key`, `value`) VALUES ('sms_tf_enabled', '1') ON DUPLICATE KEY UPDATE `value` = VALUES(`value`);
INSERT INTO settings (`key`, `value`) VALUES ('sms_tf_daily_max', '75') ON DUPLICATE KEY UPDATE `value` = VALUES(`value`);
INSERT INTO settings (`key`, `value`) VALUES ('sms_first_enabled', '1') ON DUPLICATE KEY UPDATE `value` = VALUES(`value`);
