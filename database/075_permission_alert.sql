-- @author Florent HAZARD <f.hazard@sowapps.com>
-- A retired offer stays bound even after the corresponding private receipt is purged.
ALTER TABLE session_activity ADD COLUMN permission_offer boolean NOT NULL DEFAULT false;
