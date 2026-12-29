-- @author Florent HAZARD <f.hazard@sowapps.com>
-- A local continuation is bound to the exact predecessor. Never backfill past sessions.
ALTER TABLE sharing_choice ADD COLUMN predecessor uuid REFERENCES contact_point ON DELETE CASCADE;
