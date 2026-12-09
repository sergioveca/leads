-- Replies that opt out in a sentence ("Stop and no thank you", "please stop texting me") before v1.20.2 only matched exact
-- STOP words: add those numbers to the opt-out list and stop their threads (same pattern as Sms::OPT_OUT_SQL).
INSERT IGNORE INTO opt_outs (value, kind, note, created_at)
SELECT m.phone, 'phone', LEFT(CONCAT('Replied ', TRIM(m.body), ' to a text'), 255), UTC_TIMESTAMP()
FROM sms_messages m
WHERE m.direction = 'inbound'
  AND LOWER(TRIM(m.body)) REGEXP '^[^a-z]*(stop|unsubscribe)([^a-z]|$)|please stop|stop (texting|messaging|contacting|sending|calling)|unsubscribe|remove (me|my number|this number)|take me off|(do ?not|don.?t|dont) (text|contact|message)|opt ?out|lose (this|my) number'
GROUP BY m.phone;

UPDATE sms_threads t JOIN opt_outs o ON o.value = t.phone AND o.kind = 'phone'
SET t.state = 'stopped', t.stop_reason = 'opt_out', t.next_at = NULL
WHERE t.state IN ('active', 'replied', 'done') AND NOT EXISTS (SELECT 1 FROM podio_pushes pp WHERE pp.phone = t.phone);
