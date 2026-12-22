-- @author Florent HAZARD <f.hazard@sowapps.com>
-- Approved assignments come from the host registration layer.
-- A new run or a new access context requires its own binding.
CREATE TABLE host_binding (
    organization_id uuid NOT NULL,
    context_id uuid NOT NULL,
    target_id uuid NOT NULL,
    instance_id uuid NOT NULL,
    revoked_at timestamptz,
    PRIMARY KEY (organization_id, context_id, target_id),
    FOREIGN KEY (organization_id, context_id) REFERENCES access_context (organization_id, id),
    FOREIGN KEY (organization_id, target_id) REFERENCES contact_point (organization_id, id)
);
CREATE UNIQUE INDEX one_live_host ON host_binding (target_id) WHERE revoked_at IS NULL;

CREATE TABLE delivery_attempt (
    id uuid PRIMARY KEY,
    organization_id uuid NOT NULL,
    context_id uuid NOT NULL,
    delivery_id uuid NOT NULL REFERENCES delivery,
    instance_id uuid NOT NULL,
    request_id uuid NOT NULL,
    request_expires_at timestamptz NOT NULL,
    expected_revision bigint NOT NULL,
    submit_before timestamptz NOT NULL,
    created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    outcome text CHECK (outcome IN ('deferred','transmitted','failed','unknown')),
    FOREIGN KEY (organization_id, context_id) REFERENCES access_context (organization_id, id),
    UNIQUE (context_id, request_id),
    UNIQUE (delivery_id, expected_revision)
);
CREATE UNIQUE INDEX one_handoff ON delivery_attempt (delivery_id) WHERE outcome IS DISTINCT FROM 'deferred';

CREATE TABLE delivery_evidence (
    context_id uuid NOT NULL REFERENCES access_context,
    request_id uuid NOT NULL,
    attempt_id uuid NOT NULL REFERENCES delivery_attempt,
    expected_revision bigint NOT NULL,
    expires_at timestamptz NOT NULL,
    evidence text NOT NULL CHECK (evidence IN ('deferred','transmitted','failed','unknown')),
    observed_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    PRIMARY KEY (context_id, request_id),
    UNIQUE (attempt_id, expected_revision)
);

-- A missing acknowledgement can never authorize another external write.
CREATE VIEW delivery_status AS
    SELECT d.id, d.message_id, d.organization_id, d.revision,
        CASE
            WHEN d.state <> 'recorded' THEN d.state
            WHEN a.id IS NOT NULL AND a.submit_before <= statement_timestamp() THEN 'unknown'
            WHEN a.id IS NULL AND m.expires_at <= statement_timestamp() THEN 'expired'
            ELSE d.state
        END AS state
    FROM delivery d JOIN message m ON m.id = d.message_id
    LEFT JOIN delivery_attempt a ON a.delivery_id = d.id AND a.outcome IS NULL;

-- An older pending message without a recorded instance cannot be dispatched
-- to whichever process happens to be running at migration time.
ALTER TABLE message ADD COLUMN target_instance_id uuid;
ALTER TABLE contact_point ADD UNIQUE (id, instance_id);
ALTER TABLE message ADD FOREIGN KEY (target_id, target_instance_id) REFERENCES contact_point (id, instance_id);
