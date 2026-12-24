-- @author Florent HAZARD <f.hazard@sowapps.com>
-- A null contact is the person's default on every device. Retain the
-- revision on a return to inheritance so an old edit cannot recreate it.
CREATE TABLE message_timing (
    actor_id uuid NOT NULL REFERENCES person_access ON DELETE CASCADE,
    organization_id uuid,
    contact_id uuid,
    mode text NOT NULL CHECK (mode IN ('queue', 'steer', 'inherit')),
    revision bigint NOT NULL CHECK (revision > 0),
    UNIQUE NULLS NOT DISTINCT (actor_id, contact_id),
    CHECK ((contact_id IS NULL) = (organization_id IS NULL)),
    CHECK (mode <> 'inherit' OR contact_id IS NOT NULL),
    FOREIGN KEY (organization_id, actor_id) REFERENCES membership ON DELETE CASCADE,
    FOREIGN KEY (organization_id, contact_id) REFERENCES contact_point (organization_id, id) ON DELETE CASCADE
);
