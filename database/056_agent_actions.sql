-- @author Florent HAZARD <f.hazard@sowapps.com>
-- Current catalogue for a single binding. Even a withdrawn key retains its version.
CREATE TABLE agent_action (
    id uuid PRIMARY KEY,
    organization_id uuid NOT NULL,
    owner_id uuid NOT NULL,
    source_id uuid NOT NULL,
    contact_id uuid NOT NULL,
    instance_id uuid NOT NULL,
    name text NOT NULL,
    version integer NOT NULL CHECK (version > 0),
    revision integer NOT NULL CHECK (revision > 0),
    definition jsonb,
    UNIQUE (contact_id, instance_id, name),
    UNIQUE (organization_id, owner_id, source_id, contact_id, instance_id, id),
    FOREIGN KEY (organization_id, owner_id) REFERENCES membership,
    FOREIGN KEY (organization_id, source_id) REFERENCES contact_point (organization_id, id),
    FOREIGN KEY (organization_id, contact_id) REFERENCES contact_point (organization_id, id)
);

-- A task keeps the reviewed values and action identity across a subsequent edit.
CREATE TABLE agent_task (
    id uuid PRIMARY KEY,
    organization_id uuid NOT NULL,
    owner_id uuid NOT NULL,
    source_id uuid NOT NULL,
    contact_id uuid NOT NULL,
    instance_id uuid NOT NULL,
    action_id uuid NOT NULL,
    version integer NOT NULL CHECK (version > 0),
    revision integer NOT NULL CHECK (revision > 0),
    data jsonb NOT NULL,
    message_id uuid NOT NULL,
    created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    expires_at timestamptz NOT NULL,
    FOREIGN KEY (organization_id, owner_id, source_id, contact_id, instance_id, action_id)
        REFERENCES agent_action (organization_id, owner_id, source_id, contact_id, instance_id, id) ON DELETE CASCADE
);
CREATE INDEX agent_task_history ON agent_task (contact_id, instance_id, id);

-- Only an actual service notice can open tracking. No text pattern can create this link.
CREATE TABLE agent_task_notice (
    message_id uuid PRIMARY KEY REFERENCES message ON DELETE CASCADE,
    task_id uuid NOT NULL REFERENCES agent_task ON DELETE CASCADE DEFERRABLE INITIALLY DEFERRED,
    state text NOT NULL
);
CREATE INDEX agent_task_notices ON agent_task_notice (task_id);

-- The result of a repeated write never includes permission to begin work again.
CREATE TABLE agent_action_receipt (
    sender_id uuid NOT NULL,
    request_id uuid NOT NULL,
    action_id uuid NOT NULL REFERENCES agent_action ON DELETE CASCADE,
    intent text NOT NULL,
    receipt jsonb NOT NULL,
    PRIMARY KEY (sender_id, request_id)
);

CREATE FUNCTION forget_agent_actions() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    DELETE FROM agent_action WHERE owner_id = OLD.actor_id;
    RETURN NULL;
END;
$$;
CREATE TRIGGER agent_action_erasure AFTER DELETE ON account
    FOR EACH ROW EXECUTE FUNCTION forget_agent_actions();
