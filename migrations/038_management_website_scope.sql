ALTER TABLE management_tokens
    ADD COLUMN website_ids JSONB CHECK (website_ids IS NULL OR jsonb_typeof(website_ids) = 'array');
