-- @author Florent HAZARD <f.hazard@sowapps.com>
-- One person's own filing. It neither ends a session nor changes what it may send or receive.
-- The key follows the conversation across connections, or the contact when no thread is known.
CREATE TABLE session_filed (
    actor_id uuid NOT NULL,
    organization_id uuid NOT NULL REFERENCES organization ON DELETE CASCADE,
    thread text NOT NULL,
    filed_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    PRIMARY KEY (actor_id, organization_id, thread)
);
