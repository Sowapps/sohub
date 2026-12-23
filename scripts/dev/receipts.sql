-- @author Florent HAZARD <f.hazard@sowapps.com>
BEGIN ISOLATION LEVEL REPEATABLE READ READ ONLY;
SET LOCAL statement_timeout = '3s';
SELECT 'Devices', count(*) FROM device WHERE revoked_at IS NULL;
SELECT 'Session bindings', count(*) FROM host_binding b JOIN access_context c ON c.id = b.context_id
    WHERE b.revoked_at IS NULL AND c.revoked_at IS NULL AND c.expires_at > now();
SELECT 'Subscriptions', count(*) FROM web_push w JOIN access_context c ON c.id = w.context_id
    WHERE c.revoked_at IS NULL AND c.expires_at > now();
SELECT 'Web to session (24h)', d.state, count(*) FROM message m
    JOIN delivery_status d ON d.message_id = m.id
    WHERE m.channel = 'web' AND m.created_at >= now() - interval '24 hours'
    AND EXISTS (SELECT 1 FROM host_binding b WHERE b.target_id = m.target_id AND b.instance_id = m.target_instance_id)
    GROUP BY d.state ORDER BY d.state;
SELECT 'Replies to web (24h)', d.state, count(*) FROM message m
    JOIN message r ON r.in_reply_to = m.id AND r.source_id = m.target_id AND r.target_id = m.source_id
    JOIN delivery_status d ON d.message_id = r.id
    WHERE m.channel = 'web' AND m.created_at >= now() - interval '24 hours'
    AND EXISTS (SELECT 1 FROM host_binding b WHERE b.target_id = m.target_id AND b.instance_id = m.target_instance_id)
    GROUP BY d.state ORDER BY d.state;
COMMIT;
