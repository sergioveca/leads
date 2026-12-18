-- Dec 18, 2026 (Sergio): every seller whose text was blocked as spam (Telnyx 40002) Dec 11-18 gets the new first text
-- (sms_tpl_0, changed by Sergio on /sms) and the sequence starts over. Old due date, so the sender takes them first among
-- due texts; goal pacing still spreads them. Opt-outs, replies, DNC and Podio still block at send time (Sms::blocker).
UPDATE sms_threads t
JOIN (SELECT DISTINCT phone FROM sms_messages
      WHERE direction = 'outbound' AND status = 'failed' AND error LIKE '40002%' AND created_at >= '2026-12-11 05:00:00') f ON f.phone = t.phone
SET t.state = 'active', t.step = 0, t.stop_reason = NULL,
    t.next_at = '2026-11-01 00:00:00' + INTERVAL FLOOR(RAND() * 600) MINUTE
WHERE t.state IN ('failed', 'active')
  AND NOT EXISTS (SELECT 1 FROM sms_messages i WHERE i.phone = t.phone AND i.direction = 'inbound');
