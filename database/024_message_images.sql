-- @author Florent HAZARD <f.hazard@sowapps.com>
CREATE TABLE message_image (
    id uuid PRIMARY KEY,
    organization_id uuid NOT NULL REFERENCES organization(id),
    source_id uuid NOT NULL REFERENCES contact_point(id),
    target_id uuid NOT NULL REFERENCES contact_point(id),
    instance_id uuid NOT NULL,
    storage_id uuid UNIQUE NOT NULL,
    size_bytes integer NOT NULL CHECK (size_bytes BETWEEN 1 AND 8388608),
    digest text NOT NULL,
    received integer NOT NULL DEFAULT 0 CHECK (received BETWEEN 0 AND size_bytes),
    media text,
    message_id uuid REFERENCES message(id),
    created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    CHECK ((received = size_bytes) = (media IS NOT NULL)),
    CHECK (message_id IS NULL OR media IS NOT NULL)
);
CREATE INDEX image_quota ON message_image(organization_id);
CREATE INDEX image_message ON message_image(message_id);
