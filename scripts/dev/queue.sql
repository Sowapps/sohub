-- @author Florent HAZARD <f.hazard@sowapps.com>
-- Messages waiting for live sessions and the reason observed now. No text, identifiers or device names.
BEGIN ISOLATION LEVEL REPEATABLE READ READ ONLY;
SET LOCAL statement_timeout = '3s';
WITH waiting AS (
    SELECT p.name, m.content->>'timing' = 'steer' OR m.forced_at IS NOT NULL AS guide, m.created_at, m.expires_at, a.state, a.observed_at,
        row_number() OVER (PARTITION BY m.target_id, m.source_id ORDER BY m.created_at, m.id) AS place,
        (SELECT count(*) FROM delivery_attempt t WHERE t.delivery_id = d.id) AS attempts
    FROM delivery d
    JOIN message m ON m.id = d.message_id
    JOIN contact_point p ON p.id = m.target_id AND p.ended_at IS NULL AND p.instance_id = m.target_instance_id
    JOIN host_binding b ON b.target_id = p.id AND b.instance_id = p.instance_id AND b.revoked_at IS NULL
    LEFT JOIN session_activity a ON a.contact_id = p.id AND a.instance_id = p.instance_id
    WHERE d.state = 'recorded' AND m.expires_at > now()
)
SELECT name AS session, place, to_char(created_at AT TIME ZONE 'Europe/Paris', 'HH24:MI:SS') AS sent,
    CASE WHEN isfinite(expires_at) THEN to_char(expires_at - now(), 'HH24:MI:SS')
        ELSE 'no deadline' END AS remaining, attempts,
    CASE WHEN place > 1 THEN 'behind an earlier message'
        WHEN observed_at IS NULL OR observed_at < now() - interval '45 seconds' THEN 'relay not reporting'
        WHEN state = 'unknown' THEN 'terminal not recognized'
        WHEN state IN ('working', 'thinking') AND guide THEN 'guidance not taken during work'
        WHEN state IN ('working', 'thinking') THEN 'agent working'
        WHEN state = 'draft' THEN 'draft in the terminal'
        WHEN state IN ('permission', 'question') THEN 'answer needed on the computer'
        WHEN state = 'paused' THEN 'terminal paused'
        ELSE state END AS reason
FROM waiting ORDER BY name, place;
COMMIT;
