-- @author Florent HAZARD <f.hazard@sowapps.com>
-- One replaceable observation. A sync leaves the revision used to withdraw access alone.
CREATE TABLE device_profile (
    device_id uuid PRIMARY KEY REFERENCES device ON DELETE CASCADE,
    report jsonb NOT NULL CHECK (jsonb_typeof(report) = 'object'),
    synced_at timestamptz NOT NULL DEFAULT clock_timestamp()
);

CREATE FUNCTION forget_device_profile() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    DELETE FROM device_profile WHERE device_id = NEW.id;
    RETURN NEW;
END;
$$;

CREATE TRIGGER forget_profile AFTER UPDATE OF revoked_at ON device
    FOR EACH ROW WHEN (NEW.revoked_at IS NOT NULL) EXECUTE FUNCTION forget_device_profile();
