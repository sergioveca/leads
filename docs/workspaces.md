# Workspaces (Home Detroit MI · Kortwin Properties TX)

Leads, saved lists and campaigns belong to one **workspace** (one client market). The picker in the header
switches between them; everything you see (Dashboard, Leads, Lists, Campaigns, suggested searches, motivator counts)
is for the current workspace only. Shared: users, admin settings, the skip-trace credit cap, DealMachine key,
compliance (DNC, opt-outs, texting hours) and the SMS app / Slack channel.

| | Home Detroit (MI), id 1 | Kortwin Properties (TX), id 2 |
|---|---|---|
| Client | Home Detroit (Podio delivery) | Kortwin Properties, Brady (replies delivered in Slack, no CRM) |
| Counties | Wayne, Macomb | Bexar, Harris, Tarrant, Cameron, Hidalgo, Dallas, Denton, McLennan |
| Data today | Treasurer lists, City of Detroit signals | **Tarrant** and **Dallas** county tax rolls (weekly) |
| Starter lists | 10 | 10 (same setup, Texas signals) |
| Pricing | | $200 per campaign of ~800 records; ~700 leads/month; keep every lead in the system |

Code: `src/Workspace.php` (current workspace in the session; CLI/cron = 1), `migrations/010_workspaces.sql`
(`workspaces` table, `workspace_id` on properties, saved_lists, campaigns; Kortwin client + starter lists).
`LeadQuery::filters` carries `ws` (given or current) and `where()` always filters `p.workspace_id`.
A county's workspace: `Workspace::forCounty()`. DealMachine FIPS for the Texas counties: `Workspace::TX_FIPS`.
Motivators have a state (`Motivators::forState`): Michigan-only (Treasurer, Detroit data), Texas-only (`tx_*`,
`senior`), or shared (owner type, absentee, out of state, owned 20+ years, equity). Suggested searches: per state.

## Texas signals (Kortwin)
From the county **tax rolls**, residential accounts only (single family, townhouse/condo, 2-4 units, mobile homes):
- **Tarrant**: `tools/parse_tarrant_taxroll.py`, weekly workflow "Tarrant tax roll", `src/Sources/TarrantTaxRoll.php`.
- **Dallas**: the Tax Office's weekly TRW file (dallascounty.org, free) joined with the appraisal district's
  current data file (DCAD<year>_CURRENT.ZIP, dallascad.org, free: SPTD class A11/A12/A13/A20/B11/B12/M31, property
  address, values, year built, deed date). `tools/parse_dallas_taxroll.py`, weekly workflow "Dallas tax roll"
  (Tuesdays), `src/Sources/DallasTaxRoll.php` (same importer as Tarrant). The TRW has no suit dates: the suit flag
  (A/L pending, J judgment) is dated with the cause number's year (TX-22-01916 = 2022-01-01). Parcel ids
  `TX-DAL-<DCAD account>`, apn = DCAD account; property city/zip come from DCAD, so absentee owners have them too.

| Motivator | Meaning | Score |
|---|---|---|
| Tax delinquent | prior-year taxes unpaid (amount, years) | +25 |
| Delinquent 3+ years | | +10 |
| Owes $5k+ in back taxes | before penalties | +5 |
| Tax lawsuit filed | taxing units sued to foreclose (cause number, date) | +20 |
| Tax judgment (sale coming) | judgment entered: constable/sheriff tax sale can be scheduled | +20 |
| Owner 65+ | over-65 exemption (Texas lets seniors defer: lead with help) | +5 |

Plus the shared ones: estate/heirs owner (+15), absentee (+10; no homestead and the bill goes elsewhere),
out of state (+5), owned 20+ years (deed date, +5), company/trust (−10), equity after skip trace.
First rolls: Tarrant (Nov 25, 2026) 16,244 delinquent residential accounts, 3,620 with a tax suit, 1,322 with a
judgment. Dallas (Nov 30, 2026) 20,870 accounts, 2,551 with a tax suit, 1,382 with a judgment.

Tarrant parcel ids are `TX-TAR-<tax account>`; the APN sent to DealMachine is the TAD account (last 8 digits).
Absentee owners have no situs city/zip in the roll (municipality "TARRANT COUNTY") until skip trace fills it.

## Other counties: research (Nov 30, 2026)
Texas forecloses mortgages without a court: the **Notice of Trustee's Sale** is filed with the County Clerk at least
21 days before the sale (first Tuesday of the month). That is the Texas pre-foreclosure list, and the best next signal.

| County | Pre-foreclosure (trustee sale notices) | Tax delinquency | Next step |
|---|---|---|---|
| Tarrant | only on publicsearch.us (robots.txt forbids automated access) | **Weekly roll: done** | — |
| Dallas | the Clerk's monthly PDFs stopped Feb 24, 2026; now only on publicsearch.us (robots forbid) | **Weekly TRW roll: done** | — |
| Harris | cclerk.hctx.net foreclosure search (form search, scanned notices) | no public file (hctax.net disallows its tax sale pages to robots) | Public Information Act request to the Tax Office for the delinquent roll |
| Bexar | publicsearch.us (robots forbid) | delinquent statements by written request ($10) | Public Information Act request for the delinquent roll |
| Denton, Cameron, Hidalgo | publicsearch.us (robots forbid) | no public file found | Public Information Act request (Denton has released yearly delinquent rolls: AG ruling OR2015-02442) |
| McLennan | not found | no public file found | Public Information Act request |

Checked and not used: Linebarger's tax sale site (a law firm, not a county record; its API returned nothing for a Dallas query), City of Dallas and Houston code
violation open data (not updated since 2019 / 2023). A county file received by request can be loaded with the same
importer (CSV with the tax roll columns).

**Sources: county and public records only.** Kortwin's leads come from county offices (Tax Office rolls, County
Clerk foreclosure notices, probate filings) and public city data. DealMachine's property search is not used as a
lead source; DealMachine stays for skip tracing (phones, equity) only.

Order of work: Dallas monthly trustee-sale PDFs → Harris clerk foreclosure search → Bexar delinquent roll request →
research Denton, McLennan, Cameron, Hidalgo (tax office roll exports, clerk foreclosure postings).

Best combinations reported by Texas/Florida wholesalers: high equity + vacant + tax delinquent (or code
violations); pre-foreclosure; probate/estate + back taxes; absentee + back taxes; seniors + back taxes. City code
violation data is open in Houston (data.houstontx.gov, Department of Neighborhoods) and Dallas (Socrata portal).

## Per-workspace environment (v1.21.0, phase 1)

Each workspace is its own environment. The header shows the selected client's:
- auto mode;
- unread SMS replies;
- data sources (in the footer).

Settings:
- **Home Detroit** keeps its plain setting keys (`sms_enabled`, `sms_auto`…).
- **Other workspaces** get `ws<id>.<key>` (`Workspace::setting/setSetting`).
- `Workspace::texts()` is true for Home Detroit, and for any workspace with `sms_ready` = 1.

A workspace without texting:
- shows "Texting not set up" in the header;
- explains this on `/sms`;
- refuses `/sms/auto`.

Phase 2 (next): per-client SMS (number, window and time zone, templates, goal, Slack channel). The planner and sender run per workspace, sharing the brand's 2,000 texts/day.

