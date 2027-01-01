-- @author Florent HAZARD <f.hazard@sowapps.com>
-- Private declarations by the installation. No project is inferred from a
-- name, folder, agent relationship or prior conversation permission.
CREATE TABLE assistant_project (
    id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    consent_id uuid NOT NULL REFERENCES assistant_channel ON DELETE CASCADE,
    organization_id uuid NOT NULL,
    owner_id uuid NOT NULL,
    name text NOT NULL CHECK (char_length(btrim(name)) BETWEEN 1 AND 100 AND char_length(name)<=100),
    expires_at timestamptz NOT NULL CHECK (isfinite(expires_at)),
    revoked_at timestamptz,
    FOREIGN KEY (organization_id,owner_id) REFERENCES membership,
    UNIQUE (consent_id,id)
);

-- Only deliberately published measurements. Withdrawing one project also
-- removes access to all of its measurements.
CREATE TABLE assistant_project_service (
    project_id uuid NOT NULL REFERENCES assistant_project ON DELETE CASCADE,
    position smallint NOT NULL CHECK (position BETWEEN 1 AND 32),
    name text NOT NULL CHECK (char_length(btrim(name)) BETWEEN 1 AND 100 AND char_length(name)<=100),
    state text NOT NULL CHECK (state IN ('available','degraded','unavailable','unknown')),
    observed_at timestamptz NOT NULL CHECK (isfinite(observed_at) AND observed_at<=clock_timestamp()),
    PRIMARY KEY (project_id,position),
    UNIQUE (project_id,name)
);

-- One disposable switch per declaration. No address, command, credential,
-- deployment or mapping from this switch to any service exists.
CREATE TABLE assistant_project_trial (
    id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    project_id uuid NOT NULL UNIQUE REFERENCES assistant_project ON DELETE CASCADE,
    expires_at timestamptz NOT NULL CHECK (isfinite(expires_at)),
    revoked_at timestamptz,
    enabled boolean NOT NULL DEFAULT false,
    revision integer NOT NULL DEFAULT 0 CHECK (revision BETWEEN 0 AND 2),
    CHECK (enabled = (revision=1))
);

CREATE TABLE assistant_trial_receipt (
    consent_id uuid NOT NULL REFERENCES assistant_channel ON DELETE CASCADE,
    request_id uuid NOT NULL,
    trial_id uuid NOT NULL REFERENCES assistant_project_trial ON DELETE CASCADE,
    revision integer NOT NULL CHECK (revision IN (1,2)),
    expires_at timestamptz NOT NULL,
    PRIMARY KEY (consent_id,request_id),
    UNIQUE (trial_id,revision)
);

CREATE VIEW offered_assistant_project AS
SELECT p.id,p.consent_id,p.organization_id,p.owner_id,p.name,p.expires_at,
    t.id AS trial_id,t.enabled,t.revision,least(t.expires_at,p.expires_at) AS trial_until
FROM assistant_project p LEFT JOIN assistant_project_trial t
    ON t.project_id=p.id AND t.revoked_at IS NULL AND t.expires_at>clock_timestamp()
WHERE p.revoked_at IS NULL AND p.expires_at>clock_timestamp();
