ALTER TABLE agent_configs
    ADD COLUMN storage_poll_interval_seconds INTEGER NOT NULL DEFAULT 300
        CHECK (storage_poll_interval_seconds BETWEEN 60 AND 86400);

ALTER TABLE alerts DROP CONSTRAINT alerts_kind_check;
ALTER TABLE alerts ADD CONSTRAINT alerts_kind_check CHECK (kind IN (
    'metric', 'service', 'offline', 'website_http', 'website_assertion',
    'website_performance', 'website_tls', 'website_domain', 'storage'
));

CREATE UNIQUE INDEX alerts_one_active_storage_idx
    ON alerts(server_id, subject)
    WHERE resolved = FALSE AND kind = 'storage';

CREATE TABLE storage_health_samples (
    sample_time TIMESTAMPTZ NOT NULL,
    server_id BIGINT NOT NULL REFERENCES servers(id) ON DELETE CASCADE,
    sample_id UUID NOT NULL,
    health JSONB NOT NULL,
    PRIMARY KEY (sample_time, server_id, sample_id)
);

SELECT create_hypertable(
    'storage_health_samples',
    by_range('sample_time', INTERVAL '1 day'),
    if_not_exists => TRUE,
    create_default_indexes => FALSE
);

CREATE INDEX storage_health_samples_server_time_idx
    ON storage_health_samples(server_id, sample_time DESC, sample_id DESC);

ALTER TABLE storage_health_samples SET (
    timescaledb.enable_columnstore = TRUE,
    timescaledb.segmentby = 'server_id',
    timescaledb.orderby = 'sample_time DESC,sample_id'
);

CALL add_columnstore_policy(
    'storage_health_samples',
    after => INTERVAL '7 days',
    if_not_exists => TRUE
);

SELECT add_retention_policy(
    'storage_health_samples',
    drop_after => INTERVAL '60 days',
    if_not_exists => TRUE
);

CREATE TABLE storage_health_current (
    server_id BIGINT PRIMARY KEY REFERENCES servers(id) ON DELETE CASCADE,
    sample_time TIMESTAMPTZ NOT NULL,
    sample_id UUID NOT NULL,
    health JSONB NOT NULL
);
