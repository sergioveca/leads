-- Dec 22, 2026 (Sergio: "Do it"): tracing floor 50 -> 40 so the planner can trace ~5,000 more Home Detroit leads
-- (score order, best first) on DealMachine plan credits. Field "lead score to trace" on /sms.
INSERT INTO settings (`key`, `value`) VALUES ('sms_min_score', '40') ON DUPLICATE KEY UPDATE `value` = VALUES(`value`);
