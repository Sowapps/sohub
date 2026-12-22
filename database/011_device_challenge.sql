-- @author Florent HAZARD <f.hazard@sowapps.com>
-- Temporary association state only. The identity adapter authenticates each
-- side separately. Neither the association code nor its digest is a login.
CREATE TABLE device_challenge (
    id uuid PRIMARY KEY,
    organization_id uuid NOT NULL REFERENCES organization,
    context_id uuid NOT NULL,
    session_id uuid NOT NULL,
    represented_id uuid,
    client_id uuid NOT NULL,
    delegation_id uuid,
    channel text NOT NULL,
    actor_id uuid NOT NULL,
    source_id uuid NOT NULL,
    source_device_id uuid NOT NULL,
    source_revision bigint NOT NULL,
    source_name text NOT NULL,
    code_digest text,
    attempts_left integer NOT NULL CHECK (attempts_left >= 0),
    expires_at timestamptz NOT NULL,
    candidate_id uuid,
    candidate_name text,
    consumed_at timestamptz,
    FOREIGN KEY (organization_id, context_id) REFERENCES access_context (organization_id, id),
    FOREIGN KEY (organization_id, source_id) REFERENCES contact_point (organization_id, id),
    FOREIGN KEY (organization_id, source_device_id) REFERENCES device (organization_id, id),
    CHECK ((candidate_id IS NULL) = (candidate_name IS NULL)),
    CHECK (candidate_id IS NULL OR code_digest IS NULL),
    CHECK (consumed_at IS NULL OR candidate_id IS NOT NULL)
);
CREATE INDEX challenge_expiration ON device_challenge (expires_at);
