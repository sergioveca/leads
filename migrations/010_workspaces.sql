-- Workspaces: one per client market (Home Detroit in Michigan, Kortwin Properties in Texas). Leads, saved lists and
-- campaigns belong to one workspace; the header switcher picks which one you work in. (docs/workspaces.md)
CREATE TABLE IF NOT EXISTS workspaces (
  id INT UNSIGNED PRIMARY KEY,
  name VARCHAR(120) NOT NULL,
  state CHAR(2) NOT NULL,
  client_id INT UNSIGNED NULL,
  counties VARCHAR(255) NOT NULL DEFAULT '',
  created_at DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT IGNORE INTO clients (name, created_at) VALUES ('Kortwin Properties', UTC_TIMESTAMP());

INSERT IGNORE INTO workspaces (id, name, state, client_id, counties, created_at)
SELECT 1, 'Home Detroit (MI)', 'MI', (SELECT id FROM clients WHERE name = 'Home Detroit'), 'WAYNE,MACOMB', UTC_TIMESTAMP();
INSERT IGNORE INTO workspaces (id, name, state, client_id, counties, created_at)
SELECT 2, 'Kortwin Properties (TX)', 'TX', (SELECT id FROM clients WHERE name = 'Kortwin Properties'),
       'BEXAR,HARRIS,TARRANT,CAMERON,HIDALGO,DALLAS,DENTON,MCLENNAN', UTC_TIMESTAMP();

ALTER TABLE properties ADD COLUMN workspace_id INT UNSIGNED NOT NULL DEFAULT 1 AFTER county, ADD KEY idx_ws (workspace_id, is_excluded, score);
ALTER TABLE saved_lists ADD COLUMN workspace_id INT UNSIGNED NOT NULL DEFAULT 1 AFTER id;
ALTER TABLE campaigns ADD COLUMN workspace_id INT UNSIGNED NOT NULL DEFAULT 1 AFTER id;

-- Kortwin starter lists: the same ten-list setup as Home Detroit, built on Texas signals
-- (county tax roll: delinquent taxes, tax lawsuits, judgments, over-65 exemption) plus the shared owner/equity ones.
INSERT INTO saved_lists (workspace_id, name, description, query, sort_order, created_at, updated_at) VALUES
(2, 'Stacked distress (2+)', 'Two or more different distress / life-event signals on one property.', 'stack=2&min=0', 10, UTC_TIMESTAMP(), UTC_TIMESTAMP()),
(2, 'Tax judgment, sale coming', 'The county won a tax judgment: the property goes to a constable/sheriff tax sale unless the owner pays or sells.', 'all%5B%5D=tx_tax_judgment&all%5B%5D=individual&min=0', 20, UTC_TIMESTAMP(), UTC_TIMESTAMP()),
(2, 'Tax lawsuit filed, individuals', 'The taxing units sued to foreclose on the back taxes (Texas tax foreclosure in progress), owned by a person.', 'all%5B%5D=tx_tax_suit&all%5B%5D=individual&min=0', 30, UTC_TIMESTAMP(), UTC_TIMESTAMP()),
(2, 'Estate / heirs behind on taxes', 'Owner of record is an estate or heirs and the taxes are delinquent.', 'all%5B%5D=estate_owner&all%5B%5D=tx_tax_delinquent&min=0', 40, UTC_TIMESTAMP(), UTC_TIMESTAMP()),
(2, 'Tired landlords behind on taxes', 'Absentee owner (tax bill mailed elsewhere, no homestead) with delinquent taxes.', 'all%5B%5D=absentee&all%5B%5D=tx_tax_delinquent&none%5B%5D=entity&min=0', 50, UTC_TIMESTAMP(), UTC_TIMESTAMP()),
(2, 'Delinquent 3+ years', 'Taxes unpaid for three or more years, owned by a person.', 'all%5B%5D=tx_tax_years3&all%5B%5D=individual&min=0', 60, UTC_TIMESTAMP(), UTC_TIMESTAMP()),
(2, 'Seniors (65+) behind on taxes', 'Over-65 exemption and delinquent taxes: often ready to downsize (taxes can be deferred, so speak gently).', 'all%5B%5D=senior&all%5B%5D=tx_tax_delinquent&min=0', 70, UTC_TIMESTAMP(), UTC_TIMESTAMP()),
(2, 'Long-time absentee owners in trouble', 'Owned 20+ years, tax bill goes elsewhere, and delinquent taxes (high equity, tired owner).', 'all%5B%5D=long_owned&all%5B%5D=absentee&all%5B%5D=tx_tax_delinquent&none%5B%5D=entity&min=0', 80, UTC_TIMESTAMP(), UTC_TIMESTAMP()),
(2, 'Out-of-state owners with distress', 'Owner lives outside Texas and the taxes are delinquent.', 'all%5B%5D=out_of_state&all%5B%5D=tx_tax_delinquent&min=0', 90, UTC_TIMESTAMP(), UTC_TIMESTAMP()),
(2, 'Owes $5k+ in back taxes', 'Total delinquent tax balance of $5,000 or more, not a company.', 'all%5B%5D=tx_tax_big&none%5B%5D=entity&min=0', 100, UTC_TIMESTAMP(), UTC_TIMESTAMP());
