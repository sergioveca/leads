-- Dec 22, 2026 (Sergio: "arent we supposed to prevent this? ... almost out of dealmachine credits"): 2,273 of 30,000 left
-- until Jan 5. The DealMachine retry waits for the new cycle, so what is left goes to new leads (paced by v1.27.13).
INSERT INTO settings (`key`, `value`) VALUES ('dm_retry_from', '2027-01-06') ON DUPLICATE KEY UPDATE `value` = VALUES(`value`);
