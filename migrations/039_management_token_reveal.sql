ALTER TABLE management_tokens
    ALTER COLUMN expires_at DROP NOT NULL,
    ADD COLUMN token_encrypted TEXT;
