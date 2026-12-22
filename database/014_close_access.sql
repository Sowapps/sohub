-- @author Florent HAZARD <f.hazard@sowapps.com>
CREATE INDEX mcp_by_context ON mcp_session (context_id);

CREATE FUNCTION close_context_sessions() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    DELETE FROM mcp_session WHERE context_id = NEW.id;
    RETURN NULL;
END;
$$;

CREATE TRIGGER close_sessions AFTER UPDATE OF revoked_at ON access_context
    FOR EACH ROW WHEN (OLD.revoked_at IS NULL AND NEW.revoked_at IS NOT NULL)
    EXECUTE FUNCTION close_context_sessions();
