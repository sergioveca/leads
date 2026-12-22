-- Dec 21, 2026 evening (Sergio: "Apply recommended"): from Dec 22, copy the SMS app. First texts on (one number per
-- seller, blocked numbers never re-texted), normal 5-35 s pause, goal pacing on, window ends 5 pm Detroit.
INSERT INTO settings (`key`, `value`) VALUES ('sms_first_enabled', '1'), ('sms_goal_pacing', '1'), ('sms_gap_min', '5'),
  ('sms_gap_max', '35'), ('sms_end', '17:00'), ('sms_one_per_lead', '1'), ('sms_skip_blocked', '1')
ON DUPLICATE KEY UPDATE `value` = VALUES(`value`);
