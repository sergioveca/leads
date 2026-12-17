# Tracerfy: second skip tracer (v1.18.0)

DealMachine stays the first skip tracer. Tracerfy (pay as you go, misses free) traces the leads DealMachine
traced **without a textable mobile**, and **only after an admin approves a job** on `/tracerfy`.

## Flow
1. `/tracerfy` shows the DealMachine misses: Home Detroit leads the SMS would text (pool, New, individual owner,
   score/stack floors, never texted), traced by DealMachine, no textable mobile, never sent to Tracerfy.
   Since v1.23.0 a miss shows up here only **after the DealMachine retry** (`src/DmRetry.php`, see docs/dealmachine.md)
   has had its one try, while `dm_retry_on` = 1. Addresses sent to Tracerfy are cleaned the same way (unit, ranges, zeros).
2. You approve a job: how many (a newly published tax-foreclosure list first, e.g. Macomb 2027, since v1.21.5; then best scores) and the trace type. The page shows the most it can cost.
   - **Advanced** (2 credits = $0.04 per owner found): Tracerfy finds the owner from the property.
   - **Normal** (1 credit = $0.02): uses the county owner name and mailing address.
   - Approved jobs can be cancelled until the cron sends them.
3. The cron (`tracerfy` step, every 10 minutes) sends the approved job as **one batch** (`POST /v1/api/trace/`,
   `json_data`); Tracerfy's terms treat single-row calls as abuse. It polls `GET /queues/` and, when the queue is done,
   reads `GET /queue/{id}` and matches records to parcels by address.
4. Owners go into `contacts` (`dm_person_id = 'tf'`, `contact_type = 'tracerfy'`), numbers into `phones`
   (mobile_* = wireless, landline_*). **Every new number starts blocked (`is_dnc = 1`).** DealMachine's free DNC check
   runs first; it only knows numbers in DealMachine's data, and Tracerfy finds numbers DealMachine doesn't have
   (job 1: 0 of 233 known). So the **mobiles DealMachine can't check go to Tracerfy's DNC scrub** (v1.18.1,
   `POST /v1/api/dnc/scrub/` with `phones`, then `GET /v1/api/dnc/queue/{id}` and its `download_url` CSV): federal and
   state DNC and TCPA litigators, 1 credit a phone. Clean mobiles (`is_clean = Y`, no flag) become textable; flagged ones
   stay blocked. The approval's "at most" includes up to 5 scrubbed mobiles a lead. Job states: approved › submitted ›
   scrub › scrubbing › done.
5. Leads with a new textable mobile become "already traced" leads: the SMS planner texts them at no credit cost.
6. Slack (#hd-acq-replies alerts) gets the result of each job; when the daily plan is behind, the alert says how many
   misses Tracerfy could trace.

## Costs
`tracerfy_jobs.cost` = credits Tracerfy deducted × `cost_tf_credit` (Reports › Prices, default $0.02). Shown on the
Reports tab as "Skip tracing (Tracerfy)".

## Setup
- Create the Tracerfy account and an API key; put `TRACERFY_API_KEY` in the server `.env` (never in chat or Git).
- `TRACERFY_BASE_URL` defaults to `https://tracerfy.com/v1/api`. The free sandbox is `https://mock.tracerfy.com/v1/api`
  (fake data, no credits).
- Rate limits: 10 batch submissions per 5 minutes; `GET /queues/` once per 20 s.
- Tracerfy is not a consumer reporting agency; TCPA/DNC compliance is ours (opt-outs, DNC, quiet hours as today).

Migration: `016_tracerfy.sql` (`properties.tf_traced_at`, `tf_matched`; `tracerfy_jobs`).
