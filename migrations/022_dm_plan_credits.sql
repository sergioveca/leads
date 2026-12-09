-- DealMachine Pro Classic includes 30,000 credits per billing cycle (Dec 5 -> Jan 5, 2026, read from GET /usage).
-- Leads capped itself at 20,000 per calendar month; the cap now matches the plan and counts from the real cycle start
-- (SkipTrace::syncUsage, hourly job dm_usage). The one-day Macomb boost is no longer needed: the automatic budget
-- (credits left / sending days to the cycle end) is larger.
INSERT INTO settings (`key`, `value`) VALUES ('monthly_credit_cap', '30000') ON DUPLICATE KEY UPDATE `value` = '30000';
UPDATE clients SET monthly_credit_cap = 30000 WHERE name = '4Return' AND monthly_credit_cap IS NOT NULL AND monthly_credit_cap < 30000;
DELETE FROM settings WHERE `key` = 'sms_credits_boost';
