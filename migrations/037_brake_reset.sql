-- Dec 21, 2026 (Sergio: "reset the spam break"). Migration 035 deleted the brake states, which also dropped their
-- "released" mark, so the brakes re-read the last hour's Tracerfy blocks and tripped again on all three lines.
-- Reset each line with released = now: only texts sent from now on count toward the brake.
INSERT INTO settings (`key`, `value`) VALUES
  ('sms_brake_3135145008', CONCAT('{"day":"', DATE_FORMAT(CONVERT_TZ(UTC_TIMESTAMP(), '+00:00', '-05:00'), '%Y-%m-%d'), '","count":0,"until":0,"released":', UNIX_TIMESTAMP(), '}')),
  ('sms_brake_3139086075', CONCAT('{"day":"', DATE_FORMAT(CONVERT_TZ(UTC_TIMESTAMP(), '+00:00', '-05:00'), '%Y-%m-%d'), '","count":0,"until":0,"released":', UNIX_TIMESTAMP(), '}')),
  ('sms_brake_3139085226', CONCAT('{"day":"', DATE_FORMAT(CONVERT_TZ(UTC_TIMESTAMP(), '+00:00', '-05:00'), '%Y-%m-%d'), '","count":0,"until":0,"released":', UNIX_TIMESTAMP(), '}')),
  ('sms_brake', CONCAT('{"day":"', DATE_FORMAT(CONVERT_TZ(UTC_TIMESTAMP(), '+00:00', '-05:00'), '%Y-%m-%d'), '","count":0,"until":0,"released":', UNIX_TIMESTAMP(), '}'))
ON DUPLICATE KEY UPDATE `value` = VALUES(`value`);
DELETE FROM settings WHERE `key` LIKE 'sms\_alert\_spam\_brake%';
