-- @author Florent HAZARD <f.hazard@sowapps.com>
CREATE TABLE assistant_consent (
    id uuid PRIMARY KEY,
    owner_id uuid NOT NULL REFERENCES access_context,
    context_id uuid UNIQUE NOT NULL REFERENCES access_context,
    resource text NOT NULL,
    last_used_at timestamptz
);
ALTER TABLE authorization_code ADD COLUMN consent_id uuid REFERENCES assistant_consent;
ALTER TABLE app_grant ADD COLUMN consent_id uuid UNIQUE REFERENCES assistant_consent;

CREATE FUNCTION revoke_assistant() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    UPDATE access_context SET revoked_at = clock_timestamp()
        WHERE id = (SELECT context_id FROM assistant_consent WHERE id = NEW.consent_id) AND revoked_at IS NULL;
    RETURN NULL;
END;
$$;
CREATE TRIGGER assistant_closed AFTER UPDATE OF revoked_at ON app_grant
    FOR EACH ROW WHEN (NEW.consent_id IS NOT NULL AND NEW.revoked_at IS NOT NULL)
    EXECUTE FUNCTION revoke_assistant();

CREATE FUNCTION end_delegations() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    UPDATE access_context SET revoked_at = clock_timestamp()
        WHERE id IN (SELECT context_id FROM assistant_consent WHERE owner_id = NEW.id) AND revoked_at IS NULL;
    RETURN NULL;
END;
$$;
CREATE TRIGGER owner_closed AFTER UPDATE OF revoked_at ON access_context
    FOR EACH ROW WHEN (OLD.revoked_at IS NULL AND NEW.revoked_at IS NOT NULL)
    EXECUTE FUNCTION end_delegations();
