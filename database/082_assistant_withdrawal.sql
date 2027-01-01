-- @author Florent HAZARD <f.hazard@sowapps.com>
-- Keep a disabled cloud principal in history without turning it into a
-- sendable contact. Expiry has no write event, so check it at read time.
ALTER VIEW unavailable_session RENAME TO unavailable_managed_session;
CREATE VIEW unavailable_session AS
SELECT contact_id FROM unavailable_managed_session
UNION ALL
SELECT ch.contact_id FROM assistant_channel ch
JOIN assistant_consent a ON a.id=ch.consent_id
JOIN access_context cloud ON cloud.id=a.context_id
JOIN access_context owner ON owner.id=a.owner_id
JOIN relying_party client ON client.id=ch.client_id
WHERE cloud.revoked_at IS NOT NULL OR owner.revoked_at IS NOT NULL
    OR least(cloud.expires_at,owner.expires_at)<=clock_timestamp()
    OR NOT client.enabled;

-- Only the peer stream shares the lifetime of a dialogue.
CREATE FUNCTION retire_assistant_peer() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    DELETE FROM assistant_subscription s USING assistant_channel ch
        WHERE ch.dialogue_id=NEW.id AND ch.consent_id=s.consent_id AND s.stream='peer';
    RETURN NULL;
END;
$$;
CREATE TRIGGER assistant_peer_withdrawn AFTER UPDATE OF revoked_at ON agent_dialogue
    FOR EACH ROW WHEN (OLD.revoked_at IS NULL AND NEW.revoked_at IS NOT NULL)
    EXECUTE FUNCTION retire_assistant_peer();

-- Covers account withdrawal, owner revocation and detected refresh reuse.
CREATE FUNCTION retire_assistant_channel() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    UPDATE agent_dialogue d SET revoked_at=NEW.revoked_at FROM assistant_channel ch
        WHERE ch.consent_id=NEW.delegation_id AND d.id=ch.dialogue_id AND d.revoked_at IS NULL;
    DELETE FROM assistant_subscription WHERE consent_id=NEW.delegation_id;
    RETURN NULL;
END;
$$;
CREATE TRIGGER assistant_access_withdrawn AFTER UPDATE OF revoked_at ON access_context
    FOR EACH ROW WHEN (NEW.delegation_id IS NOT NULL AND OLD.revoked_at IS NULL AND NEW.revoked_at IS NOT NULL)
    EXECUTE FUNCTION retire_assistant_channel();
