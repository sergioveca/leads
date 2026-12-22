-- Dec 22, 2026 9:44 am (Sergio: "Let's try to come back clean"). Today's 12 spam blocks were all follow-ups
-- (9 follow-up 1, 3 follow-up 3); first texts 0 blocks. All follow-ups held so the restart sends first texts only.
-- Auto mode is not touched (Sergio presses play).
INSERT INTO settings (`key`, `value`) VALUES ('sms_hold_steps', '1,2,3,4') ON DUPLICATE KEY UPDATE `value` = VALUES(`value`);
