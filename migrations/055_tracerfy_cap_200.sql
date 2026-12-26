-- Dec 26, 2026 1:30 pm: today's 75 Tracerfy test texts delivered 70 of 74 (95%), DealMachine 95 of 96.
-- Next step of the plan Sergio asked for ("use what's already traced ... we spent money on tracerfy"): up to 200 Tracerfy first texts a day,
-- still mixed with DealMachine numbers. Lower it on /sms if blocks rise.
INSERT INTO settings (`key`, `value`) VALUES ('sms_tf_daily_max', '200') ON DUPLICATE KEY UPDATE `value` = VALUES(`value`);
