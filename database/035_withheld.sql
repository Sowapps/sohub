-- @author Florent HAZARD <f.hazard@sowapps.com>
-- A local user joined a remote turn. This evidence never authorizes replay.
ALTER TABLE delivery ADD COLUMN withheld_at timestamptz;
CREATE TRIGGER withholding_signal AFTER UPDATE OF withheld_at ON delivery
    FOR EACH ROW WHEN (OLD.withheld_at IS DISTINCT FROM NEW.withheld_at)
    EXECUTE FUNCTION sohub_signal_delivery();
