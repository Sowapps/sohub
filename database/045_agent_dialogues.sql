-- @author Florent HAZARD <f.hazard@sowapps.com>
-- Private text between two live agent sessions of one operator, apart from the phone conversations.
-- A grant names one exact pair. A revoked grant is never reopened: granting again starts an empty one.
CREATE TABLE agent_dialogue (
    id uuid PRIMARY KEY,
    organization_id uuid NOT NULL,
    owner_id uuid NOT NULL,
    phone_id uuid NOT NULL,
    first_id uuid NOT NULL,
    second_id uuid NOT NULL,
    granted_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    revoked_at timestamptz,
    CHECK (first_id <> second_id),
    FOREIGN KEY (organization_id, owner_id) REFERENCES membership,
    FOREIGN KEY (organization_id, phone_id) REFERENCES contact_point (organization_id, id),
    FOREIGN KEY (organization_id, first_id) REFERENCES contact_point (organization_id, id),
    FOREIGN KEY (organization_id, second_id) REFERENCES contact_point (organization_id, id)
);
CREATE UNIQUE INDEX one_dialogue_per_pair ON agent_dialogue (least(first_id, second_id), greatest(first_id, second_id))
    WHERE revoked_at IS NULL;
CREATE INDEX dialogue_owner ON agent_dialogue (owner_id);
CREATE INDEX dialogue_first ON agent_dialogue (first_id) WHERE revoked_at IS NULL;
CREATE INDEX dialogue_second ON agent_dialogue (second_id) WHERE revoked_at IS NULL;

CREATE TABLE agent_dialogue_message (
    id uuid PRIMARY KEY,
    dialogue_id uuid NOT NULL REFERENCES agent_dialogue ON DELETE CASCADE,
    source_id uuid NOT NULL,
    request_id uuid NOT NULL,
    text text NOT NULL CHECK (octet_length(text) BETWEEN 1 AND 8192),
    in_reply_to uuid,
    expires_at timestamptz NOT NULL,
    created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    UNIQUE (source_id, request_id),
    UNIQUE (dialogue_id, id),
    FOREIGN KEY (dialogue_id, in_reply_to) REFERENCES agent_dialogue_message (dialogue_id, id)
);
CREATE INDEX dialogue_history ON agent_dialogue_message (dialogue_id, created_at, id);

-- Erasing a closed account removes its dialogues and their text within the same transaction.
CREATE FUNCTION forget_agent_dialogues() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    DELETE FROM agent_dialogue WHERE owner_id = OLD.actor_id;
    RETURN NULL;
END;
$$;
CREATE TRIGGER agent_dialogue_erasure AFTER DELETE ON account
    FOR EACH ROW EXECUTE FUNCTION forget_agent_dialogues();
