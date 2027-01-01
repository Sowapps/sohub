-- @author Florent HAZARD <f.hazard@sowapps.com>
-- Keep the sender's choice separate from the request (requested_until)
-- and the effective handoff deadline (expires_at, shortened by withdrawal).
-- Existing rows keep their deadlines and delivery states.
ALTER TABLE message ADD COLUMN message_expires_at timestamptz;
ALTER TABLE message ADD CONSTRAINT message_lifetime CHECK (
    (isfinite(expires_at) OR (expires_at = 'infinity' AND requested_until IS NOT NULL))
    AND (message_expires_at IS NULL OR (isfinite(message_expires_at)
        AND requested_until IS NOT NULL AND expires_at <= message_expires_at))
);
