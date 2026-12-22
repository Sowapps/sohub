-- @author Florent HAZARD <f.hazard@sowapps.com>
-- One database per installation. The context tables project current access
-- from the identity layer. External callers cannot create or select contexts.
CREATE TABLE organization (
    id uuid PRIMARY KEY,
    revision bigint NOT NULL DEFAULT 1 CHECK (revision > 0),
    enabled boolean NOT NULL DEFAULT true
);

CREATE TABLE membership (
    organization_id uuid NOT NULL REFERENCES organization,
    actor_id uuid NOT NULL,
    enabled boolean NOT NULL DEFAULT true,
    PRIMARY KEY (organization_id, actor_id)
);

CREATE TABLE device (
    id uuid PRIMARY KEY,
    organization_id uuid NOT NULL REFERENCES organization,
    owner_id uuid,
    name text NOT NULL CHECK (name <> ''),
    revision bigint NOT NULL DEFAULT 1 CHECK (revision > 0),
    revoked_at timestamptz,
    UNIQUE (organization_id, id),
    FOREIGN KEY (organization_id, owner_id) REFERENCES membership
);

CREATE TABLE contact_point (
    id uuid PRIMARY KEY,
    organization_id uuid NOT NULL REFERENCES organization,
    device_id uuid,
    actor_id uuid NOT NULL,
    instance_id uuid UNIQUE,
    name text NOT NULL CHECK (name <> ''),
    revision bigint NOT NULL DEFAULT 1 CHECK (revision > 0),
    capabilities jsonb NOT NULL DEFAULT '[]' CHECK (jsonb_typeof(capabilities) = 'array'),
    availability text NOT NULL DEFAULT 'unknown',
    observed_at timestamptz,
    ended_at timestamptz,
    UNIQUE (organization_id, id),
    FOREIGN KEY (organization_id, actor_id) REFERENCES membership,
    FOREIGN KEY (organization_id, device_id) REFERENCES device (organization_id, id)
);

CREATE TABLE access_context (
    id uuid PRIMARY KEY,
    organization_id uuid NOT NULL,
    actor_id uuid NOT NULL,
    represented_id uuid,
    client_id uuid NOT NULL,
    session_id uuid NOT NULL,
    delegation_id uuid,
    source_id uuid,
    channel text NOT NULL,
    expires_at timestamptz NOT NULL,
    revoked_at timestamptz,
    UNIQUE (organization_id, id),
    FOREIGN KEY (organization_id, actor_id) REFERENCES membership,
    FOREIGN KEY (organization_id, represented_id) REFERENCES membership,
    FOREIGN KEY (organization_id, source_id) REFERENCES contact_point (organization_id, id)
);

CREATE TABLE allowed_operation (
    context_id uuid NOT NULL REFERENCES access_context,
    operation text NOT NULL,
    major integer NOT NULL CHECK (major > 0),
    PRIMARY KEY (context_id, operation, major)
);

-- These are explicit intersections of permissions, not wildcards.
CREATE TABLE allowed_device (
    organization_id uuid NOT NULL,
    context_id uuid NOT NULL,
    device_id uuid NOT NULL,
    PRIMARY KEY (context_id, device_id),
    FOREIGN KEY (organization_id, context_id) REFERENCES access_context (organization_id, id),
    FOREIGN KEY (organization_id, device_id) REFERENCES device (organization_id, id)
);

CREATE TABLE allowed_contact (
    organization_id uuid NOT NULL,
    context_id uuid NOT NULL,
    contact_id uuid NOT NULL,
    PRIMARY KEY (context_id, contact_id),
    FOREIGN KEY (organization_id, context_id) REFERENCES access_context (organization_id, id),
    FOREIGN KEY (organization_id, contact_id) REFERENCES contact_point (organization_id, id)
);

CREATE TABLE list_cursor (
    id uuid PRIMARY KEY,
    context_id uuid NOT NULL REFERENCES access_context,
    operation text NOT NULL,
    major integer NOT NULL,
    query text NOT NULL,
    last_id uuid NOT NULL,
    expires_at timestamptz NOT NULL
);
CREATE INDEX list_cursor_expiry ON list_cursor (expires_at);
