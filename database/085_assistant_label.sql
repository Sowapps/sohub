-- @author Florent HAZARD <f.hazard@sowapps.com>
-- Existing grants stay unnamed. This metadata never participates in authorization.
ALTER TABLE assistant_channel ADD COLUMN declared_name text;
