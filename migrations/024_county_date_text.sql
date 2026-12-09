-- Text 5 (final county-date text): leads that already got all 4 texts, never answered, and still have a tax foreclosure
-- date ahead (any county list) get it too. Due 21 days after their first text, but not before tomorrow 9 a.m. Detroit
-- (today's room goes to first texts). Replies, STOP, DNC, opt-outs and Podio are checked again at send time.
UPDATE sms_threads t
SET t.state = 'active', t.stop_reason = NULL,
    t.next_at = GREATEST(COALESCE(t.anchor_at, t.first_sent_at) + INTERVAL 21 DAY, '2026-12-10 14:00:00')
WHERE t.state = 'done' AND t.step = 4 AND t.last_in_at IS NULL
  AND EXISTS (SELECT 1 FROM signals s WHERE s.parcel_id = t.parcel_id AND s.type = 'tax_forfeiture' AND s.active = 1
              AND s.event_date > CURDATE() + INTERVAL 2 DAY);
