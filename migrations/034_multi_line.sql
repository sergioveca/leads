-- Multi-line texting (v1.25.0, Dec 21, 2026): Home Detroit sends from three numbers on the HomeDetroit_ACQ profile and
-- 10DLC campaign. Each seller stays on one number (sms_threads.from_number); existing sellers keep the number that
-- last texted them; new sellers go to the number with the fewest texts today. Same total volume (goal pacing).
ALTER TABLE sms_threads ADD COLUMN from_number VARCHAR(20) NULL AFTER address;

UPDATE sms_threads t
SET t.from_number = (SELECT m.from_number FROM sms_messages m WHERE m.phone = t.phone AND m.direction = 'outbound'
                     AND m.from_number IS NOT NULL AND m.from_number <> '' ORDER BY m.id DESC LIMIT 1);

INSERT INTO settings (`key`, `value`) VALUES ('sms_from_numbers', '+13135145008,+13139086075,+13139085226')
ON DUPLICATE KEY UPDATE `value` = VALUES(`value`);
