-- @author Florent HAZARD <f.hazard@sowapps.com>
ALTER TABLE membership ADD COLUMN revision bigint NOT NULL DEFAULT 1 CHECK (revision > 0);

CREATE FUNCTION suspend_organization_access() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    UPDATE access_context SET revoked_at = clock_timestamp()
    WHERE revoked_at IS NULL AND organization_id = OLD.organization_id
        AND (actor_id = OLD.actor_id OR represented_id = OLD.actor_id);
    RETURN NULL;
END;
$$;

CREATE TRIGGER suspend_membership AFTER UPDATE OF enabled ON membership
    FOR EACH ROW WHEN (OLD.enabled AND NOT NEW.enabled)
    EXECUTE FUNCTION suspend_organization_access();
