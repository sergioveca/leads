-- Weekly invoice (v1.26.0, Dec 21, 2026): the weekly Seller Leads Detail now carries its own invoice page (Vecanet LLC
-- → Home Detroit, layout of INV-000001), so it can be emailed without Melio. A frozen week keeps its issue and due date.
ALTER TABLE lead_reports ADD COLUMN issued_on DATE NULL AFTER invoice;
ALTER TABLE lead_reports ADD COLUMN due_on DATE NULL AFTER issued_on;
