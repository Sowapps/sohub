-- @author Florent HAZARD <f.hazard@sowapps.com>
-- Provisioned locally. A renewal can only extend this one existing pair.
CREATE TABLE workstation_lease (
    fingerprint text PRIMARY KEY CHECK (fingerprint ~ '^[0-9a-f]{64}$'),
    host_id uuid UNIQUE NOT NULL REFERENCES access_context ON DELETE CASCADE,
    session_id uuid UNIQUE NOT NULL REFERENCES access_context ON DELETE CASCADE,
    contact_id uuid UNIQUE NOT NULL REFERENCES contact_point ON DELETE CASCADE,
    instance_id uuid NOT NULL,
    recipient_id uuid NOT NULL REFERENCES contact_point ON DELETE CASCADE
);
