-- @author Florent HAZARD <f.hazard@sowapps.com>
-- Optional observations. Never infer them for historical messages.
ALTER TABLE delivery ADD COLUMN referenced_at timestamptz, ADD COLUMN retrieved_at timestamptz;
CREATE TRIGGER text_receipt_signal AFTER UPDATE OF referenced_at, retrieved_at ON delivery
    FOR EACH ROW WHEN (OLD.referenced_at IS DISTINCT FROM NEW.referenced_at
                    OR OLD.retrieved_at IS DISTINCT FROM NEW.retrieved_at)
    EXECUTE FUNCTION sohub_signal_delivery();
