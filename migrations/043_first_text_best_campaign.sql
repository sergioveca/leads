-- Dec 21, 2026 (Sergio: "copy the best first text message from the best acquisitions campaign on SMS").
-- Best SMS-app acquisition campaign: 144 (Kortwin, Oct 27): 4,226 sent, 99.04% delivered, 0.07% spam blocks,
-- 12.0% replies, 111 leads. Its text, with Home Detroit's name and sender (Ron):
INSERT INTO settings (`key`, `value`) VALUES ('sms_tpl_0', 'Hi, Ron with Home Detroit here. Would you consider selling {address} if the price and terms worked for you?')
ON DUPLICATE KEY UPDATE `value` = VALUES(`value`);
