-- @author Florent HAZARD <f.hazard@sowapps.com>
-- A generation cannot return even if a process later reuses an earlier link.
ALTER TABLE terminal_cancel ADD COLUMN generation uuid NOT NULL DEFAULT gen_random_uuid(),
    ADD COLUMN last_claimed_prompt uuid;

CREATE UNLOGGED TABLE terminal_permission (
    contact_id uuid NOT NULL REFERENCES terminal_cancel ON DELETE CASCADE,
    generation uuid NOT NULL,
    driver_id uuid UNIQUE,
    prompt uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    content text,
    viewer_id uuid REFERENCES access_context ON DELETE CASCADE,
    ticket uuid UNIQUE,
    choice smallint CHECK (choice BETWEEN 1 AND 9),
    state text NOT NULL CHECK (state IN ('open','pending','claimed','retired','answered','failed','unknown')),
    deadline timestamptz NOT NULL DEFAULT clock_timestamp()+interval '10 seconds',
    CHECK ((ticket IS NULL) = (viewer_id IS NULL)),
    CHECK (ticket IS NOT NULL OR state IN ('open','retired')),
    CHECK (driver_id IS NOT NULL OR state='retired'),
    CHECK ((content IS NOT NULL) = (state IN ('open','pending'))),
    CHECK ((choice IS NOT NULL) = (state='pending'))
);
CREATE UNIQUE INDEX terminal_permission_live ON terminal_permission (contact_id)
    WHERE state IN ('open','pending','claimed');
CREATE INDEX terminal_permission_expiry ON terminal_permission (deadline);
