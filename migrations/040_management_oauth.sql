CREATE TABLE management_oauth_clients (
    id TEXT PRIMARY KEY,
    name VARCHAR(100) NOT NULL,
    redirects JSONB NOT NULL,
    auth_method TEXT NOT NULL CHECK (auth_method IN ('none','client_secret_basic','client_secret_post')),
    secret_hash CHAR(64),
    created_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP
);
ALTER TABLE management_tokens
    ADD COLUMN oauth_client_id TEXT REFERENCES management_oauth_clients(id),
    ADD COLUMN oauth_scope TEXT,
    ADD COLUMN oauth_resource TEXT,
    ADD COLUMN oauth_refresh_hash CHAR(64) UNIQUE,
    ADD COLUMN oauth_refresh_expires_at TIMESTAMPTZ;
CREATE TABLE management_oauth_codes (
    hash CHAR(64) PRIMARY KEY,
    client_id TEXT NOT NULL REFERENCES management_oauth_clients(id),
    owner_id BIGINT NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    redirect_uri TEXT NOT NULL,
    resource TEXT NOT NULL,
    scope TEXT NOT NULL,
    challenge CHAR(43) NOT NULL,
    expires_at TIMESTAMPTZ NOT NULL,
    token_id BIGINT REFERENCES management_tokens(id) ON DELETE CASCADE
);
CREATE INDEX management_oauth_codes_expiry ON management_oauth_codes(expires_at);
CREATE TABLE management_oauth_used_refresh (
    hash CHAR(64) PRIMARY KEY,
    token_id BIGINT NOT NULL REFERENCES management_tokens(id) ON DELETE CASCADE,
    expires_at TIMESTAMPTZ NOT NULL
);
