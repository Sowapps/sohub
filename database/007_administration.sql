-- @author Florent HAZARD <f.hazard@sowapps.com>
-- Local projections of the identity provider. No credentials are stored here.
CREATE TABLE installation (
    id uuid PRIMARY KEY,
    singleton boolean NOT NULL UNIQUE DEFAULT true CHECK (singleton),
    registration_closed boolean NOT NULL,
    device_addition_closed boolean NOT NULL,
    revision bigint NOT NULL DEFAULT 1 CHECK (revision > 0),
    guard_revision bigint NOT NULL DEFAULT 1
);

CREATE TABLE person_access (
    actor_id uuid PRIMARY KEY,
    usable boolean NOT NULL,
    super_administrator boolean NOT NULL DEFAULT false
);

CREATE TABLE organization_administrator (
    organization_id uuid NOT NULL,
    actor_id uuid NOT NULL REFERENCES person_access,
    PRIMARY KEY (organization_id, actor_id),
    FOREIGN KEY (organization_id, actor_id) REFERENCES membership ON DELETE CASCADE
);

-- Serialize enrollment with changes to the corresponding lock. This does
-- not authorize a registration or replace the invitation or pairing checks.
CREATE FUNCTION check_enrollment() RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE
    settings installation%ROWTYPE;
BEGIN
    SELECT * INTO STRICT settings FROM installation FOR SHARE;
    IF (TG_TABLE_NAME = 'person_access' AND settings.registration_closed)
       OR (TG_TABLE_NAME = 'device' AND settings.device_addition_closed) THEN
        RAISE EXCEPTION 'Enrollment closed' USING ERRCODE = '23514';
    END IF;
    RETURN NEW;
END;
$$;

CREATE TRIGGER check_registration BEFORE INSERT ON person_access
    FOR EACH ROW EXECUTE FUNCTION check_enrollment();
CREATE TRIGGER check_device_addition BEFORE INSERT ON device
    FOR EACH ROW EXECUTE FUNCTION check_enrollment();

-- Check the final transaction state, including simultaneous removals. A
-- write to the same guard row prevents write skew at higher isolation levels.
CREATE FUNCTION require_administrators() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    UPDATE installation SET guard_revision = guard_revision + 1;
    IF NOT FOUND OR NOT EXISTS (
        SELECT 1 FROM person_access WHERE usable AND super_administrator
    ) THEN
        RAISE EXCEPTION 'An available installation administrator is required' USING ERRCODE = '23514';
    END IF;
    IF EXISTS (
        SELECT 1 FROM organization o
        WHERE NOT EXISTS (
            SELECT 1 FROM organization_administrator a
            JOIN person_access p ON p.actor_id = a.actor_id AND p.usable
            JOIN membership m ON m.actor_id = a.actor_id AND m.organization_id = a.organization_id AND m.enabled
            WHERE a.organization_id = o.id
        )
    ) THEN
        RAISE EXCEPTION 'Each organization needs an available administrator' USING ERRCODE = '23514';
    END IF;
    RETURN NULL;
END;
$$;

CREATE CONSTRAINT TRIGGER guard_installation AFTER INSERT OR DELETE ON installation
    DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION require_administrators();
CREATE CONSTRAINT TRIGGER guard_organization AFTER INSERT ON organization
    DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION require_administrators();
CREATE CONSTRAINT TRIGGER guard_person AFTER UPDATE OR DELETE ON person_access
    DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION require_administrators();
CREATE CONSTRAINT TRIGGER guard_membership AFTER UPDATE OR DELETE ON membership
    DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION require_administrators();
CREATE CONSTRAINT TRIGGER guard_administrator AFTER UPDATE OR DELETE ON organization_administrator
    DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION require_administrators();

-- An unusable account cannot leave existing contexts valid.
CREATE FUNCTION withdraw_person_access() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    IF TG_OP = 'DELETE' OR NOT NEW.usable THEN
        UPDATE access_context SET revoked_at = clock_timestamp()
            WHERE revoked_at IS NULL AND (actor_id = OLD.actor_id OR represented_id = OLD.actor_id);
    END IF;
    RETURN NULL;
END;
$$;

CREATE TRIGGER withdraw_access AFTER UPDATE OF usable OR DELETE ON person_access
    FOR EACH ROW EXECUTE FUNCTION withdraw_person_access();
