-- @author Florent HAZARD <f.hazard@sowapps.com>
-- Bind a relation to a consent, never to the current name or the next
-- participant proposed by registration. Preserve exact historical pairs.
-- Account erasure revokes the dialogue before removing the connection.
ALTER TABLE agent_dialogue ADD COLUMN assistant_id uuid REFERENCES assistant_channel(consent_id) ON DELETE SET NULL;
ALTER TABLE assistant_channel ADD COLUMN peer_revision uuid NOT NULL DEFAULT gen_random_uuid();
UPDATE agent_dialogue d SET assistant_id=ch.consent_id
FROM assistant_channel ch JOIN assistant_registration r USING (client_id)
WHERE ch.peer_allowed AND ch.dialogue_id=d.id AND ch.contact_id=d.first_id
    AND r.peer_id=d.second_id AND r.organization_id=d.organization_id
    AND r.phone_id=d.phone_id AND r.owner_id=d.owner_id;
CREATE INDEX assistant_dialogues ON agent_dialogue(assistant_id) WHERE assistant_id IS NOT NULL;
CREATE VIEW active_assistant_dialogue AS
SELECT ch.consent_id, d.id AS dialogue_id, d.second_id AS peer_id
FROM assistant_channel ch JOIN assistant_registration r USING (client_id)
JOIN agent_dialogue d ON d.assistant_id=ch.consent_id AND d.first_id=ch.contact_id
    AND d.organization_id=r.organization_id AND d.owner_id=r.owner_id AND d.phone_id=r.phone_id
WHERE d.revoked_at IS NULL;

CREATE OR REPLACE FUNCTION retire_assistant_peer() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    IF NEW.assistant_id IS NULL THEN RETURN NULL; END IF;
    UPDATE assistant_channel SET peer_revision=gen_random_uuid() WHERE consent_id=NEW.assistant_id;
    DELETE FROM assistant_subscription s WHERE s.consent_id=NEW.assistant_id AND s.stream='peer'
        AND NOT EXISTS (SELECT FROM active_assistant_dialogue WHERE consent_id=NEW.assistant_id);
    RETURN NULL;
END;
$$;

CREATE OR REPLACE FUNCTION retire_assistant_channel() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    UPDATE agent_dialogue SET revoked_at=NEW.revoked_at
        WHERE assistant_id=NEW.delegation_id AND revoked_at IS NULL;
    DELETE FROM assistant_subscription WHERE consent_id=NEW.delegation_id;
    RETURN NULL;
END;
$$;
