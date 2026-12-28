-- @author Florent HAZARD <f.hazard@sowapps.com>
-- Per subscription, a bounded set of in-flight identifiers and their kind. Never store content.
ALTER TABLE web_push ADD COLUMN pending_wakes jsonb NOT NULL DEFAULT '{}' CHECK (jsonb_typeof(pending_wakes) = 'object');
UPDATE web_push SET pending_wakes = CASE
    WHEN waking_for_intervention AND last_intervention IS NOT NULL
        THEN jsonb_build_object(last_intervention::text, 'permission'::text)
    WHEN last_delivery IS NOT NULL THEN jsonb_build_object(last_delivery::text, 'message'::text)
    ELSE '{}'::jsonb END
WHERE next_check > statement_timestamp() - interval '1 minute';

-- A worker retry must not consume the next signal. Revalidate the referenced incident or
-- delivery under the current subscription. Never cache the returned contact or notification.
CREATE TABLE push_wake_receipt (
    request_id uuid PRIMARY KEY,
    subscription_hash text NOT NULL,
    kind text NOT NULL DEFAULT 'empty' CHECK (kind IN ('empty','permission','reply','message','quota')),
    reference_id uuid,
    expires_at timestamptz NOT NULL DEFAULT clock_timestamp() + interval '30 seconds'
);
CREATE INDEX push_wake_expiry ON push_wake_receipt (expires_at);

-- A gone endpoint can no longer be sent to. Only its prior opt-in can authorize a replacement.
CREATE TABLE push_replacement (
    fingerprint text PRIMARY KEY,
    context_id uuid NOT NULL REFERENCES access_context ON DELETE CASCADE,
    expires_at timestamptz NOT NULL
);
CREATE INDEX push_replacement_expiry ON push_replacement (expires_at);

-- Device withdrawal invalidates even a recent replacement proof.
CREATE FUNCTION forget_device_push() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    DELETE FROM web_push w USING access_context a, contact_point p
        WHERE w.context_id=a.id AND a.source_id=p.id AND p.device_id=NEW.id;
    DELETE FROM push_replacement r USING access_context a, contact_point p
        WHERE r.context_id=a.id AND a.source_id=p.id AND p.device_id=NEW.id;
    RETURN NEW;
END;
$$;
CREATE TRIGGER forget_push AFTER UPDATE OF revoked_at ON device
    FOR EACH ROW WHEN (NEW.revoked_at IS NOT NULL) EXECUTE FUNCTION forget_device_push();
DELETE FROM web_push w USING access_context a, contact_point p, device d
    WHERE w.context_id=a.id AND a.source_id=p.id AND p.device_id=d.id AND d.revoked_at IS NOT NULL;
