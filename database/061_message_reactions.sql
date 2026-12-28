-- @author Florent HAZARD <f.hazard@sowapps.com>
-- Each endpoint keeps its own revision even when it clears the last emoji.
CREATE TABLE message_reaction (
    organization_id uuid NOT NULL,
    message_id uuid NOT NULL,
    source_id uuid NOT NULL,
    revision bigint NOT NULL CHECK (revision > 0),
    emojis jsonb NOT NULL CHECK (jsonb_typeof(emojis) = 'array'),
    comment text CHECK (comment IS NULL OR (char_length(comment) BETWEEN 1 AND 120 AND emojis <> '[]'::jsonb)),
    PRIMARY KEY (message_id, source_id),
    FOREIGN KEY (organization_id, message_id) REFERENCES message (organization_id, id) ON DELETE CASCADE,
    FOREIGN KEY (organization_id, source_id) REFERENCES contact_point (organization_id, id)
);

-- Retain only the request fingerprint during its retry window. Superseded
-- comments must not be recoverable from a receipt.
CREATE TABLE message_reaction_request (
    id uuid PRIMARY KEY,
    message_id uuid NOT NULL,
    source_id uuid NOT NULL,
    request_id uuid NOT NULL,
    intent text NOT NULL,
    expires_at timestamptz NOT NULL,
    UNIQUE (source_id, request_id),
    FOREIGN KEY (message_id, source_id) REFERENCES message_reaction ON DELETE CASCADE
);
CREATE INDEX message_reaction_expiry ON message_reaction_request (expires_at);
CREATE INDEX message_reaction_receipts ON message_reaction_request (message_id, source_id);

-- Refresh the two views after commit, without creating any delivery or wake.
CREATE TRIGGER reaction_signal AFTER INSERT OR UPDATE ON message_reaction
    FOR EACH ROW EXECUTE FUNCTION sohub_signal_delivery();

CREATE FUNCTION forget_message_reactions() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    DELETE FROM message_reaction WHERE message_id=OLD.id;
    RETURN NULL;
END;
$$;
CREATE TRIGGER erase_message_reactions AFTER UPDATE OF content, withdrawn_at ON message
    FOR EACH ROW WHEN (NEW.content IS DISTINCT FROM OLD.content OR NEW.withdrawn_at IS NOT NULL)
    EXECUTE FUNCTION forget_message_reactions();

-- Account erasure redacts the person's outgoing messages. It must also
-- remove reactions to incoming messages, including the peer's comments.
CREATE FUNCTION forget_account_reactions() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    DELETE FROM message_reaction r USING message m, contact_point p
    WHERE m.id=r.message_id AND p.id IN (m.source_id, m.target_id) AND p.actor_id=OLD.actor_id;
    RETURN NULL;
END;
$$;
CREATE TRIGGER erase_account_reactions AFTER DELETE ON account
    FOR EACH ROW EXECUTE FUNCTION forget_account_reactions();
