ALTER TABLE servers
    ADD COLUMN storage_identity_changed_sample_id UUID;

CREATE OR REPLACE FUNCTION mirvmon_mark_storage_identity_transition()
RETURNS TRIGGER AS $$
BEGIN
    IF COALESCE(OLD.agent_version, '') IS DISTINCT FROM COALESCE(NEW.agent_version, '')
       OR COALESCE(OLD.agent_artifact, '') IS DISTINCT FROM COALESCE(NEW.agent_artifact, '')
       OR OLD.agent_capabilities IS DISTINCT FROM NEW.agent_capabilities
    THEN
        NEW.storage_identity_epoch := OLD.storage_identity_epoch + 1;
        IF NEW.agent_identity_report_at IS DISTINCT FROM OLD.agent_identity_report_at
           OR NEW.agent_identity_sample_id IS DISTINCT FROM OLD.agent_identity_sample_id
        THEN
            NEW.storage_identity_changed_at := COALESCE(
                NEW.agent_identity_report_at,
                CURRENT_TIMESTAMP
            );
            NEW.storage_identity_changed_sample_id := NEW.agent_identity_sample_id;
        ELSE
            NEW.storage_identity_changed_at := CURRENT_TIMESTAMP;
            NEW.storage_identity_changed_sample_id := NULL;
        END IF;
    END IF;
    RETURN NEW;
END;
$$ LANGUAGE plpgsql;
