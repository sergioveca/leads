-- Reports tab (docs/reports.md, v1.17.0): weekly Seller Leads Detail for Home Detroit's invoices, and the costs of
-- running Leads. sms_messages.cost: what Telnyx charged for the text (from its webhooks). skiptrace_runs.workspace_id:
-- which client the credits were for. costs: fixed and one-off costs typed on the Reports tab (workspace NULL = shared).
-- lead_reports: a week's report frozen for an invoice, so the attachment never changes afterwards.

ALTER TABLE sms_messages ADD COLUMN cost DECIMAL(10,5) NULL AFTER error;

ALTER TABLE skiptrace_runs ADD COLUMN workspace_id INT UNSIGNED NULL AFTER client_id;
UPDATE skiptrace_runs SET workspace_id = 1 WHERE workspace_id IS NULL;

CREATE TABLE IF NOT EXISTS costs (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(120) NOT NULL,
  amount DECIMAL(10,2) NOT NULL,
  period VARCHAR(8) NOT NULL DEFAULT 'month',        -- month, week, once
  workspace_id INT UNSIGNED NULL,                    -- NULL = shared by every client
  starts_on DATE NOT NULL,
  ends_on DATE NULL,
  note VARCHAR(255) NULL,
  created_at DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS lead_reports (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  workspace_id INT UNSIGNED NOT NULL,
  week_start DATE NOT NULL,
  invoice VARCHAR(40) NULL,
  rate DECIMAL(8,2) NOT NULL,
  leads INT NOT NULL,
  total DECIMAL(10,2) NOT NULL,
  `rows` MEDIUMTEXT NOT NULL,
  created_by INT UNSIGNED NULL,
  created_at DATETIME NOT NULL,
  UNIQUE KEY uq_week (workspace_id, week_start)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
