-- @author Florent HAZARD <f.hazard@sowapps.com>
-- First selection for an authenticated assistant inbox response. No inferred history.
ALTER TABLE delivery ADD COLUMN assistant_requested_at timestamptz;
