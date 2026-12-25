-- @author Florent HAZARD <f.hazard@sowapps.com>
-- The sender took this message back before any terminal received it.
ALTER TABLE message ADD COLUMN withdrawn_at timestamptz;
