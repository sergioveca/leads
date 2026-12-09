-- One-off system check in Slack at 7:30 a.m. Detroit on Dec 10, 2026 (Health::morningTick), then none.
INSERT INTO settings (`key`, `value`) VALUES ('health_check_day', '2026-12-10') ON DUPLICATE KEY UPDATE `value` = '2026-12-10';
