-- @author Florent HAZARD <f.hazard@sowapps.com>
-- One live host process and at most one manual action per contact. Never restore actions.
CREATE UNLOGGED TABLE terminal_cancel (
    contact_id uuid PRIMARY KEY REFERENCES contact_point ON DELETE CASCADE,
    instance_id uuid NOT NULL,
    host_id uuid NOT NULL REFERENCES access_context ON DELETE CASCADE,
    link uuid NOT NULL,
    client text NOT NULL CHECK (client ~ '^[a-z][a-z0-9_-]{0,31}$'),
    auto_supported boolean NOT NULL,
    announced_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    challenge uuid,
    challenger uuid REFERENCES access_context ON DELETE CASCADE,
    valid_until timestamptz,
    ticket uuid UNIQUE,
    viewer_id uuid REFERENCES access_context ON DELETE CASCADE,
    deadline timestamptz,
    state text CHECK (state IN ('pending','claimed','failed','unknown','sent','dismissed')),
    next_press timestamptz,
    CHECK ((ticket IS NULL) = (viewer_id IS NULL)),
    CHECK ((ticket IS NULL) = (deadline IS NULL)),
    CHECK ((ticket IS NULL) = (state IS NULL))
);

-- A missing preference always means off.
CREATE TABLE automatic_cancel (
    organization_id uuid NOT NULL,
    actor_id uuid NOT NULL,
    client text NOT NULL CHECK (client ~ '^[a-z][a-z0-9_-]{0,31}$'),
    PRIMARY KEY (organization_id, actor_id, client),
    FOREIGN KEY (organization_id, actor_id) REFERENCES membership ON DELETE CASCADE
);

-- This authorization is single-use even after a relay or database restart.
CREATE TABLE automatic_cancel_used (
    delivery_id uuid PRIMARY KEY REFERENCES delivery ON DELETE CASCADE
);
