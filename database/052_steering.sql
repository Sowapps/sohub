-- @author Florent HAZARD <f.hazard@sowapps.com>
-- Only the most recent report from a live session. It cannot change a delivery.
ALTER TABLE session_activity
    ADD COLUMN steer_blocked_message uuid,
    ADD COLUMN steer_reason text CHECK (steer_reason IN ('editor','queue','unsupported','unconfirmed')),
    ADD CHECK ((steer_reason IS NULL) = (steer_blocked_message IS NULL));
