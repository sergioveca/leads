-- Dec 21, 2026 (Sergio): DealMachine numbers only today, first texts and follow-ups. Tracerfy numbers delivered 42%
-- (38 of the day's 40 spam blocks); their sellers wait in the queue. The spam brakes those blocks tripped on all three
-- lines are cleared so DealMachine texts resume now.
INSERT INTO settings (`key`, `value`) VALUES ('sms_tf_enabled', '0') ON DUPLICATE KEY UPDATE `value` = VALUES(`value`);
DELETE FROM settings WHERE `key` LIKE 'sms\_brake%' OR `key` LIKE 'sms\_alert\_spam\_brake%';
