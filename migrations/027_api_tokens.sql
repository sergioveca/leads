-- Claude access (docs/claude.md, v1.22.0): access keys for the JSON API (/api/v1) and the MCP endpoint (/mcp).
-- Only a SHA-256 of each key is stored; the key itself is shown once when it is made on /admin.
CREATE TABLE IF NOT EXISTS api_tokens (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(80) NOT NULL,
  token_hash CHAR(64) NOT NULL,
  prefix VARCHAR(12) NOT NULL,
  user_id INT UNSIGNED NOT NULL,
  can_spend TINYINT(1) NOT NULL DEFAULT 0,
  created_at DATETIME NOT NULL,
  last_used_at DATETIME NULL,
  revoked_at DATETIME NULL,
  UNIQUE KEY uq_hash (token_hash)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Tracerfy jobs approved through a key count against the daily Claude spending cap
ALTER TABLE tracerfy_jobs ADD COLUMN api_token_id INT UNSIGNED NULL;

INSERT IGNORE INTO settings (`key`, `value`) VALUES ('api_spend_daily_cap', '25');
