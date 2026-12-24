-- @author Florent HAZARD <f.hazard@sowapps.com>
-- Preserve the previously authorized depth on already shared contacts.
ALTER TABLE session_sharing ADD COLUMN catch_up smallint NOT NULL DEFAULT 5
    CHECK (catch_up BETWEEN 1 AND 10);
UPDATE session_sharing SET catch_up = 1 WHERE mode <> 'explicit';
