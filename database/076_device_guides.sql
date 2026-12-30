-- @author Florent HAZARD <f.hazard@sowapps.com>
-- Preserve the revision after withdrawal. The device revision still belongs to access management.
CREATE TABLE device_guide (
    device_id uuid REFERENCES device ON DELETE CASCADE,
    module text NOT NULL,
    revision bigint NOT NULL CHECK (revision > 0),
    decision text NOT NULL CHECK (decision IN ('recommend','adopt','decline','withdraw')),
    version integer NOT NULL CHECK (version > 0),
    active_version integer CHECK (active_version BETWEEN 1 AND version),
    PRIMARY KEY (device_id, module)
);

CREATE FUNCTION forget_device_guides() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    DELETE FROM device_guide WHERE device_id = NEW.id;
    RETURN NEW;
END;
$$;

CREATE TRIGGER forget_guides AFTER UPDATE OF revoked_at ON device
    FOR EACH ROW WHEN (NEW.revoked_at IS NOT NULL) EXECUTE FUNCTION forget_device_guides();
