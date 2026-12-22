-- @author Florent HAZARD <f.hazard@sowapps.com>
CREATE TABLE conversation (
    id uuid PRIMARY KEY,
    organization_id uuid NOT NULL REFERENCES organization,
    UNIQUE (organization_id, id)
);

CREATE TABLE message (
    id uuid PRIMARY KEY,
    organization_id uuid NOT NULL,
    conversation_id uuid NOT NULL,
    request_id uuid NOT NULL,
    actor_id uuid NOT NULL,
    represented_id uuid,
    client_id uuid NOT NULL,
    source_id uuid NOT NULL,
    target_id uuid NOT NULL,
    in_reply_to uuid,
    channel text NOT NULL,
    operation text NOT NULL,
    major integer NOT NULL,
    content jsonb NOT NULL,
    revision bigint NOT NULL DEFAULT 1,
    created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    expires_at timestamptz NOT NULL,
    UNIQUE (organization_id, id),
    UNIQUE NULLS NOT DISTINCT (organization_id, actor_id, represented_id, client_id, source_id, request_id),
    FOREIGN KEY (organization_id, source_id) REFERENCES contact_point (organization_id, id),
    FOREIGN KEY (organization_id, target_id) REFERENCES contact_point (organization_id, id),
    FOREIGN KEY (organization_id, conversation_id) REFERENCES conversation (organization_id, id),
    FOREIGN KEY (organization_id, in_reply_to) REFERENCES message (organization_id, id)
);

-- Only direct deliveries exist in this increment.
CREATE TABLE delivery (
    id uuid PRIMARY KEY,
    organization_id uuid NOT NULL,
    message_id uuid NOT NULL,
    revision bigint NOT NULL DEFAULT 1,
    state text NOT NULL DEFAULT 'recorded',
    changed_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    UNIQUE (organization_id, message_id),
    FOREIGN KEY (organization_id, message_id) REFERENCES message (organization_id, id),
    CHECK (state IN ('recorded', 'transmitted', 'received', 'read', 'expired', 'rejected', 'failed', 'unknown'))
);

CREATE INDEX pending_delivery ON delivery (organization_id, changed_at) WHERE state = 'recorded';

CREATE TABLE message_audit (
    message_id uuid PRIMARY KEY,
    organization_id uuid NOT NULL,
    context_id uuid NOT NULL,
    session_id uuid NOT NULL,
    delegation_id uuid,
    recorded_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    FOREIGN KEY (organization_id, message_id) REFERENCES message (organization_id, id),
    FOREIGN KEY (organization_id, context_id) REFERENCES access_context (organization_id, id)
);
