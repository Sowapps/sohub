-- @author Florent HAZARD <f.hazard@sowapps.com>
-- Only new chat consents bind an account login independently of the phone
-- view. Neither directory grants nor earlier chat grants gain time or rights.
ALTER TABLE assistant_consent ADD COLUMN account_login_id uuid REFERENCES login_session;
CREATE INDEX assistant_account_login ON assistant_consent (account_login_id) WHERE account_login_id IS NOT NULL;

-- A phone can be asleep. Its pairing and explicit rights must still exist.
-- Never use this projection to authenticate a browser.
CREATE VIEW assistant_phone AS
SELECT c.*, w.device_hash, w.login_id AS phone_login, l.deadline AS login_deadline
FROM access_context c
JOIN web_login w ON w.context_id=c.id
JOIN login_session l ON l.id=w.login_id AND l.actor_id=c.actor_id AND l.revoked_at IS NULL
JOIN person_access u ON u.actor_id=c.actor_id AND u.usable
JOIN organization o ON o.id=c.organization_id AND o.enabled
JOIN membership m ON m.organization_id=c.organization_id AND m.actor_id=c.actor_id AND m.enabled
JOIN contact_point p ON p.id=c.source_id AND p.actor_id=c.actor_id AND p.ended_at IS NULL
JOIN device d ON d.id=p.device_id AND d.owner_id=c.actor_id AND d.revoked_at IS NULL
JOIN allowed_device g ON g.device_id=d.id AND g.context_id=c.id
WHERE c.channel IN ('web','phone') AND c.represented_id IS NULL AND c.delegation_id IS NULL
    AND c.revoked_at IS NULL;

-- Explicit sign-out of the consenting browser also closes the cloud
-- principal, including its subscriptions, even when it was a different PC.
CREATE FUNCTION close_assistant_login() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    UPDATE access_context c SET revoked_at=clock_timestamp()
    FROM assistant_consent a WHERE a.account_login_id=NEW.id AND c.id=a.context_id AND c.revoked_at IS NULL;
    RETURN NULL;
END;
$$;
CREATE TRIGGER assistant_login_closed AFTER UPDATE OF revoked_at ON login_session
    FOR EACH ROW WHEN (OLD.revoked_at IS NULL AND NEW.revoked_at IS NOT NULL)
    EXECUTE FUNCTION close_assistant_login();

CREATE OR REPLACE VIEW unavailable_session AS
SELECT contact_id FROM unavailable_managed_session
UNION ALL
SELECT ch.contact_id FROM assistant_channel ch
JOIN assistant_consent a ON a.id=ch.consent_id
JOIN access_context cloud ON cloud.id=a.context_id
JOIN access_context owner ON owner.id=a.owner_id
JOIN relying_party client ON client.id=ch.client_id
WHERE cloud.revoked_at IS NOT NULL OR owner.revoked_at IS NOT NULL
    OR cloud.expires_at<=clock_timestamp() OR NOT client.enabled
    OR CASE WHEN a.account_login_id IS NULL THEN owner.expires_at<=clock_timestamp()
            ELSE NOT EXISTS (SELECT FROM assistant_phone phone WHERE phone.id=owner.id) END;
