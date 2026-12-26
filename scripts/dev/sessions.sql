-- @author Florent HAZARD <f.hazard@sowapps.com>
-- Live sessions as the hub sees them. No identifiers, message text or device names.
BEGIN ISOLATION LEVEL REPEATABLE READ READ ONLY;
SET LOCAL statement_timeout = '3s';
SELECT p.name AS session, a.client,
    CASE WHEN a.observed_at IS NULL OR a.observed_at < now() - interval '45 seconds' THEN 'not reporting' ELSE a.state END AS state,
    coalesce(s.mode, 'explicit') AS sharing, coalesce(s.detail, 'dialogue') AS detail,
    p.capabilities ? 'turn.steer.v1' AS interrupt, p.capabilities ? 'image.receive.v1' AS images,
    to_char(h.expires_at AT TIME ZONE 'Europe/Paris', 'DD/MM HH24:MI') AS linked_until,
    CASE WHEN c.announced_at > now()-interval '10 seconds' THEN 'live' ELSE 'unavailable' END AS cancel_link,
    CASE WHEN c.deadline > now()-interval '60 seconds' THEN
        CASE WHEN c.state='pending' AND c.deadline<=now() THEN 'failed'
             WHEN c.state='claimed' AND c.deadline<=now() THEN 'unknown' ELSE c.state END
    END AS recent_cancel
FROM host_binding b
JOIN access_context h ON h.id = b.context_id AND h.revoked_at IS NULL AND h.expires_at > now()
JOIN contact_point p ON p.id = b.target_id AND p.ended_at IS NULL
LEFT JOIN session_activity a ON a.contact_id = p.id AND a.instance_id = p.instance_id
LEFT JOIN session_sharing s ON s.contact_id = p.id
LEFT JOIN terminal_cancel c ON c.contact_id=p.id AND c.instance_id=p.instance_id AND c.host_id=b.context_id
WHERE b.revoked_at IS NULL ORDER BY p.name;
COMMIT;
