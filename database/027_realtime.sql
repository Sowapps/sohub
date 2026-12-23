-- @author Florent HAZARD <f.hazard@sowapps.com>
-- Minimal change signals. PostgreSQL delivers a NOTIFY only after the writing
-- transaction commits and drops it on rollback. The payload names only the
-- organization and one contact point, never a message, a conversation or content.
-- delivery_status is a view over delivery, so state changes are observed on delivery.
CREATE FUNCTION sohub_signal_points(org uuid, source uuid, target uuid) RETURNS void
LANGUAGE plpgsql AS $$
DECLARE point uuid;
BEGIN
    FOR point IN SELECT DISTINCT p FROM unnest(ARRAY[source, target]) AS p LOOP
        PERFORM pg_notify('sohub_change', json_build_object('o', org, 'p', point)::text);
    END LOOP;
END $$;

CREATE FUNCTION sohub_signal_message() RETURNS trigger
LANGUAGE plpgsql AS $$
BEGIN
    PERFORM sohub_signal_points(NEW.organization_id, NEW.source_id, NEW.target_id);
    RETURN NULL;
END $$;

CREATE FUNCTION sohub_signal_delivery() RETURNS trigger
LANGUAGE plpgsql AS $$
BEGIN
    PERFORM sohub_signal_points(m.organization_id, m.source_id, m.target_id)
        FROM message m WHERE m.organization_id = NEW.organization_id AND m.id = NEW.message_id;
    RETURN NULL;
END $$;

CREATE TRIGGER message_signal AFTER INSERT ON message
    FOR EACH ROW EXECUTE FUNCTION sohub_signal_message();
CREATE TRIGGER delivery_signal AFTER INSERT OR UPDATE OF state, revision ON delivery
    FOR EACH ROW EXECUTE FUNCTION sohub_signal_delivery();
