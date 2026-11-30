# Campaigns (SMS batches)

Every **Export for SMS** is saved as a **campaign**, so you can always see what was texted, to whom and when,
and new exports don't mix with earlier ones.

## Flow
1. Leads page: filter the leads (a saved list, a suggested search or your own filters).
   Tip: **Skip trace → Traced, not texted yet** shows the leads ready for the next batch.
2. **Export for SMS** opens *New SMS campaign*: how many numbers are new, how many were already texted,
   and a name (default "<list name> · Nov 30").
3. **Create campaign & download CSV** saves the campaign and downloads its CSV for sms.4-return.com.
   Numbers already texted in any campaign are left out, unless you tick
   **Include numbers already texted (follow-up)**.
4. **Campaigns** (top menu) lists every batch: properties, numbers, how many went to Podio. Open one to see its
   leads, rename it, download its CSV again, or open the same leads on the Leads page.
   Below: **Skip trace runs** (when, how many, matched, credits).

## Rules
- Only textable mobiles: wireless, not DNC, not opted out, not already sent to Podio.
- One row per number. When the same person owns several leads, one text covers them all, and every one of
  those properties is recorded as texted in the campaign.
- "Texted" is per property on the Leads page (filter **Texted**: never / any / one campaign, and a "Texted Nov 25"
  chip) and per number on the lead page ("Texted Nov 25", links to the campaign).
- A campaign's CSV is rebuilt from current lead data when downloaded again; opted-out numbers are removed.
- Podio notes name the SMS campaign the number was texted in.
- The exports from before Campaigns (Nov 25, 2026) are the first campaign, "SMS exports before Campaigns".

## Data
`campaigns` (name, source, filters JSON, counts, client_id for future clients) and
`campaign_numbers (campaign_id, phone, parcel_id)`, migration 008. `sms_export_log` is kept as history only.
Code: `src/Campaigns.php`, `Exports::smsRows($f, $user, $base, $limit, $skipTexted, $campaignId)`,
`LeadQuery` filters `texted` and `traced=ready`.
