# Reports tab (v1.17)

Admin only. Code: `src/LeadReport.php`, `src/Costs.php`, views `reports.php` and `lead_report.php`, migration 014.

## Weekly lead report (Home Detroit invoices)

Home Detroit is invoiced weekly in Melio; Leads makes the PDF attachment, "Seller Leads Detail", in the same layout
as INV-000001's attachment.

- **What counts:** every Seller Lead in Home Detroit's Podio created by our Podio login (PODIO_USERNAME: Leads pushes and
  leads typed in by hand), plus any other item whose Lead Source is `PODIO_LEAD_SOURCE` ("4Return - County Leads APP"),
  created Monday 00:00 – Sunday 23:59 Detroit time. Rate: "Home Detroit, $ per lead" on the tab ($12).
- **Billing rule:** the seller replied yes to 4Return and wasn't converted from an earlier source. Each willing contact
  counts, even when several share a property. Leads shows every lead; you untick the ones that aren't billable.
- **Steps:** Reports › open the week › untick what isn't billable › type the invoice number › **Freeze for invoice** ›
  **Save as PDF** (the browser's print dialog). Attach the PDF to the Melio invoice.
- **A frozen week never changes**, even if Podio statuses change later. Unfreeze only to redo it.
- **Data:** Podio item filter on the Seller Leads app (created date and Lead Source). The Podio # is the item's app
  number. Seller comes from Seller Contact, the address from Property Address Map, the status from Lead Status.

## Costs and profit

Per client (Home Detroit, Kortwin), shared, and total, for this week, last week, this month, last month or any dates.

- **Texts:** what Telnyx charged for each text in and out. Leads reads the amount from Telnyx's webhooks
  (`sms_messages.cost`); the cron's `text_costs` step fills in older texts from stored webhooks. Texts not priced yet
  are estimated at the period's average. The old SMS app's texts aren't in Leads: add them as a fixed cost if needed.
- **Skip tracing:** DealMachine credits used (`skiptrace_runs`, per client since v1.17) × "$ per credit".
- **Fixed costs:** the list on the tab: monthly (amount × 12 ÷ 365 per day), weekly (÷ 7 per day) or one-off; per
  client or shared. "End today" stops a cost; Delete removes it from every period.
- **Revenue:** Home Detroit = leads pushed to Podio from Leads × rate (the weekly report is the billing truth: it also
  counts leads typed into Podio); Kortwin = campaigns sent × "$ per campaign".
- **Profit** = revenue − costs. Shared costs only count in the total column.

## Billed leads (v1.17.2)

`billed_leads` keeps every Home Detroit lead already billed, so nothing is billed twice. Freezing a week records its
leads; **Record past invoice from Podio** (Reports tab) records an invoice made before this tab existed, by date
range (INV-000001: Nov 25 – Dec 7, 2026, 57 leads). Weekly reports mark those leads "Already billed on …" and leave
them unticked. Unfreezing a week removes only that week's records.
