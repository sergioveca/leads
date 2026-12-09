-- The SMS-app lookup sent "+1..." in the URL path; IIS on the SMS app's host 404s any path with "+", so every
-- past-campaign number looked like "no texts in the SMS app". Check them again (v1.18.5 sends the number without "+").
UPDATE sms_imports SET state = 'pending', tries = 0, result = NULL, checked_at = NULL
WHERE state = 'skipped' AND result = 'no texts in the SMS app';
