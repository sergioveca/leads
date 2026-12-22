-- Dec 22, 2026 (Sergio: "Ok, let's turn on the spam break"). Spam brake back on; each line counts only texts from now on.
INSERT INTO settings (`key`, `value`) VALUES ('sms_brake_on', '1'),
  ('sms_brake_3135145008', CONCAT('{"day":"', DATE_FORMAT(CONVERT_TZ(UTC_TIMESTAMP(), '+00:00', '-05:00'), '%Y-%m-%d'), '","count":0,"until":0,"released":', UNIX_TIMESTAMP(), '}')),
  ('sms_brake_3139086075', CONCAT('{"day":"', DATE_FORMAT(CONVERT_TZ(UTC_TIMESTAMP(), '+00:00', '-05:00'), '%Y-%m-%d'), '","count":0,"until":0,"released":', UNIX_TIMESTAMP(), '}')),
  ('sms_brake_3139085226', CONCAT('{"day":"', DATE_FORMAT(CONVERT_TZ(UTC_TIMESTAMP(), '+00:00', '-05:00'), '%Y-%m-%d'), '","count":0,"until":0,"released":', UNIX_TIMESTAMP(), '}'))
ON DUPLICATE KEY UPDATE `value` = VALUES(`value`);
