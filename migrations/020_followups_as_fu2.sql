-- Past CSV campaigns all got the same first text from the SMS app, so their next message is Follow-up 2 (the day 7 text),
-- never Follow-up 1. The 1,987 queued on Dec 9, 2026 are spread out so new contacts keep their room every day:
-- 800 today, then ~400 on Dec 10, 11 and 14 (9 a.m. Detroit = 14:00 UTC), newest campaign first.
-- anchor_at = 7 days before the Follow-up 2 date, so Follow-up 3 (day 14) comes 7 days after it.
UPDATE sms_threads t
JOIN (SELECT phone, ROW_NUMBER() OVER (ORDER BY campaign_id DESC, first_sent_at DESC, phone) AS rn
      FROM sms_threads WHERE imported = 1 AND state = 'active' AND step IN (1, 2)) r ON r.phone = t.phone
SET t.step = 2,
    t.next_at = CASE WHEN r.rn <= 800 THEN UTC_TIMESTAMP()
                     WHEN r.rn <= 1200 THEN '2026-12-10 14:00:00'
                     WHEN r.rn <= 1600 THEN '2026-12-11 14:00:00'
                     ELSE '2026-12-14 14:00:00' END,
    t.anchor_at = CASE WHEN r.rn <= 800 THEN UTC_TIMESTAMP()
                       WHEN r.rn <= 1200 THEN '2026-12-10 14:00:00'
                       WHEN r.rn <= 1600 THEN '2026-12-11 14:00:00'
                       ELSE '2026-12-14 14:00:00' END - INTERVAL 7 DAY;
