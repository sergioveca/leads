-- Tracerfy DNC scrub (v1.18.1): mobiles DealMachine's free DNC check doesn't know are scrubbed by Tracerfy (federal
-- and state DNC, TCPA litigators; 1 credit a phone) before they can be texted. Jobs already imported (job 1, whose
-- 233 numbers DealMachine could not check) get their scrub on the next cron run.

ALTER TABLE tracerfy_jobs ADD COLUMN dnc_queue_id BIGINT UNSIGNED NULL, ADD COLUMN dnc_credits INT UNSIGNED NULL;

UPDATE tracerfy_jobs SET status = 'scrub' WHERE status = 'done' AND dnc_queue_id IS NULL;
