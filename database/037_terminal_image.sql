-- @author Florent HAZARD <f.hazard@sowapps.com>
-- Transient, single-use relay. Never include these rows in a backup.
CREATE UNLOGGED TABLE terminal_image (
    contact_id uuid PRIMARY KEY REFERENCES contact_point ON DELETE CASCADE,
    instance_id uuid NOT NULL,
    host_id uuid NOT NULL REFERENCES access_context ON DELETE CASCADE,
    announced_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    viewer_id uuid REFERENCES access_context ON DELETE CASCADE,
    ticket uuid UNIQUE,
    deadline timestamptz,
    claimed boolean NOT NULL DEFAULT false,
    image bytea CHECK (octet_length(image) BETWEEN 1 AND 1048576),
    CHECK ((ticket IS NULL) = (viewer_id IS NULL)),
    CHECK ((ticket IS NULL) = (deadline IS NULL)),
    CHECK (image IS NULL OR claimed AND ticket IS NOT NULL)
);
