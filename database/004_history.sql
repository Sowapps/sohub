-- @author Florent HAZARD <f.hazard@sowapps.com>
ALTER TABLE list_cursor ADD COLUMN last_at timestamptz;
CREATE INDEX message_incoming ON message (organization_id, target_id, created_at DESC, id DESC);
CREATE INDEX message_outgoing ON message (organization_id, source_id, created_at DESC, id DESC);
CREATE INDEX message_conversation ON message (organization_id, conversation_id, created_at DESC, id DESC);
