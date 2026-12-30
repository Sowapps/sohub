-- @author Florent HAZARD <f.hazard@sowapps.com>
-- Store overrides only. An empty revision still protects against stale writes.
CREATE TABLE reception_choice (
    scope text NOT NULL CHECK (scope IN ('server', 'device', 'contact')),
    device_id uuid REFERENCES device ON DELETE CASCADE,
    contact_id uuid REFERENCES contact_point ON DELETE CASCADE,
    settings jsonb NOT NULL CHECK (jsonb_typeof(settings) = 'object'),
    revision bigint NOT NULL CHECK (revision > 0),
    CHECK ((scope = 'device') = (device_id IS NOT NULL)),
    CHECK ((scope = 'contact') = (contact_id IS NOT NULL)),
    UNIQUE NULLS NOT DISTINCT (scope, device_id, contact_id)
);
