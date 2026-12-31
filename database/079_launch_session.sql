-- @author Florent HAZARD <f.hazard@sowapps.com>
-- Optional, immutable witness from the installation that performed a start.
-- Do not infer the result of earlier launches or retain a deleted contact.
CREATE TABLE launch_session (
    run_id uuid PRIMARY KEY REFERENCES launch_run ON DELETE CASCADE,
    contact_id uuid NOT NULL UNIQUE REFERENCES contact_point ON DELETE CASCADE,
    instance_id uuid NOT NULL
);
