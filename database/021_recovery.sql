-- @author Florent HAZARD <f.hazard@sowapps.com>
-- Excluded from logical exports. An absent row never authorizes service.
CREATE TABLE recovery_state (
    singleton boolean PRIMARY KEY DEFAULT true CHECK (singleton),
    checkpoint_id uuid
);
INSERT INTO recovery_state DEFAULT VALUES;
