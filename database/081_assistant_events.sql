-- @author Florent HAZARD <f.hazard@sowapps.com>
ALTER TABLE assistant_channel ADD COLUMN events_allowed boolean NOT NULL DEFAULT false;

-- Exactly one destination per channel and authorized stream. The encrypted
-- value binds the callback, signing material and temporary rotation key.
CREATE TABLE assistant_subscription (
    id text PRIMARY KEY,
    consent_id uuid NOT NULL REFERENCES assistant_channel,
    stream text NOT NULL CHECK (stream IN ('personal','peer')),
    sealed text NOT NULL,
    verified_at timestamptz NOT NULL,
    starts_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    expires_at timestamptz NOT NULL,
    UNIQUE (consent_id,stream)
);
CREATE TABLE assistant_notification (
    subscription_id text NOT NULL REFERENCES assistant_subscription ON DELETE CASCADE,
    message_id uuid NOT NULL,
    attempts smallint NOT NULL DEFAULT 0,
    next_at timestamptz,
    accepted_at timestamptz,
    http_status smallint,
    PRIMARY KEY (subscription_id, message_id)
);
CREATE INDEX assistant_deadline ON assistant_subscription (expires_at);
