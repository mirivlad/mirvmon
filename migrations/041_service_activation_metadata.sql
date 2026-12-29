ALTER TABLE service_status
    DROP CONSTRAINT service_status_status_check,
    ADD CONSTRAINT service_status_status_check
        CHECK (status IN ('running', 'waiting', 'disabled', 'stopped', 'unknown')),
    ADD COLUMN state_reason VARCHAR(64),
    ADD COLUMN unit_type VARCHAR(50),
    ADD COLUMN unit_result VARCHAR(50),
    ADD COLUMN exec_main_code VARCHAR(50),
    ADD COLUMN exec_main_status VARCHAR(50),
    ADD COLUMN unit_file_state VARCHAR(50),
    ADD COLUMN triggered_by JSONB NOT NULL DEFAULT '[]'::jsonb,
    ADD COLUMN activators JSONB NOT NULL DEFAULT '[]'::jsonb;
