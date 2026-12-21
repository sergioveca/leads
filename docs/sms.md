# SMS in Leads (Home Detroit)

Leads texts Home Detroit's sellers itself through Telnyx: same messaging profile (HomeDetroit_ACQ), same 10DLC
campaign, same number (+1 313 514 5008) and Slack channel as sms.4-return.com. Goal: at least 15 leads a weekday
for Tom (9–5 Detroit time), who calls and qualifies every reply right away (no AI qualification yet).

Code: `src/Sms.php` (queue, sequence, webhooks, alerts), `src/SmsPlanner.php` (the daily plan), `src/Telnyx.php` (send, signatures),
migration `011_sms.sql`, page `/sms` (admin), tests `tests/sms.php`.

## Setup (.env)

| Key | What |
|---|---|
| `TELNYX_API_KEY` | Telnyx API key (portal › Account Settings › Keys & Credentials › API Keys) |
| `TELNYX_PUBLIC_KEY` | Webhook signing key (portal › Account Settings › Public Key) |
| `TELNYX_MESSAGING_PROFILE_ID` | HomeDetroit_ACQ profile id |
| `TELNYX_FROM_NUMBER` | Sending number, E.164 (comma-separated list later; the first one is used today) |
| `TELNYX_FORWARD_URL` | `https://sms.4-return.com/webhooks/telnyx`: every event is forwarded there unchanged |
| `SLACK_ALERT_WEBHOOK_URL` | Optional Slack incoming webhook for alerts |

**Cutover:** in the Telnyx portal, Messaging › HomeDetroit_ACQ › Inbound webhook URL =
`https://leads.4-return.com/telnyx/webhook`. Leads stores each event, applies it if the ed25519 signature checks out,
answers 200 and forwards it to the SMS app (failed forwards are retried by the cron for 24 h, 10 tries). The SMS app
keeps its own campaigns working.

**One card format (v1.21.7):** seller replies Leads owns are not forwarded: numbers Leads texted, and every reply
that arrives on Leads' own sending number (`TELNYX_FROM_NUMBER`, Home Detroit's line), sellers from older SMS-app
campaigns included. Leads posts the LEAD CONVERSATION card for them; the SMS app no longer posts its older card
(Latest reply + STOP RON). STOP/START are still forwarded. `POST /admin/reply-card.json` with `phone` and `replace=1`
re-posts Leads' card and deletes other bot seller cards for that number from the last 48 h (`Slack::removeOtherCards`).

## How a number is texted

1. A Home Detroit draft campaign › **Text with Leads** (or the planner, below) records its numbers like a CSV export
   and opens one thread per number (`sms_threads`, phone = 10 digits).
2. The cron (`Jobs::run`, first step `sms_send`, every 10 min) sends what is due inside the sending window
   (default Mon–Fri 9:00–17:00 Detroit time, Home Detroit's hours), follow-ups first, paced so the day's queue spreads over the window
   (`ceil(due / runs left)`, max per run), ~3 texts a second, and never more than the daily cap.
   **Since v1.15: the SMS app's rhythm.** A random pause between texts (`sms_gap_min`–`sms_gap_max`, default 5–35 s,
   measured from the SMS app's campaign 213 report: median 20 s), so about 3 texts a minute. The pause is stored
   (`sms_next_send_at`), so it holds across runs, and the stop rules are checked again right before each text.
   **Always-on sender (v1.15.1)**, like the SMS app's loop: a chain of `POST /sms/worker` requests (header
   `X-Leads-Worker`, token derived from server secrets). Each sends for ~45 s, then starts the next and hangs up.
   It runs while sending is on and inside the window; the 10-minute cron (`sms_worker` job) restarts it if it has
   been quiet for 2 minutes, and sends itself only while the sender isn't running. Saving settings or approving a
   batch starts it at once. `/sms` shows "Sender: running · last beat N s ago". Locks `leads_sms_worker` and
   `leads_sms_dispatch` keep a single sender. `bin/sms.php` (every minute) is an optional fallback. Pause 0–0 = the
   old behaviour above.
