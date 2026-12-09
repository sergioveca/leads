-- Home Detroit leads already billed (docs/reports.md, v1.17.2): one row per Podio Seller Lead. Written when a week is
-- frozen for an invoice (week_start set) or when a past invoice is recorded from the Reports tab (week_start NULL,
-- e.g. INV-000001, Nov 25 - Dec 7, 2026). Weekly reports show these as billed and leave them unticked.

CREATE TABLE IF NOT EXISTS billed_leads (
  item_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
  podio_no INT UNSIGNED NOT NULL,
  invoice VARCHAR(40) NULL,
  week_start DATE NULL,
  added_at DATETIME NOT NULL,
  seller VARCHAR(190) NULL,
  address VARCHAR(190) NULL,
  created_at DATETIME NOT NULL,
  KEY idx_invoice (invoice),
  KEY idx_week (week_start)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
