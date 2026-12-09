-- Macomb's 2027 foreclosure notice (2,910 parcels) arrived Dec 9, 2026: trace it ahead of competitors.
-- The planner picks fresh foreclosure lists first (Sms::FRESH_LIST_SQL); today's DealMachine budget is 800 credits
-- instead of the automatic ~245 (still inside the monthly cap). Applies on Dec 9 only.
INSERT INTO settings (`key`, `value`) VALUES ('sms_credits_boost', '2026-12-09:800')
ON DUPLICATE KEY UPDATE `value` = VALUES(`value`);
