-- Tracerfy: second skip tracer for DealMachine misses (docs/tracerfy.md, v1.18.0). Nothing is sent to Tracerfy
-- until an admin approves a job on /tracerfy; the cron submits approved jobs and imports the results.

ALTER TABLE properties ADD COLUMN tf_traced_at DATETIME NULL, ADD COLUMN tf_matched TINYINT(1) NULL;

CREATE TABLE IF NOT EXISTS tracerfy_jobs (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  workspace_id INT UNSIGNED NOT NULL DEFAULT 1,
  status VARCHAR(20) NOT NULL DEFAULT 'approved',
  trace_type VARCHAR(20) NOT NULL DEFAULT 'advanced',
  leads INT UNSIGNED NOT NULL DEFAULT 0,
  max_cost DECIMAL(10,2) NOT NULL DEFAULT 0,
  sent MEDIUMTEXT NULL,
  queue_id BIGINT UNSIGNED NULL,
  matched INT UNSIGNED NULL,
  mobiles INT UNSIGNED NULL,
  credits INT UNSIGNED NULL,
  cost DECIMAL(10,2) NULL,
  message VARCHAR(500) NULL,
  approved_by INT UNSIGNED NULL,
  approved_at DATETIME NOT NULL,
  submitted_at DATETIME NULL,
  done_at DATETIME NULL,
  KEY idx_status (status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
