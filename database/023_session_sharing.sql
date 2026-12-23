-- @author Florent HAZARD <f.hazard@sowapps.com>
-- Only a newly opted-in adapter can create a shareable binding.
CREATE TABLE session_sharing (
    contact_id uuid PRIMARY KEY REFERENCES contact_point ON DELETE CASCADE,
    mode text NOT NULL DEFAULT 'explicit' CHECK (mode IN ('explicit','continuous','demand')),
    detail text NOT NULL DEFAULT 'dialogue' CHECK (detail IN ('final','dialogue','progress')),
    revision bigint NOT NULL DEFAULT 1,
    checked_at timestamptz,
    incomplete boolean NOT NULL DEFAULT false
);

ALTER TABLE message ADD COLUMN observed_as text CHECK (observed_as IN ('local','final','progress'));
ALTER TABLE message ADD COLUMN silent boolean NOT NULL DEFAULT false;

-- The web owner still needs a current contact grant and the original device.
INSERT INTO allowed_operation (context_id, operation, major)
SELECT a.id, permission, 1 FROM access_context a
CROSS JOIN (VALUES ('sessions.preferences'), ('sessions.configure')) names(permission)
WHERE a.channel = 'web' AND a.source_id IS NOT NULL AND a.revoked_at IS NULL
AND EXISTS (SELECT 1 FROM allowed_operation o WHERE o.context_id = a.id AND o.operation = 'messages.list' AND major = 1)
ON CONFLICT DO NOTHING;
