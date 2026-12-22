-- @author Florent HAZARD <f.hazard@sowapps.com>
-- The 2025 HTTP dialogue has an explicit lifecycle. Its session handle
-- never replaces authentication and has no role in the 2026 dialogue.
CREATE TABLE mcp_session (
    id uuid PRIMARY KEY,
    context_id uuid NOT NULL REFERENCES access_context,
    initialized boolean NOT NULL DEFAULT false,
    expires_at timestamptz NOT NULL
);
CREATE INDEX mcp_session_expiry ON mcp_session (expires_at);
