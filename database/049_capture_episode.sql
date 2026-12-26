-- @author Florent HAZARD <f.hazard@sowapps.com>
-- No pixels, message bodies or terminal text in this durable guard.
ALTER TABLE session_activity
    ADD COLUMN capture_episode uuid,
    ADD COLUMN episode_since timestamptz,
    ADD COLUMN known_since timestamptz,
    ADD COLUMN capture_issued boolean NOT NULL DEFAULT false;
ALTER TABLE terminal_image ADD COLUMN automatic_episode uuid;

-- Silence and reconnecting a reader cannot re-arm a capture. Require a
-- continuous run of fresh positive observations before clearing the guard.
CREATE FUNCTION sohub_capture_episode() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    IF TG_OP='INSERT' OR OLD.instance_id<>NEW.instance_id THEN
        NEW.capture_episode=NULL;
        NEW.episode_since=NULL;
        NEW.known_since=NULL;
        NEW.capture_issued=false;
    END IF;
    IF NEW.state='unknown' THEN
        NEW.known_since=NULL;
        IF NEW.capture_episode IS NULL THEN
            NEW.capture_episode=gen_random_uuid();
        END IF;
        IF NEW.episode_since IS NULL OR NEW.observed_at-OLD.observed_at>interval '15 seconds' THEN
            NEW.episode_since=NEW.observed_at;
        END IF;
    ELSIF NEW.state='paused' THEN
        NEW.episode_since=NULL;
        NEW.known_since=NULL;
    ELSIF NEW.capture_episode IS NOT NULL THEN
        NEW.episode_since=NULL;
        IF NEW.known_since IS NULL OR NEW.observed_at-OLD.observed_at>interval '15 seconds' THEN
            NEW.known_since=NEW.observed_at;
        ELSIF NEW.observed_at-NEW.known_since>=interval '8 seconds' THEN
            NEW.capture_episode=NULL;
            NEW.known_since=NULL;
            NEW.capture_issued=false;
        END IF;
    END IF;
    RETURN NEW;
END $$;
CREATE TRIGGER capture_episode BEFORE INSERT OR UPDATE OF state,observed_at,instance_id ON session_activity
    FOR EACH ROW EXECUTE FUNCTION sohub_capture_episode();
