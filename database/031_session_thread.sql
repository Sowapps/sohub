-- @author Florent HAZARD <f.hazard@sowapps.com>
-- A host's opaque continuity hint is never a routing address or a permission.
CREATE TABLE session_thread (
    contact_id uuid PRIMARY KEY REFERENCES contact_point ON DELETE CASCADE,
    thread_key text NOT NULL CHECK (thread_key ~ '^[0-9a-f]{64}$')
);
