-- @author Florent HAZARD <f.hazard@sowapps.com>
-- One expiring observation per instance. No terminal output or input is stored.
CREATE TABLE session_activity (
    contact_id uuid PRIMARY KEY REFERENCES contact_point ON DELETE CASCADE,
    instance_id uuid NOT NULL,
    request_id uuid NOT NULL,
    state text NOT NULL CHECK (state IN ('idle','working','thinking','permission','question','draft','paused','error','unknown')),
    client text NOT NULL,
    server_name text,
    project text,
    observed_at timestamptz NOT NULL,
    intervention uuid
);
