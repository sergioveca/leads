-- Dec 21, 2026 (Sergio: "Apply, thanks"). Follow-ups 1-3 from the SMS app's Kortwin follow-up campaigns (175: 3,752
-- sent, 100% delivered; 182: 2,418, 95%; 192: 144, 100%), with Home Detroit / Ron. They ask about selling, not ownership.
INSERT INTO settings (`key`, `value`) VALUES
  ('sms_tpl_1', 'Hi, Ron with Home Detroit following up on {address}. Would you be open to an offer if the numbers made sense?'),
  ('sms_tpl_2', 'Hey, Ron with Home Detroit again about {address}, if an offer made sense would you even consider selling?'),
  ('sms_tpl_3', 'Hey, it''s Ron with Home Detroit again, regarding {address}, would you consider selling if the price and terms worked for you?')
ON DUPLICATE KEY UPDATE `value` = VALUES(`value`);
