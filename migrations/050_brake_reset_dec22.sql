-- Dec 22, 2026 10:48 am (Sergio: "reset the brake from every line ... keep an eye on it"). Clears today's brake on all
-- three lines; each counts only texts from now on. The brake itself stays on.
INSERT INTO settings (`key`, `value`) VALUES
  ('sms_brake_3135145008', CONCAT('{"day":"', DATE_FORMAT(CONVERT_TZ(UTC_TIMESTAMP(), '+00:00', '-05:00'), '%Y-%m-%d'), '","count":0,"until":0,"released":', UNIX_TIMESTAMP(), '}')),
  ('sms_brake_3139086075', CONCAT('{"day":"', DATE_FORMAT(CONVERT_TZ(UTC_TIMESTAMP(), '+00:00', '-05:00'), '%Y-%m-%d'), '","count":0,"until":0,"released":', UNIX_TIMESTAMP(), '}')),
  ('sms_brake_3139085226', CONCAT('{"day":"', DATE_FORMAT(CONVERT_TZ(UTC_TIMESTAMP(), '+00:00', '-05:00'), '%Y-%m-%d'), '","count":0,"until":0,"released":', UNIX_TIMESTAMP(), '}'))
ON DUPLICATE KEY UPDATE `value` = VALUES(`value`);
DELETE FROM settings WHERE `key` LIKE 'sms\_alert\_spam\_brake%';