3. Sequence (editable on `/sms`): day 0, then follow-ups 3, 7 and 14 days after the first text (moved to the next
   sending slot when they land outside the window):
   - "Hey it's Ron with Home Detroit, would you consider an offer on {address} if price and terms made sense?"
   - "{first_name}, Ron with Home Detroit again. I'd still like to buy {address} if you'd ever consider it. Is it still yours?" (v1.22.2; the old "would you even consider selling it?" got spam blocks)
   - "{first_name}, checking back on {address}, are you open to receiving an offer on it?"
   - "Last note from Ron at Home Detroit about {address}. If you ever would consider an offer, just reply here."

   `{address}` is the street only ("7296 Fenton St"); a missing first name becomes "Hi".
4. Follow-ups stop on: any reply, STOP (also added to `opt_outs`), a send error or failed delivery, the number in
   Podio (`PodioSeller::create` stops it), DNC, the lead dead/closed or delivered to a client, or "Stop follow-ups" on
   the thread page. Telnyx answers STOP/HELP itself (profile keywords). Exception (v1.22.2): the first Telnyx 40002
   "Blocked as spam - temporary" on a number puts it back on the same step 3 days later (`Sms::retrySpamBlock`); a
   second 40002 stops it. Dec 16, 2026: 106 follow-up #1 texts got 40002; follow-up #1 was reworded and they were
   re-queued (migration 028).

Replies show on `/sms` (Replies / Unread) and on the lead's timeline; the thread page links to **New Podio Seller**,
which now reads the thread from Leads first (the SMS app bridge is the fallback for older texts). A typed reply on the
thread page is sent right away: any time when the seller texted in the last 24 hours (answering them), otherwise 9 a.m.–9 p.m. Test texts (SMS page) go out any time.

## Follow-ups for past CSV campaigns (v1.15)

Campaigns exported as CSV before SMS moved into Leads were texted by the SMS app, so Leads has their numbers
(`campaign_numbers`) but not their replies. `/sms` › **Follow up past campaigns** puts the ticked campaigns' numbers in
`sms_imports` (migration 012). The `sms_import` cron step then asks the SMS app's read-only bridge
(`GET /api/bridge/conversations/+1…/messages`, `SMS_HISTORY_BRIDGE_TOKEN`) about each number and:

- leaves it out if it replied there, has no texts there, its last text failed, it already got 4 texts, or the usual stop
  rules apply (opted out, DNC, in Podio, dead/closed or delivered lead, already in a Leads thread);
- otherwise opens a Leads thread at the next step (1 text so far → the day 3 message), due at the next sending slot.
  `first_sent_at` keeps the real date of the first text; `anchor_at` is set so the remaining follow-ups keep their
  spacing (day 7 comes 4 days after the day 3 one). `imported = 1` threads count as follow-ups in the planner's yields.

If the bridge can't be reached the number stays pending and the next run tries again. Sending follows the usual rules:
window, daily cap, best expected yield first.

## The planner (v1.16)

The goal is **at least `sms_target_leads` (15) Podio leads per sending day**. There are no fixed volumes, ramps or
approvals: the planner (`src/SmsPlanner.php`, cron step `sms_plan`, every 10 minutes from 2 hours before the window)
decides, acts, and re-decides with what was actually sent. Turn it on with **Planner** on `/sms`.

- **Yields** (leads per text) per kind: first text, follow-up 1/2/3. Measured over 30 days (texts at least 2 days old)
  from Leads' own texts (a Podio push counts for the last sequence text before the seller's first reply) plus the SMS
  app's history of past-campaign numbers (`sms_imports.texts`, `reply_step`), on top of priors: first text 1/17
  (Nov 25, 2026 campaign), follow-ups 1/40, 1/60, 1/80 until measured. Stored in setting `sms_yields`; the sender sends
  the best expected yield first.
