-- @author Florent HAZARD <f.hazard@sowapps.com>
-- One short exchange per contact. Discard the content as soon as the session reads it.
CREATE UNLOGGED TABLE saved_capture (
    contact_id uuid PRIMARY KEY REFERENCES contact_point ON DELETE CASCADE,
    instance_id uuid NOT NULL,
    context_id uuid NOT NULL REFERENCES access_context ON DELETE CASCADE,
    viewer_id uuid NOT NULL REFERENCES access_context ON DELETE CASCADE,
    request_id uuid NOT NULL,
    image_id uuid,
    deadline timestamptz NOT NULL DEFAULT clock_timestamp() + interval '20 seconds',
    state text NOT NULL DEFAULT 'pending' CHECK (state IN ('pending','ready','denied','consumed')),
    items jsonb CHECK (jsonb_typeof(items)='array' AND jsonb_array_length(items)<=50),
    image bytea CHECK (octet_length(image) BETWEEN 1 AND 1048576),
    recent uuid[] NOT NULL DEFAULT '{}' CHECK (cardinality(recent)<=64),
    CHECK ((items IS NOT NULL) = (state='ready' AND image_id IS NULL)),
    CHECK ((image IS NOT NULL) = (state='ready' AND image_id IS NOT NULL))
);
CREATE INDEX saved_capture_pending ON saved_capture (viewer_id, deadline) WHERE state='pending';
