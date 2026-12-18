-- Fix for 030: sellers whose blocked text was delivered on a later retry (e.g. Dec 16 blocks re-sent Dec 17) were not
-- spam-blocked any more; put them back where they were: the step after their last delivered sequence text, due 4 days after it.
UPDATE sms_threads t
JOIN (SELECT m.phone, m.step, m.created_at FROM sms_messages m
      WHERE m.direction = 'outbound' AND m.step IS NOT NULL
        AND m.id = (SELECT MAX(x.id) FROM sms_messages x WHERE x.phone = m.phone AND x.direction = 'outbound' AND x.step IS NOT NULL)
        AND m.status IN ('delivered', 'sent')) d ON d.phone = t.phone
SET t.step = d.step + 1, t.next_at = d.created_at + INTERVAL 4 DAY
WHERE t.state = 'active' AND t.step = 0 AND t.next_at < '2026-11-02 00:00:00';
