# Leads — project context for Claude

Motivated-seller lead engine for 4Return (wholesaling) and its clients (first client: Home Detroit, currently buying from motivatedsellers.com). Live at https://leads.4-return.com.

## Stack and hosting
- Plain PHP 8.4 (no framework, no Composer), MariaDB 10.11. Entry points: `public/index.php` (web), `bin/cron.php` (scheduled task).
- Host: Plesk **customer** account on **Windows/IIS** (no SSH, no Plesk API). PHP limits: 60 s web requests, 128 MB.
- Deploy: push to `main` → GitHub webhook → Plesk Git auto-deploys to `leads.4-return.com` (document root `public`). Migrations in `migrations/` apply automatically.
- Server secrets live only in the server `.env` (never in Git). See `.env.example`.
- Scheduled task: Plesk "Run a PHP script" `leads.4-return.com\bin\cron.php 240`, every 10 min. Second task (v1.15): `leads.4-return.com\bin\sms.php`, every minute (`* * * * *`): SMS sends with the SMS app's 5-35 s pauses.
- Health: `GET /health?token=<HEALTH_TOKEN>` (token is in the server .env; ask the user).

## Data
- **Workspaces** (`docs/workspaces.md`, migration 010): 1 = Home Detroit (MI, Wayne/Macomb), 2 = **Kortwin Properties (TX)**, client Brady (8 counties: Bexar, Harris, Tarrant, Cameron, Hidalgo, Dallas, Denton, McLennan; $200 per ~800-record campaign; replies delivered in Slack, no CRM/Podio). Header switcher; leads, lists, campaigns, suggestions and motivators are per workspace (`LeadQuery` always filters `p.workspace_id`). Texas data so far (county and public records only, no DealMachine search): **Dallas tax roll** (weekly TRW + DCAD data → GitHub Actions "Dallas tax roll" → `tools/fetch_dallas_taxroll.py` → `data/tx/dallas_tax_delinquent.csv` → `src/Sources/DallasTaxRoll.php`), **Tarrant tax roll** (weekly zip, ~400 MB → GitHub Actions "Tarrant tax roll" → `tools/fetch_tarrant_taxroll.py` → `data/tx/tarrant_tax_delinquent.csv` → `src/Sources/TarrantTaxRoll.php`): tax delinquent, tax suit, judgment, over-65. Other TX counties: research in the doc.
- Wayne County Treasurer forfeiture list (PDF → `tools/parse_treasurer_pdf.py` → `data/treasurer/wayne_forfeited_<year>.csv`). 2026 list loaded (37,001 parcels). 2027 list expected early Dec 2026. **Automatic**: GitHub Actions "Treasurer list" (daily) runs `tools/fetch_treasurer_list.py`, validates the parse and commits the CSV to main (see `docs/deploy.md`). The county site (Akamai) 403s browser-like and unknown User-Agents; use a `curl/…` UA.
- **Macomb County** (migration 005: `properties.county`, `apn`): December "Notice of Properties Subject to Foreclosure" PDF on macombgov.org → `tools/parse_macomb_notice.py` / `fetch_macomb_notice.py` (same daily workflow) → `data/treasurer/macomb_forfeited_<year>.csv` with **amount owed**. Parcel id = BSA id (`01-13-21-202-024`), DealMachine APN = tax id without the 2-digit community prefix, FIPS 26099. Owners from the county parcel layer (`src/Sources/MacombParcels.php`, no mailing address → absentee unknown until traced). Research: `docs/expansion-oakland-macomb.md` (Oakland: list must be requested from the Treasurer).
- City of Detroit ArcGIS: `blight_tickets` (aggregated per parcel) and `parcel_file_current` (owner, mailing, tax status). Also (`src/Sources/DetroitSignals.php`, daily paged passes): building fires, vacant registry, demolitions, rental registrations + compliance certificates, and assessor sales for sheriff's deeds (mortgage foreclosure, in redemption) and estate transfers. Since v1.14 also: failed pre-sale inspections, Improve Detroit 311 reports (reboard / running water in a vacant house; tall grass as a modifier; address id → parcel via `Base_Units_Addresses`), and estate-owned parcels from the parcel file.
- Lists (`docs/lists.md`): motivators in `src/Motivators.php` (SQL + PHP, kept in sync by tests). Leads page picker: Must / Any of / Exclude + stacked count. Saved lists (`saved_lists`, 10 starter lists) with hourly counts and "new since last export".
- Detroit Legal News (mortgage foreclosure + probate notices) forbids robots in its Terms of Use: no scraping. Pending: written permission/feed, or a manual Excel export uploaded into Leads.
- **New Podio Seller** (`docs/podio.md`, migration 007): Slack #hd-acq-replies button → review page `/podio/new` → Contact + Seller Lead in Home Detroit's Podio (signed in as the user's own Podio login, PODIO_* in .env), reply as comment, lead set to Contacted and left out of SMS exports. `/podio/check` shows the field mapping.
- **Campaigns** (`docs/campaigns.md`, migrations 008-009): "Add to campaign" (Lists / Leads) fills a **draft** from several lists → skip trace its untraced leads on the campaign page → "Export SMS CSV" marks it sent (numbers recorded). Pulling new leads hides anything already in a campaign (draft, sent, or owner's number texted); Leads filter "Campaigns". Follow-ups from a sent campaign's page. The Nov 25, 2026 exports are the first campaign.
- **SMS** (`docs/sms.md`, migration 011, v1.13.0): Leads texts Home Detroit sellers via Telnyx (HomeDetroit_ACQ profile, +13135145008). Draft › "Text with Leads" or **auto mode** (daily batch aiming at 15 leads/day, approval in week 1); cron step `sms_send` paces day 0 + follow-ups day 3/7/14 in the window (Mon–Fri 9am–5pm Detroit, all settings on `/sms`); replies/STOP/failed/Podio stop follow-ups. Webhook `/telnyx/webhook` (ed25519) forwards every event to sms.4-return.com, which still posts the Slack cards. TELNYX_* and SLACK_ALERT_WEBHOOK_URL in .env.
- DealMachine API (`docs/dealmachine.md`): enrichment by APN (Wayne FIPS 26163) with address fallback; ~2 credits/match, misses and repeats free; DNC check free.

## Decisions so far
- Skip tracing is **manual by default** (migration 002); auto-trace can be enabled in Admin. Monthly cap 15,000 credits.
- Scoring (`src/Scoring.php`): stacked signals; company/trust owners −10; past-year tax list +25, pending foreclosure +45.
- Compliance (`docs/compliance.md`): DNC flags + recheck, global opt-out list, audit log, 9am–9pm ET.
- Admin login: admin@vecanet.com (any password length allowed).
- Lead pipeline (`docs/pipeline.md`, migration 003): one status per lead (New → Contacted → Appointment → Offer → Under contract → Closed, Dead) + notes timeline (`lead_events`). Home Detroit has no login: 4Return qualifies leads and delivers them (Podio/email/CSV). A delivered lead is exclusive to that client **with no expiry** (admin can release). Admins see it read-only (no trace/push, status/notes allowed), and it leaves the working pool, top leads and auto-trace.
- Full rescore on the first cron run each month (scores depend on the date).
- No PHP/Python on the dev PC: CI (`.github/workflows/ci.yml`) is the test bed: MariaDB 10.11 smoke test (`tests/smoke.php`) + HTTP checks (`tests/http_smoke.sh`).

## Next steps agreed/proposed
1. ~~Automate ingest of the 2027 Treasurer list~~ (built 2026-11-24; confirm the first real run in December).
2. ~~Lead status/notes + Home Detroit exclusivity~~ (built 2026-11-24). Next: push delivered leads into Home Detroit's Podio; tune scoring on outcomes.
3. ~~More signals + list builder~~ (built 2026-11-24). Pre-sale mortgage foreclosure + probate notices: blocked on Detroit Legal News permission or a sample Excel export to build an upload importer. Evictions/divorce: no bulk source found.
Housekeeping: rotate the DealMachine API key (was pasted in chat), enable daily DB backup in Plesk.
