-- @author Florent HAZARD <f.hazard@sowapps.com>
-- Separate the context's permission on one profile from the run's explicit choice.
ALTER TABLE launch_access ADD COLUMN hidden_names boolean NOT NULL DEFAULT false;
ALTER TABLE launch_run ADD COLUMN hidden_names boolean NOT NULL DEFAULT false;
