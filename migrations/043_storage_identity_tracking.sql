ALTER TABLE servers
    ADD COLUMN agent_identity_report_at TIMESTAMPTZ,
    ADD COLUMN agent_identity_sample_id UUID,
    ADD COLUMN storage_identity_epoch BIGINT NOT NULL DEFAULT 0,
    ADD COLUMN storage_identity_changed_at TIMESTAMPTZ;

ALTER TABLE storage_health_current
    ADD COLUMN agent_epoch BIGINT NOT NULL DEFAULT 0;

CREATE OR REPLACE FUNCTION mirvmon_mark_storage_identity_transition()
RETURNS TRIGGER AS $$
BEGIN
    IF COALESCE(OLD.agent_version, '') IS DISTINCT FROM COALESCE(NEW.agent_version, '')
       OR COALESCE(OLD.agent_artifact, '') IS DISTINCT FROM COALESCE(NEW.agent_artifact, '')
       OR OLD.agent_capabilities IS DISTINCT FROM NEW.agent_capabilities
    THEN
        NEW.storage_identity_epoch := OLD.storage_identity_epoch + 1;
        NEW.storage_identity_changed_at := COALESCE(NEW.agent_identity_report_at, CURRENT_TIMESTAMP);
    END IF;
    RETURN NEW;
END;
$$ LANGUAGE plpgsql;

DROP TRIGGER IF EXISTS servers_storage_identity_transition ON servers;
CREATE TRIGGER servers_storage_identity_transition
    BEFORE UPDATE OF agent_version, agent_artifact, agent_capabilities ON servers
    FOR EACH ROW EXECUTE FUNCTION mirvmon_mark_storage_identity_transition();

CREATE OR REPLACE FUNCTION mirvmon_stamp_storage_agent_epoch()
RETURNS TRIGGER AS $$
BEGIN
    NEW.agent_epoch := COALESCE(
        (SELECT storage_identity_epoch FROM servers WHERE id = NEW.server_id),
        0
    );
    RETURN NEW;
END;
$$ LANGUAGE plpgsql;

DROP TRIGGER IF EXISTS storage_health_current_agent_epoch ON storage_health_current;
CREATE TRIGGER storage_health_current_agent_epoch
    BEFORE INSERT OR UPDATE ON storage_health_current
    FOR EACH ROW EXECUTE FUNCTION mirvmon_stamp_storage_agent_epoch();
