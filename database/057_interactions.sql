-- @author Florent HAZARD <f.hazard@sowapps.com>
-- Keep the existing projections and unique answer index. Replace the check atomically.
ALTER TABLE message DROP CONSTRAINT message_form_shape, ADD CONSTRAINT message_form_shape CHECK (
    NOT (jsonb_exists(content, 'form') AND jsonb_exists(content, 'answers'))
    AND (NOT jsonb_exists(content, 'parts') OR jsonb_exists(content, 'form'))
    AND jsonb_exists(content, 'parts') = jsonb_exists(content, 'caption')
    AND (NOT jsonb_exists(content, 'form') OR (
        jsonb_typeof(content->'form') = 'array' AND jsonb_array_length(content->'form') BETWEEN 1 AND 32
        AND NOT jsonb_exists(content, 'timing')
        AND CASE WHEN jsonb_exists(content, 'parts') THEN
            jsonb_typeof(content->'caption') = 'boolean'
            AND CASE WHEN jsonb_exists(content, 'images') THEN
                in_reply_to IS NOT NULL AND content->'parts' = '["images","interaction"]'::jsonb
                AND jsonb_typeof(content->'images') = 'array' AND jsonb_array_length(content->'images') BETWEEN 1 AND 4
            ELSE content->'parts' = '["interaction"]'::jsonb END
        ELSE in_reply_to IS NULL AND NOT jsonb_exists(content, 'images') END))
    AND (NOT jsonb_exists(content, 'answers') OR (
        jsonb_typeof(content->'answers') = 'array' AND jsonb_array_length(content->'answers') BETWEEN 1 AND 32
        AND in_reply_to IS NOT NULL
        AND NOT jsonb_exists(content, 'timing') AND NOT jsonb_exists(content, 'images')))
);

-- Uploaded bytes remain in the private blob store. Never allocate a public path.
CREATE TABLE form_file (
    id uuid PRIMARY KEY,
    organization_id uuid NOT NULL REFERENCES organization,
    owner_id uuid NOT NULL,
    source_id uuid NOT NULL REFERENCES contact_point,
    target_id uuid NOT NULL REFERENCES contact_point,
    instance_id uuid NOT NULL,
    storage_id uuid UNIQUE NOT NULL,
    filename text NOT NULL,
    size_bytes integer NOT NULL CHECK (size_bytes BETWEEN 1 AND 8388608),
    digest text NOT NULL,
    media text NOT NULL,
    received integer NOT NULL DEFAULT 0 CHECK (received BETWEEN 0 AND size_bytes),
    reference_id uuid,
    expires_at timestamptz NOT NULL DEFAULT clock_timestamp() + interval '24 hours',
    FOREIGN KEY (organization_id,owner_id) REFERENCES membership(organization_id,actor_id)
);
CREATE INDEX form_file_usage ON form_file(organization_id, expires_at);
CREATE INDEX form_file_reference ON form_file(reference_id);

-- No saved answer is a decision. A short-lived revision prevents overwriting a different screen.
CREATE TABLE form_draft (
    resource_id uuid NOT NULL,
    resource_type text NOT NULL CHECK (resource_type IN ('message','action','task')),
    resource_revision integer NOT NULL,
    share_id uuid UNIQUE,
    share_until timestamptz,
    share_context uuid REFERENCES access_context ON DELETE CASCADE,
    share_contact uuid REFERENCES contact_point ON DELETE CASCADE,
    owner_id uuid NOT NULL,
    organization_id uuid NOT NULL,
    revision integer NOT NULL DEFAULT 1,
    body jsonb NOT NULL,
    expires_at timestamptz NOT NULL,
    PRIMARY KEY (organization_id,owner_id,resource_type,resource_id),
    FOREIGN KEY (organization_id,owner_id) REFERENCES membership(organization_id,actor_id)
);
CREATE INDEX form_draft_expiry ON form_draft(expires_at);

-- A removed question or task cannot leave an available continuation or a readable attachment.
CREATE FUNCTION forget_form_resources() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    DELETE FROM form_draft WHERE resource_type=TG_ARGV[0] AND resource_id=OLD.id;
    UPDATE form_file SET expires_at=now() WHERE reference_id=OLD.id;
    RETURN NULL;
END;
$$;
CREATE TRIGGER forget_message_form AFTER DELETE ON message
    FOR EACH ROW EXECUTE FUNCTION forget_form_resources('message');
CREATE TRIGGER forget_task_form AFTER DELETE ON agent_task
    FOR EACH ROW EXECUTE FUNCTION forget_form_resources('task');
CREATE TRIGGER forget_action_form AFTER DELETE ON agent_action
    FOR EACH ROW EXECUTE FUNCTION forget_form_resources('action');
CREATE TRIGGER erase_message_form AFTER UPDATE OF content,withdrawn_at ON message
    FOR EACH ROW WHEN (NEW.content IS NULL OR NEW.withdrawn_at IS NOT NULL)
    EXECUTE FUNCTION forget_form_resources('message');
CREATE FUNCTION forget_user_forms() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    DELETE FROM form_draft WHERE owner_id=OLD.actor_id;
    UPDATE form_file SET expires_at=now() WHERE owner_id=OLD.actor_id;
    RETURN NULL;
END;
$$;
CREATE TRIGGER forget_all_forms AFTER DELETE ON account FOR EACH ROW EXECUTE FUNCTION forget_user_forms();
