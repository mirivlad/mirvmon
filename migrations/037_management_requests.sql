CREATE TABLE management_requests (
    token_id BIGINT NOT NULL REFERENCES management_tokens(id) ON DELETE CASCADE,
    request_key VARCHAR(128) NOT NULL,
    request_hash CHAR(64) NOT NULL,
    result JSONB,
    created_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (token_id, request_key)
);
