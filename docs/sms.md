# SMS in Leads (Home Detroit)

Leads texts Home Detroit's sellers itself through Telnyx: same messaging profile (HomeDetroit_ACQ), same 10DLC
campaign, same number (+1 313 514 5008) and Slack channel as sms.4-return.com. Goal: at least 15 leads a weekday
for Tom (9–5 Detroit time), who calls and qualifies every reply right away (no AI qualification yet).

Code: `src/Sms.php` (queue, sequence, webhooks, auto mode, alerts), `src/Telnyx.php` (send, signatures),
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
keeps posting the Slack cards and its own campaigns keep working. Later, when Leads posts the Slack cards itself, clear
`TELNYX_FORWARD_URL`.

## How a number is texted

1. A Home Detroit draft campaign › **Text with Leads** (or auto mode, below) records its numbers like a CSV export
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
   - "Hi, Ron with Home Detroit again. regarding {address}, would you even consider selling it?"
   - "{first_name}, checking back on {address}, are you open to receiving an offer on it?"
   - "Last note from Ron at Home Detroit about {address}. If you ever would consider an offer, just reply here."

   `{address}` is the street only ("7296 Fenton St"); a missing first name becomes "Hi".
4. Follow-ups stop on: any reply, STOP (also added to `opt_outs`), a send error or failed delivery, the number in
   Podio (`PodioSeller::create` stops it), DNC, the lead dead/closed or delivered to a client, or "Stop follow-ups" on
   the thread page. Telnyx answers STOP/HELP itself (profile keywords).

Replies show on `/sms` (Replies / Unread) and on the lead's timeline; the thread page links to **New Podio Seller**,
which now reads the thread from Leads first (the SMS app bridge is the fallback for older texts). A typed reply on the
thread page is sent right away (9 a.m.–9 p.m. only).

## Follow-ups for past CSV campaigns (v1.15)

Campaigns exported as CSV before SMS moved into Leads were texted by the SMS app, so Leads has their numbers
(`campaign_numbers`) but not their replies. `/sms` › **Follow up past campaigns** puts the ticked campaigns' numbers in
`sms_imports` (migration 012). The `sms_import` cron step then asks the SMS app's read-only bridge
(`GET /api/bridge/conversations/+1…/messages`, `SMS_HISTORY_BRIDGE_TOKEN`) about each number and:

- leaves it out if it replied there, has no texts there, its last text failed, it already got 4 texts, or the usual stop
  rules apply (opted out, DNC, in Podio, dead/closed or delivered lead, already in a Leads thread);
- otherwise opens a Leads thread at the next step (1 text so far → the day 3 message), due at the next sending slot.
  `first_sent_at` keeps the real date of the first text; `anchor_at` is set so the remaining follow-ups keep their
  spacing (day 7 comes 4 days after the day 3 one). `imported = 1` threads are left out of auto mode's lead-rate math.

If the bridge can't be reached the number stays pending and the next run tries again. Sending follows the usual rules:
window, daily cap, follow-ups before first texts.

## Auto mode

On each sending day after `sms_plan_hour` (7 a.m.), `sms_auto` builds the day's draft "Auto · Tue Dec 8":

- **Volume:** new contacts = target leads ÷ measured rate, where rate = (Podio leads + 1) ÷ (first texts + 17) over
  21 days (prior: Nov 25, 2026 campaign, 1 lead per 17 numbers), between min/max, and the ramp-up for the first weeks
  (100, then 180, then max 255 by default; a "week" = 5 sending days). First texts still queued count toward the day.
- **Pick:** Home Detroit pool, status New, individual owner, score `sms_min_score`+ (50; the score already stacks the
  signals; `sms_min_stack` adds a motivator minimum, 0 by default: 2+ left only 82 leads on Dec 8, 2026), never in a campaign,
  no mobile already texted/in Podio; Detroit parcels need owner data. Best scores first, `sms_explore_pct` (20%) at
  random among the rest so the rate per motivator can be learned.
- **Trace:** DealMachine skip trace (up to 250 per call, across cron runs); leads without a textable mobile are
  dropped and the batch is topped up (2 leads per missing number, up to 4 times) toward the day's target; if credits run short, untraced leads are dropped and Slack is told.
- **Send:** with "waits for approval" ticked (week 1), Slack gets "batch ready" and `/sms` shows **Approve and send**;
  untouched batches are dropped the next day (leads back to the pool). Unticked = queued at once.

## Safety

- Master switch "Sending ON" (off by default). Window clamped to 9 a.m.–9 p.m.; daily cap ≤ 2,000 (T-Mobile's
  daily limit for the whole Vecanet brand, all clients).
- Hourly checks (Slack + `/sms`, once a day each): delivery under 85 % over 2 days (under 50 % with 50+ texts turns
  sending **off**), opt-outs over 3 % of the day's first texts, no replies by noon after 50+ texts, forwards failing,
  auto pool under 5 days.
- Unsigned or badly signed webhooks are stored and forwarded but never applied.
