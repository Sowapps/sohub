-- @author Florent HAZARD <f.hazard@sowapps.com>
-- Closing a form never creates an answer or changes the original message.
CREATE TABLE form_resolution (
    message_id uuid PRIMARY KEY,
    organization_id uuid NOT NULL,
    source_id uuid NOT NULL,
    request_id uuid NOT NULL,
    expires_at timestamptz NOT NULL,
    resolution text NOT NULL CHECK (resolution IN ('handled', 'closed')),
    created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    UNIQUE (source_id, request_id),
    FOREIGN KEY (organization_id, message_id) REFERENCES message (organization_id, id) ON DELETE CASCADE,
    FOREIGN KEY (organization_id, source_id) REFERENCES contact_point (organization_id, id)
);

CREATE TRIGGER form_resolution_signal AFTER INSERT ON form_resolution
    FOR EACH ROW EXECUTE FUNCTION sohub_signal_delivery();
