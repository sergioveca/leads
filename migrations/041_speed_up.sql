-- Dec 21, 2026 ~3:15 pm Detroit (Sergio: "Speed the texts all the way up, got less than 2 hours"). Follow-ups only.
-- Goal pacing off (no daily text budget: every due follow-up goes out) and the pause between texts 3-10 s.
-- Previous values: sms_goal_pacing 1, sms_gap_min 5, sms_gap_max 35.
INSERT INTO settings (`key`, `value`) VALUES ('sms_goal_pacing', '0'), ('sms_gap_min', '3'), ('sms_gap_max', '10')
ON DUPLICATE KEY UPDATE `value` = VALUES(`value`);
