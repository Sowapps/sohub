-- @author Florent HAZARD <f.hazard@sowapps.com>
-- Wake only the original approving browser, never the entire organization.
CREATE FUNCTION sohub_signal_activity() RETURNS trigger
LANGUAGE plpgsql AS $$
BEGIN
    IF TG_OP = 'UPDATE' AND NEW.state = OLD.state
        AND NEW.intervention IS NOT DISTINCT FROM OLD.intervention
        AND NEW.observed_at < OLD.observed_at + interval '15 seconds'
        AND (NEW.client, NEW.server_name, NEW.project) IS NOT DISTINCT FROM (OLD.client, OLD.server_name, OLD.project)
    THEN RETURN NULL;
    END IF;
    PERFORM pg_notify('sohub_change', json_build_object('o', owner.organization_id, 'p', owner.source_id)::text)
        FROM host_binding b
        JOIN managed_credential k ON k.context_id=b.context_id AND k.kind='host'
        JOIN access_context owner ON owner.id=k.issuer_id
        JOIN allowed_contact g ON g.context_id=owner.id AND g.contact_id=b.target_id
        WHERE b.target_id=NEW.contact_id AND b.instance_id=NEW.instance_id
            AND b.revoked_at IS NULL AND owner.revoked_at IS NULL AND owner.source_id IS NOT NULL;
    RETURN NULL;
END $$;

CREATE TRIGGER activity_signal AFTER INSERT OR UPDATE ON session_activity
    FOR EACH ROW EXECUTE FUNCTION sohub_signal_activity();
