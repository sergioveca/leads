-- Dec 22, 2026 12:39 pm (Sergio: "Lets hold"). Hold follow-up 1 only: it delivered 6 of 26 today (T-Mobile/Verizon spam blocks).
-- First texts and follow-ups 2-4 keep sending. Untick "Hold follow-ups 1" on /sms to release.
INSERT INTO settings (`key`, `value`) VALUES ('sms_hold_steps', '1') ON DUPLICATE KEY UPDATE `value` = VALUES(`value`);
