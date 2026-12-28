-- @author Florent HAZARD <f.hazard@sowapps.com>
-- A five-row refresh must not inspect ordinary message bodies for progress.
CREATE INDEX message_work_events ON message
    (organization_id, source_id, target_id, created_at DESC, id DESC)
    WHERE observed_as IS NULL AND (jsonb_exists(content,'operation')
        OR (content #>> '{answers,0,id}'='decision' AND content #>> '{answers,0,values,0}'='GO'));
