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
-- Independently observed intervals. No content, device labels or identifiers.
WITH samples AS (
    SELECT m.created_at AS accepted, attempts.first_try, attempts.sent, replies.answered
    FROM message m JOIN delivery d ON d.message_id = m.id
    CROSS JOIN LATERAL (
        SELECT min(a.created_at) AS first_try, min(e.observed_at) FILTER (WHERE e.evidence='transmitted') AS sent
        FROM delivery_attempt a LEFT JOIN delivery_evidence e ON e.attempt_id = a.id
        WHERE a.delivery_id = d.id
    ) attempts
    CROSS JOIN LATERAL (
        SELECT min(r.created_at) AS answered FROM message r
        WHERE r.in_reply_to = m.id AND r.source_id = m.target_id AND r.target_id = m.source_id
    ) replies
    WHERE m.channel = 'web' AND m.created_at >= now() - interval '24 hours'
    AND EXISTS (SELECT 1 FROM host_binding b WHERE b.target_id = m.target_id AND b.instance_id = m.target_instance_id)
)
SELECT 'Seconds (24h, sample count, median, max)', stage, count(duration),
       round(percentile_disc(0.5) WITHIN GROUP (ORDER BY duration), 2), round(max(duration), 2)
FROM samples CROSS JOIN LATERAL (VALUES
    ('Acceptance to first attempt', extract(epoch FROM first_try-accepted)),
    ('First attempt to transmission', extract(epoch FROM sent-first_try)),
    ('Transmission to reply', extract(epoch FROM answered-sent))
) phases(stage,duration)
WHERE duration >= 0 GROUP BY stage ORDER BY stage;
-- These server timestamps do not measure the tap, browser scheduling or gateway sign-in.
SELECT 'Login sessions (24h)', count(*) FILTER (WHERE revoked_at IS NOT NULL) AS withdrawn,
    count(*) FILTER (WHERE revoked_at IS NULL AND deadline<=now()) AS expired,
    count(*) FILTER (WHERE revoked_at IS NULL AND deadline>now()) AS valid
FROM login_session WHERE created_at>=now()-interval '24 hours';
WITH timing AS (
    SELECT h.context_id, extract(epoch FROM min(s.created_at)-h.created_at) AS seconds
    FROM managed_credential h LEFT JOIN managed_credential s ON s.issuer_id=h.context_id AND s.kind='session'
    WHERE h.kind='host' AND h.created_at>=now()-interval '24 hours'
    GROUP BY h.context_id,h.created_at
)
SELECT 'Host approval to first registration (24h, count, pending, median seconds, max seconds)',
    count(seconds),count(*)-count(seconds),round(percentile_disc(0.5) WITHIN GROUP (ORDER BY seconds),3),
    round(max(seconds),3) FROM timing;
COMMIT;
