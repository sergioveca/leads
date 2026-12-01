# Workspaces (Home Detroit MI · Kortwin Properties TX)

Leads, saved lists and campaigns belong to one **workspace** (one client market). The picker in the header
switches between them; everything you see (Dashboard, Leads, Lists, Campaigns, suggested searches, motivator counts)
is for the current workspace only. Shared: users, admin settings, the skip-trace credit cap, DealMachine key,
compliance (DNC, opt-outs, texting hours) and the SMS app / Slack channel.

| | Home Detroit (MI), id 1 | Kortwin Properties (TX), id 2 |
|---|---|---|
| Client | Home Detroit (Podio delivery) | Kortwin Properties, Brady (replies delivered in Slack, no CRM) |
| Counties | Wayne, Macomb | Bexar, Harris, Tarrant, Cameron, Hidalgo, Dallas, Denton, McLennan |
| Data today | Treasurer lists, City of Detroit signals | **Tarrant** county tax roll (weekly) |
| Starter lists | 10 | 10 (same setup, Texas signals) |
| Pricing | | $200 per campaign of ~800 records; ~700 leads/month; keep every lead in the system |

Code: `src/Workspace.php` (current workspace in the session; CLI/cron = 1), `migrations/010_workspaces.sql`
(`workspaces` table, `workspace_id` on properties, saved_lists, campaigns; Kortwin client + starter lists).
`LeadQuery::filters` carries `ws` (given or current) and `where()` always filters `p.workspace_id`.
A county's workspace: `Workspace::forCounty()`. DealMachine FIPS for the Texas counties: `Workspace::TX_FIPS`.
Motivators have a state (`Motivators::forState`): Michigan-only (Treasurer, Detroit data), Texas-only (`tx_*`,
`senior`), or shared (owner type, absentee, out of state, owned 20+ years, equity). Suggested searches: per state.

## Texas signals (Kortwin)
From the **Tarrant County tax roll** (`tools/parse_tarrant_taxroll.py`, weekly workflow "Tarrant tax roll",
`src/Sources/TarrantTaxRoll.php`): residential accounts only (SPTB A, B, M; real property and mobile homes).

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
First roll (Nov 25, 2026): 16,244 delinquent residential accounts, 3,620 with a tax suit, 1,322 with a judgment.

Tarrant parcel ids are `TX-TAR-<tax account>`; the APN sent to DealMachine is the TAD account (last 8 digits).
Absentee owners have no situs city/zip in the roll (municipality "TARRANT COUNTY") until skip trace fills it.

## Other counties: research (Nov 30, 2026)
Texas forecloses mortgages without a court: the **Notice of Trustee's Sale** is filed with the County Clerk at least
21 days before the sale (first Tuesday of the month). That is the Texas pre-foreclosure list, and the best next signal.

| County | Pre-foreclosure (trustee sale notices) | Tax delinquency | Next step |
|---|---|---|---|
| Tarrant | Clerk posts notices but no list | **Weekly roll: done** | — |
| Dallas | Clerk posts each month's notices as PDFs (dallascounty.org/department/countyclerk/media/foreclosure/<Month>/) | not found as a file | PDF importer for the monthly notices (OCR may be needed) |
| Harris | notices filed with the County Clerk (search by type); law firms post lists | not found as a file | check cclerk.hctx.net foreclosure search for an export |
| Bexar | County Clerk foreclosure notices | delinquent statements by written request ($10) | ask the Tax Office for a delinquent roll file |
| Denton, McLennan, Cameron, Hidalgo | not researched yet | not researched yet | same checks |

**Sources: county and public records only.** Kortwin's leads come from county offices (Tax Office rolls, County
Clerk foreclosure notices, probate filings) and public city data. DealMachine's property search is not used as a
lead source; DealMachine stays for skip tracing (phones, equity) only.

Order of work: Dallas monthly trustee-sale PDFs → Harris clerk foreclosure search → Bexar delinquent roll request →
research Denton, McLennan, Cameron, Hidalgo (tax office roll exports, clerk foreclosure postings).

Best combinations reported by Texas/Florida wholesalers: high equity + vacant + tax delinquent (or code
violations); pre-foreclosure; probate/estate + back taxes; absentee + back taxes; seniors + back taxes. City code
violation data is open in Houston (data.houstontx.gov, Department of Neighborhoods) and Dallas (Socrata portal).