- **Capacity:** texts that fit in what is left of the window at the pause (5–35 s ≈ 1,400 in 9–5), within the daily cap
  (2,000, T-Mobile's brand limit).
- **Free first, always sent up to capacity:** due follow-ups; past CSV campaigns (all of them checked against the SMS app
  once a day, see above); leads already skip traced but never texted (any score, individual owner, status New).
- **New traces only to close the gap:** gap ÷ first-text yield = numbers needed, ÷ measured textable numbers per traced
  lead = leads to trace (`Sms::pick`: score `sms_min_score`+, `sms_explore_pct` at random). They go first into spare room,
  then in place of follow-ups that yield less. Budget per day = `sms_credits_day`, or (monthly cap − used) ÷ sending days
  left in the month. The batch "Auto · date" is traced across cron runs and queued as soon as it is done.
- **Still short:** the fast pause (`sms_fast_gap_min/max`, 3–20 s) for the rest of the day.
- **Still short:** Slack and `/sms` say by how much and why (credits budget with the credits that would close it, no
  untraced leads left, window full, no DealMachine key).
- **Slack:** the plan once in the morning, "behind" once a day if short after 9, and the day's result after the window.
- `sms_plans` keeps each day's plan (goal, expected, capacity, pace, credits, detail). The "Today's plan" card on `/sms`
  shows it per kind: sent, planned, leads per 100 texts and what that rate is measured on.

## Send mix (v1.21.3, Sergio's rule; replaces the v1.20.6 strict order)

Leaving one kind of text for the end of the day means late texts (fewer replies, less time for Tom to call). So the sender mixes them all day (`Sms::mixOrder`):
- **Share.** `sms_new_share` (default 67%, "First texts share %" on /sms) of today's texts are first texts, the rest due follow-ups. Before each text it compares today's share so far with the target (with a little jitter), so a day that is behind on first texts catches up first.
- **First texts:** newly published list first (a pending tax-foreclosure list that arrived in the last 21 days, `Sms::FRESH_LIST_SQL`, e.g. Macomb 2027: a race with other buyers), then best score.
- **Follow-ups:** most overdue first, then best expected yield.
- When one kind runs out, the other fills the rest of the day.

The planner follows the same rule:
- **While a fresh list is being worked:** new contacts are booked ahead of follow-ups. Fewer follow-ups that day is expected.
- **Otherwise:** due follow-ups are booked first and never swapped out for new traces, and new contacts fill the rest of the day.

## Goal pacing (v1.20.7)

On by default (`sms_goal_pacing`, /sms). Every planner run (from 7 a.m.):
- **Target.** Goal × (1 + margin), default 15 × 1.2 = 18 leads. While a newly published list is being worked: up to `sms_fresh_goal_pct` of the goal (150% = 22.5).
- **Gap (v1.21.1: real Podio leads).** Target minus leads **actually in Podio today** minus leads **still expected today** from texts already sent (last 3 days). "Still expected" = each text's yield × the share of its leads that land between now and midnight, from the measured delay between a text and its Podio push (last 60 days, on a prior of half in ~3 h). A slow day (few pushes) therefore sends more, a good day stops early. Texts still to send are booked for gap ÷ the share of their leads that land today (at least half), so later texts are sent in larger numbers.
- **Leads in Podio today (v1.21.4).** Read from Home Detroit's Podio itself (`SmsPlanner::podioToday`: Seller Leads created today by our Podio login or with our Lead Source, the same rule as the weekly invoice report), at most every 5 minutes, plus pushes from Leads since that read. Leads typed into Podio by hand count, deleted ones don't. The SMS page, the planner and the 9 pm report all use it; if Podio can't be read, Leads' own pushes are counted.
- **Budget.** Only the texts that close the gap at the plan's measured yield, booked in the send order above. It's stored as today's text budget (`sms_budget`).

The sender:
- spreads what is left of the budget evenly over the rest of the window (pause = seconds left ÷ texts left, ±30%), between the normal minimum pause and `sms_pace_max` (180 s);
- stops for the day once the budget is used.

**Follow-ups before credits (v1.21.2).** When behind on the goal, the planner books due follow-ups (delivered, no reply: failed numbers are already stopped), including the backlog from the campaigns sent before Dec 9, before it spends DealMachine credits. Follow-ups are capped at `sms_fu_daily_max` a day (500, best yield first) and are never swapped out for new traces. Credits are spent only for the gap free texts leave, so unspent credits roll over (the daily allowance is credits left ÷ sending days left in the billing cycle). A fresh published list (Macomb 2027) still comes first: its already-traced numbers, then its traces, then follow-ups.

Follow-ups count toward the budget. The ones not sent stay due and go first the next sending day (after a fresh list's first texts).

Turning it off restores the earlier behavior: use the whole window at the normal or fast pause.

## Multi-line (v1.25.0)

Home Detroit texts from three numbers, all on the HomeDetroit_ACQ messaging profile and its 10DLC campaign (added
Dec 21, 2026): +13135145008 (main), +13139086075, +13139085226. The list is on `/sms` ("Sending numbers", setting
`sms_from_numbers`; empty = TELNYX_FROM_NUMBER). Each seller stays on one number (`sms_threads.from_number`, migration
034 backfilled the number that last texted them), so a conversation never jumps numbers; new sellers go to the open
number with the fewest texts today (`Sms::pickLine`); manual replies go from the seller's number (`Sms::lineFor`).
Each number has its own spam brake (`Sms::spamBrake($number)`): a braked number's sellers wait, the others keep
going. Total volume is unchanged (goal pacing and the global pause between texts): more numbers split the volume,
they don't add to it and are not rotated to get around carrier filters.

## Spam safeguards (v1.24.0)

After the Dec 16-18, 2026 carrier spam blocks (Telnyx 40002; Dec 18: 60% of a bulk first-text day failed), all on `/sms`:
- **Spam brake** (`Sms::spamBrake`, every send run): when `sms_brake_pct` (10) % of the last hour's finished texts (at
  least `sms_brake_min`, 20) came back 40002, sending pauses `sms_brake_minutes` (120) and alerts Core Alerts; a second
  brake the same day stops texting until tomorrow. After a pause only texts sent after it count.
- **Tracerfy cap** (`Sms::capTracerfy`): at most `sms_tf_daily_max` (75) first texts a day to numbers found by Tracerfy
  (their bulk delivery was 60% vs 87% in small batches); the rest of the run's first texts are DealMachine numbers.
- **No fast pause** unless `sms_allow_fast` is on (migration 032 turned it off): no catch-up bursts when behind.
- Follow-ups at most 150 a day (`sms_fu_daily_max`, migration 032).
- API `sms_failures` / `sms_by_source` show blocks by error, step, carrier and Tracerfy vs DealMachine.

## Safety

- Master switch "Sending ON" (off by default). Window clamped to 9 a.m.–9 p.m.; daily cap ≤ 2,000 (T-Mobile's
  daily limit for the whole Vecanet brand, all clients).
- Hourly checks (Slack + `/sms`, once a day each): delivery under 85 % over 2 days (under 50 % with 50+ texts turns
  sending **off**), opt-outs over 3 % of the day's first texts, no replies by noon after 50+ texts, forwards failing,
  fewer than 1,500 leads left to trace.
- Unsigned or badly signed webhooks are stored and forwarded but never applied.

## End-of-day report
At 9 p.m. Detroit on sending days (end of the manual reply window) Leads posts the day in Slack (4Return Core Alerts): Podio leads vs goal, texts sent/delivered/failed, replies and STOPs, replies and Podio pushes by list, DealMachine credits, 30-day leads per 100 texts. Replies after 9 p.m. are counted in the next 7 a.m. plan post ("since last night's report"). Lead reply cards go out as Ron AI (bot token on /admin), with "In Podio" in the card thread.

## Text 5: county date (v1.19)
Leads with a tax foreclosure date still ahead (any county list: Wayne, Macomb) get a final text 21 days after the first (setting sms_deadline_day), worded without carrier flag words. Checked again at send time; it is skipped if the date has passed. Migration 024 queued it, from Dec 10, for leads that already finished the 4 texts without replying. Measured as its own kind (fu4) on /sms.

## One number per seller (v1.27.0)
The SMS app's Home Detroit acquisition campaigns (same number +13135145008, same first text, 5-30 s pauses) delivered 95-98% with 0.2% spam blocks (campaign 213, Dec 4, 2026: 1,085 texts). Leads texted every number of a lead within minutes, so carriers saw the same text with the same address going to 2-3 numbers. Now (setting `sms_one_per_lead`, "One number per seller" on /sms, on by default) a first text waits while another number of the same lead got a text in the last 3 days (`Sms::ONE_PER_LEAD_DAYS`); then the next number gets its turn.

## Never re-text blocked numbers (v1.27.1)
All 33 SMS-app acquisition campaigns (Home Detroit, Kortwin, 4Return, FL, NC; one text per contact, often 3-10 s pauses) delivered 93-100%, follow-up blasts included (Kortwin attempt 2: 3,752 texts, 100%; attempt 3: 2,942, 95%). The two bad ones were a retry of undelivered numbers (campaign 55: 74%, auto-paused for carrier spam risk) and stale 2022 data (campaign 37: 69%). So `sms_skip_blocked` (on by default, "Never re-text blocked numbers" on /sms) leaves out every number with a past 40002 (first texts and follow-ups) and turns off the 3-day 40002 retry.
