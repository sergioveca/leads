-- Dec 21, 2026 (Sergio: "We're critically behind the goal and it stopped again, remove the spam breaks").
-- Spam brake off on all lines (checkbox on /sms turns it back on); today's brake states cleared.
INSERT INTO settings (`key`, `value`) VALUES ('sms_brake_on', '0') ON DUPLICATE KEY UPDATE `value` = VALUES(`value`);
DELETE FROM settings WHERE `key` IN ('sms_brake', 'sms_brake_3135145008', 'sms_brake_3139086075', 'sms_brake_3139085226') OR `key` LIKE 'sms\_alert\_spam\_brake%';
