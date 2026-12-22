-- @author Florent HAZARD <f.hazard@sowapps.com>
-- Organization activity only. Installation events have no access to this stream.
CREATE TABLE organization_audit (
    organization_id uuid PRIMARY KEY REFERENCES organization,
    retired bigint NOT NULL DEFAULT 0 CHECK (retired >= 0),
    sequence bigint NOT NULL DEFAULT 0 CHECK (sequence >= retired),
    seal text,
    CHECK ((sequence = 0) = (seal IS NULL))
);
INSERT INTO organization_audit (organization_id) SELECT id FROM organization;

CREATE FUNCTION prepare_organization_audit() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    INSERT INTO organization_audit (organization_id) VALUES (NEW.id);
    RETURN NULL;
END;
$$;
CREATE TRIGGER organization_audit_creation AFTER INSERT ON organization
    FOR EACH ROW EXECUTE FUNCTION prepare_organization_audit();

-- Removing a link leaves a stable random alias in the original records.
CREATE TABLE audit_identity (
    organization_id uuid NOT NULL REFERENCES organization_audit,
    actor_id uuid NOT NULL,
    alias uuid NOT NULL,
    seal text NOT NULL,
    PRIMARY KEY (organization_id, actor_id),
    UNIQUE (organization_id, alias)
);

CREATE FUNCTION forget_audit_identity() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    DELETE FROM audit_identity WHERE actor_id = OLD.actor_id;
    RETURN NULL;
END;
$$;
CREATE TRIGGER audit_identity_removal AFTER DELETE ON person_access
    FOR EACH ROW EXECUTE FUNCTION forget_audit_identity();

CREATE TABLE audit_event (
    organization_id uuid NOT NULL REFERENCES organization_audit,
    sequence bigint NOT NULL CHECK (sequence > 0),
    recorded_at timestamptz NOT NULL,
    metadata text NOT NULL CHECK (jsonb_typeof(metadata::jsonb) = 'object'),
    seal text NOT NULL,
    PRIMARY KEY (organization_id, sequence)
);
REVOKE ALL ON audit_event, audit_identity, organization_audit FROM PUBLIC;
