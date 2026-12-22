-- Dec 22, 2026 ~9:30 am: follow-up 1 got 8 of 11 blocked as spam (first texts 47 of 48 delivered). Follow-up 1 is held
-- (its sellers wait in the queue) so the spam brake doesn't pause first texts. "Hold follow-ups" on /sms.
INSERT INTO settings (`key`, `value`) VALUES ('sms_hold_steps', '1') ON DUPLICATE KEY UPDATE `value` = VALUES(`value`);
