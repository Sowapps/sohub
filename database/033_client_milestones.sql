-- @author Florent HAZARD <f.hazard@sowapps.com>
-- Advisory observations do not change the dispatch state or authorize a retry.
ALTER TABLE session_activity ADD COLUMN milestone_key text;
ALTER TABLE delivery ADD COLUMN queued_at timestamptz, ADD COLUMN started_at timestamptz;
CREATE TRIGGER milestone_signal AFTER UPDATE OF queued_at, started_at ON delivery
    FOR EACH ROW EXECUTE FUNCTION sohub_signal_delivery();
