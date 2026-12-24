-- @author Florent HAZARD <f.hazard@sowapps.com>
-- Preserve the previously authorized depth on already shared contacts.
ALTER TABLE session_sharing ADD COLUMN catch_up smallint NOT NULL DEFAULT 5
    CHECK (catch_up BETWEEN 1 AND 10);
UPDATE session_sharing SET catch_up = 1 WHERE mode <> 'explicit';

-- An expanded window can fill holes before messages that have already arrived.
-- Keep the acceptance timestamp and all operational deadlines untouched.
ALTER TABLE message ADD COLUMN history_at timestamptz
    CHECK (history_at IS NULL OR (observed_as IS NOT NULL AND silent AND history_at <= created_at));
CREATE INDEX observed_peer_history ON message
    (organization_id, source_id, target_id, (coalesce(history_at,created_at)) DESC, id DESC);
