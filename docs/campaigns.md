# Campaigns (SMS batches)

A **campaign** is one SMS batch. You fill a **draft** from one or more lists, skip trace what still needs it, and
export the SMS CSV once. After that it is **sent**: you can always see what was texted, to whom and when, and new
campaigns don't mix with earlier ones.

## Flow (since v1.10)
1. **Add to campaign**:
   - On **Lists**, the button on a list adds all of its leads.
   - On **Leads**, **Add selected to campaign** adds the selected leads, or "all matching".
   - A picker asks which draft to use, or starts a new one (default name "<list name> · Nov 30").
   - Leads already in a campaign (draft or sent) are left out. Add as many lists to the same draft as you like.
2. **Draft page** (`/campaign?id=N`):
   - Counts: *Ready to text* (leads and mobile numbers), *Need skip trace*, and *No mobile found*.
   - Each lead shows its state and has a **Remove** link. **Remove non-textable** (next to "No mobile found") drops every
     traced lead with no textable mobile (no match, landlines only, DNC, texted before) in one click; untraced leads stay.
   - **Skip trace N leads**: traces only the draft's untraced leads (never traced, or more than 90 days ago), in
     rounds of 250. It shows a credit estimate first and reports in plain words, e.g. "sent 12 of 12 leads to
     DealMachine: 3 matched, 5 textable mobiles, 6 credits".
3. **Export SMS CSV**:
   - Takes the draft's new textable mobiles, records them as the campaign's numbers and marks it **sent**.
   - The CSV for sms.4-return.com downloads. It stays downloadable from the campaign page.
   - A draft with nothing to text stays a draft.
4. **Campaigns** (top menu): drafts are listed first, then sent campaigns with properties, numbers and how many went
   to Podio. A sent campaign's page has:
   - **Download CSV**;
   - **Open these leads on the Leads page**;
   - **Follow-up SMS** (a new campaign of the same numbers, "Include numbers already texted" ticked).

   Below the list: **Skip trace runs** (when, how many, matched, credits).

The Leads-page skip trace (selected leads) reports the same plain message, including how many were skipped because
they were traced in the last 90 days (free).

## Rules
- Only textable mobiles go out: wireless, not DNC, not opted out, not already sent to Podio, never texted before.
- One row per number. When the same person owns several leads, one text covers them all, and every one of those
  properties is recorded as texted in the campaign.
- **Pulling new leads hides leads already in a campaign** (v1.9.1, drafts since v1.10):
  - Applies in the working pool with open statuses: the Leads page, saved lists, suggestions, counts and Add to
    campaign.
  - A lead counts as "in a campaign" if it was added to a draft or sent campaign, if the property was texted, or if
    its owner has a number that was texted (about any property).
  - Leads page filter **Campaigns**: "Hide leads already in a campaign" (default) / "Show them too" /
    "Only leads in a campaign" / one campaign.
  - Delivered and All views, and a chosen pipeline status (e.g. Contacted), show texted leads by default.
- Leads in a sent campaign that had no mobile stay "in a campaign". To retry one later, remove it from the draft
  before you send.
- A "Texted Nov 25" chip shows on the Leads page, and per number on the lead page (links to the campaign).
- A campaign's CSV is rebuilt from current lead data when downloaded again; opted-out numbers are removed.
- Podio notes name the SMS campaign the number was texted in.
- The exports from before Campaigns (Nov 25, 2026) are the first campaign, "SMS exports before Campaigns".

## Data
- `campaigns`: name, status `draft|sent`, `sent_at`, source, filters JSON, counts, and client_id for future clients.
- `campaign_leads (campaign_id, parcel_id)`: a draft's leads (migration 009).
- `campaign_numbers (campaign_id, phone, parcel_id)`: what was texted (migration 008).
- `sms_export_log` is kept as history only.

Code:
- `src/Campaigns.php`: `createDraft`, `add`, `remove`, `draftCounts`, `untraced`, `send`, `deleteDraft`, `create`
  for follow-ups.
- `Exports::smsRows($f, $user, $base, $limit, $skipTexted, $campaignId)`.
- `LeadQuery` filters: `texted` (default `LeadQuery::defaultTexted`), `draft` (internal) and `traced=ready`.
- `SkipTrace::plainMessage`.
