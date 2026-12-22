-- @author Florent HAZARD <f.hazard@sowapps.com>
-- Disposable Messenger transport. The authoritative state is in delivery.
CREATE TABLE delivery_work (
    delivery_id uuid PRIMARY KEY REFERENCES delivery ON DELETE CASCADE,
    queued_at timestamptz NOT NULL DEFAULT clock_timestamp()
);

CREATE INDEX pending_expiration ON message (expires_at, id);
CREATE INDEX attempt_expiration ON delivery_attempt (submit_before) WHERE outcome IS NULL;

CREATE VIEW pending_work AS
    SELECT d.id FROM delivery d
    JOIN message m ON m.id = d.message_id
    JOIN contact_point p ON p.id = m.target_id
    WHERE d.state = 'recorded' AND m.expires_at > statement_timestamp()
        AND p.ended_at IS NULL AND p.instance_id IS NOT DISTINCT FROM m.target_instance_id
        AND NOT EXISTS (
            SELECT 1 FROM delivery_attempt a
            WHERE a.delivery_id = d.id AND a.outcome IS DISTINCT FROM 'deferred'
        );

INSERT INTO delivery_work (delivery_id) SELECT id FROM pending_work;
