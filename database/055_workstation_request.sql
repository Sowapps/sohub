-- @author Florent HAZARD <f.hazard@sowapps.com>
-- Public material only. No relation to a contact, principal or grant.
CREATE TABLE workstation_request (
    receipt text PRIMARY KEY CHECK (receipt ~ '^[0-9a-f]{32}$'),
    received_at timestamptz NOT NULL DEFAULT statement_timestamp(),
    host_print text NOT NULL CHECK (host_print ~ '^[0-9a-f]{64}$'),
    lease_print text NOT NULL CHECK (lease_print ~ '^[0-9a-f]{64}$'),
    session_print text NOT NULL CHECK (session_print ~ '^[0-9a-f]{64}$'),
    UNIQUE (host_print, lease_print, session_print),
    CHECK (host_print <> lease_print AND lease_print <> session_print AND host_print <> session_print)
);
