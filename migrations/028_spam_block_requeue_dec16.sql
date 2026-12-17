-- Dec 16, 2026: carriers blocked 106 texts as spam (Telnyx 40002, temporary), 104 of them follow-up #1. New wording for
-- follow-up #1, and those sellers are re-queued for the blocked step with an old due date, so the sender (follow-ups:
-- most overdue first) takes them first on Dec 17; its goal pacing spreads them over the day with the first texts.
-- Opt-outs, replies, DNC and Podio still block at send time (Sms::blocker).
INSERT INTO settings (`key`, `value`) VALUES ('sms_tpl_1', '{first_name}, Ron with Home Detroit again. I''d still like to buy {address} if you''d ever consider it. Is it still yours?')
ON DUPLICATE KEY UPDATE `value` = VALUES(`value`);

UPDATE sms_threads t
JOIN (SELECT phone, MIN(step) AS step FROM sms_messages
      WHERE direction = 'outbound' AND status = 'failed' AND error LIKE '40002%' AND step IS NOT NULL
        AND created_at >= '2026-12-16 05:00:00' AND created_at < '2026-12-17 05:00:00'
      GROUP BY phone) f ON f.phone = t.phone
SET t.state = 'active', t.step = f.step, t.stop_reason = NULL,
    t.next_at = '2026-11-01 00:00:00' + INTERVAL FLOOR(RAND() * 600) MINUTE
WHERE t.state = 'failed' AND t.stop_reason = 'delivery_failed_40002';
