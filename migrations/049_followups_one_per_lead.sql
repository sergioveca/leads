-- Dec 22, 2026 9:45 am (Sergio: "No, i need follow ups to work too, let's figure it out"). Undo migration 048's holds.
-- Follow-ups now also go to one number per lead every 3 days (code, v1.27.9).
INSERT INTO settings (`key`, `value`) VALUES ('sms_hold_steps', '') ON DUPLICATE KEY UPDATE `value` = VALUES(`value`);
