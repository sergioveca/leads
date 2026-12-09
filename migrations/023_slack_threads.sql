-- Slack message id (ts) of the reply card Leads posted for a seller, so "In Podio" goes into that card's thread.
ALTER TABLE sms_threads ADD COLUMN slack_ts VARCHAR(32) NULL;
