-- @author Florent HAZARD <f.hazard@sowapps.com>
-- Revocation travels down the binding graph only. An independent contact
-- on the same account has its own lifecycle.
CREATE INDEX point_device ON contact_point (device_id) WHERE ended_at IS NULL;
CREATE INDEX context_source ON access_context (source_id) WHERE revoked_at IS NULL;

CREATE FUNCTION retire_contact() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    IF OLD.ended_at IS NOT NULL AND NEW.ended_at IS NULL THEN
        RAISE EXCEPTION 'A retired contact cannot be reused' USING ERRCODE = '23514';
    END IF;
    IF OLD.ended_at IS NULL AND NEW.ended_at IS NOT NULL THEN
        NEW.revision := OLD.revision + 1;
        UPDATE access_context SET revoked_at = NEW.ended_at
            WHERE source_id = OLD.id AND revoked_at IS NULL;
        UPDATE host_binding SET revoked_at = NEW.ended_at
            WHERE target_id = OLD.id AND revoked_at IS NULL;
    END IF;
    RETURN NEW;
END;
$$;

CREATE TRIGGER contact_retirement BEFORE UPDATE OF ended_at ON contact_point
    FOR EACH ROW EXECUTE FUNCTION retire_contact();

CREATE FUNCTION retire_device() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    IF OLD.revoked_at IS NOT NULL AND NEW.revoked_at IS NULL THEN
        RAISE EXCEPTION 'A retired device cannot be reused' USING ERRCODE = '23514';
    END IF;
    IF OLD.revoked_at IS NULL AND NEW.revoked_at IS NOT NULL THEN
        NEW.revision := OLD.revision + 1;
        UPDATE contact_point SET ended_at = NEW.revoked_at
            WHERE device_id = OLD.id AND ended_at IS NULL;
    END IF;
    RETURN NEW;
END;
$$;

CREATE TRIGGER device_retirement BEFORE UPDATE OF revoked_at ON device
    FOR EACH ROW EXECUTE FUNCTION retire_device();

CREATE FUNCTION require_active_host_device() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    IF NEW.device_id IS NOT NULL AND NEW.ended_at IS NULL THEN
        PERFORM 1 FROM device
            WHERE id = NEW.device_id AND organization_id = NEW.organization_id AND revoked_at IS NULL
            FOR SHARE;
        IF NOT FOUND THEN
            RAISE EXCEPTION 'Contact requires an active device' USING ERRCODE = '23514';
        END IF;
    END IF;
    RETURN NEW;
END;
$$;

CREATE TRIGGER active_device BEFORE INSERT OR UPDATE OF device_id ON contact_point
    FOR EACH ROW EXECUTE FUNCTION require_active_host_device();
