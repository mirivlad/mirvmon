ALTER TABLE management_tokens
    ADD COLUMN rate_window TIMESTAMPTZ,
    ADD COLUMN rate_count INTEGER NOT NULL DEFAULT 0 CHECK (rate_count >= 0);
