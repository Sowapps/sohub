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
-- Pre-attempt waiting (24h, live host binding only, as HostLink). Aggregates only: no text, ids, actors, estimates.
-- A: class, messages, deferrals, median and max age in seconds. Age is time since acceptance.
-- "Transmitted, no correlated reply" is host evidence only: it is not a native receipt.
WITH sample AS (
    SELECT m.created_at, a.deferrals,
        CASE
            WHEN d.state = 'transmitted' THEN
                CASE WHEN NOT EXISTS (SELECT 1 FROM message r WHERE r.in_reply_to = m.id
                         AND r.source_id = m.target_id AND r.target_id = m.source_id)
                     THEN 'Transmitted, no correlated reply' END
            WHEN d.state = 'expired' OR (d.state = 'recorded' AND NOT a.handoff AND m.expires_at <= statement_timestamp())
                THEN 'Exhausted'
            WHEN d.state = 'recorded' AND NOT a.handoff AND a.deferrals > 0 THEN 'Deferred'
            WHEN d.state = 'recorded' AND NOT a.handoff THEN 'Waiting'
        END AS class
    FROM message m JOIN delivery d ON d.organization_id = m.organization_id AND d.message_id = m.id
    CROSS JOIN LATERAL (
        SELECT count(*) FILTER (WHERE t.outcome = 'deferred') AS deferrals,
               coalesce(bool_or(t.outcome IS DISTINCT FROM 'deferred'), false) AS handoff
        FROM delivery_attempt t WHERE t.delivery_id = d.id
    ) a
    WHERE m.channel = 'web' AND m.created_at >= now() - interval '24 hours'
    AND EXISTS (SELECT 1 FROM host_binding b WHERE b.organization_id = m.organization_id
        AND b.target_id = m.target_id AND b.instance_id = m.target_instance_id AND b.revoked_at IS NULL)
)
SELECT 'Delivery stages (24h, messages, deferrals, median age s, max age s)', class, count(*), sum(deferrals),
       round(percentile_disc(0.5) WITHIN GROUP (ORDER BY extract(epoch FROM statement_timestamp()-created_at)), 0),
       round(max(extract(epoch FROM statement_timestamp()-created_at)), 0)
FROM sample WHERE class IS NOT NULL GROUP BY class ORDER BY class;
-- B: waiting and deferred messages, head of the exact stream (same organization, source, target and target instance)
-- or blocked by earlier entries. Earlier entries follow HostLink::FIRST: recorded or unknown, unexpired, with a valid
-- owner context or an open attempt window; they may predate the 24h window. Counts are entries, not messages.
WITH pending AS (
    SELECT m.organization_id, m.source_id, m.target_id, m.target_instance_id, m.created_at, m.id,
           CASE WHEN a.deferrals > 0 THEN 'Deferred' ELSE 'Waiting' END AS class, a.deferrals
    FROM message m JOIN delivery d ON d.organization_id = m.organization_id AND d.message_id = m.id
    CROSS JOIN LATERAL (
        SELECT count(*) FILTER (WHERE t.outcome = 'deferred') AS deferrals,
               coalesce(bool_or(t.outcome IS DISTINCT FROM 'deferred'), false) AS handoff
        FROM delivery_attempt t WHERE t.delivery_id = d.id
    ) a
    WHERE m.channel = 'web' AND m.created_at >= now() - interval '24 hours'
    AND d.state = 'recorded' AND NOT a.handoff AND m.expires_at > statement_timestamp()
    AND EXISTS (SELECT 1 FROM host_binding b WHERE b.organization_id = m.organization_id
        AND b.target_id = m.target_id AND b.instance_id = m.target_instance_id AND b.revoked_at IS NULL)
), blocked AS (
    SELECT p.class, p.deferrals, p.created_at,
           count(e.kind) AS entries,
           count(*) FILTER (WHERE e.kind = 'waiting') AS waiting,
           count(*) FILTER (WHERE e.kind = 'deferred') AS deferred,
           count(*) FILTER (WHERE e.kind = 'in flight') AS in_flight,
           count(*) FILTER (WHERE e.kind = 'unknown') AS unknown,
           coalesce(sum(e.deferrals), 0) AS entry_deferrals,
           max(extract(epoch FROM statement_timestamp()-e.created_at)) AS oldest
    FROM pending p
    LEFT JOIN LATERAL (
        SELECT earlier.created_at, t.deferrals,
            CASE WHEN prior.state = 'unknown' OR t.open_until <= statement_timestamp() THEN 'unknown'
                 WHEN t.open_until > statement_timestamp() THEN 'in flight'
                 WHEN t.deferrals > 0 THEN 'deferred'
                 ELSE 'waiting' END AS kind
        FROM message earlier JOIN delivery prior ON prior.message_id = earlier.id
        JOIN message_audit origin ON origin.message_id = earlier.id
        JOIN access_context owner ON owner.id = origin.context_id
        CROSS JOIN LATERAL (
            SELECT count(*) FILTER (WHERE x.outcome = 'deferred') AS deferrals,
                   max(x.submit_before) FILTER (WHERE x.outcome IS NULL) AS open_until
            FROM delivery_attempt x WHERE x.delivery_id = prior.id
        ) t
        WHERE earlier.organization_id = p.organization_id AND earlier.source_id = p.source_id
            AND earlier.target_id = p.target_id AND earlier.target_instance_id = p.target_instance_id
            AND (earlier.created_at, earlier.id) < (p.created_at, p.id)
            AND prior.state IN ('recorded','unknown') AND earlier.expires_at > statement_timestamp()
            AND ((owner.revoked_at IS NULL AND owner.expires_at > statement_timestamp())
                OR t.open_until > statement_timestamp())
    ) e ON true
    GROUP BY p.id, p.class, p.deferrals, p.created_at
)
SELECT 'Queue order (24h, messages, earlier waiting/deferred/in flight/unknown, earlier deferrals, max blocker age s)',
       class, CASE WHEN entries = 0 THEN 'Head' ELSE 'Blocked' END AS position, count(*),
       sum(waiting), sum(deferred), sum(in_flight), sum(unknown), sum(entry_deferrals), round(max(oldest), 0)
FROM blocked GROUP BY class, position ORDER BY class, position;
-- C: breakdown of "Transmitted, no correlated reply" (same population as A). First matching class wins.
-- Later evidence is strictly after the recorded transmission. None of these classes proves receipt or handling,
-- including handling in a batch, and none of them permits a replay. See docs/receipts.md.
WITH unanswered AS (
    SELECT m.organization_id, m.source_id, m.target_id, m.target_instance_id, m.created_at, m.id, t.sent, d.withheld_at, d.started_at
    FROM message m JOIN delivery d ON d.organization_id = m.organization_id AND d.message_id = m.id
    CROSS JOIN LATERAL (
        SELECT min(e.observed_at) AS sent
        FROM delivery_attempt a JOIN delivery_evidence e ON e.attempt_id = a.id
        WHERE a.delivery_id = d.id AND e.evidence = 'transmitted'
    ) t
    WHERE m.channel = 'web' AND m.created_at >= now() - interval '24 hours' AND d.state = 'transmitted'
    AND EXISTS (SELECT 1 FROM host_binding b WHERE b.organization_id = m.organization_id
        AND b.target_id = m.target_id AND b.instance_id = m.target_instance_id AND b.revoked_at IS NULL)
    AND NOT EXISTS (SELECT 1 FROM message r WHERE r.organization_id = m.organization_id AND r.in_reply_to = m.id
        AND r.source_id = m.target_id AND r.target_id = m.source_id)
), evidence AS (
    SELECT u.created_at, u.started_at,
        CASE
            WHEN u.withheld_at IS NOT NULL THEN 'Reply withheld'
            WHEN u.sent IS NULL THEN 'No transmission time'
            WHEN EXISTS (SELECT 1 FROM message r
                    JOIN message n ON n.organization_id = r.organization_id AND n.id = r.in_reply_to
                    WHERE r.organization_id = u.organization_id AND r.source_id = u.target_id
                        AND r.target_id = u.source_id AND r.created_at > u.sent
                        AND n.channel = 'web' AND n.source_id = u.source_id AND n.target_id = u.target_id
                        AND n.target_instance_id = u.target_instance_id
                        AND (n.created_at, n.id) > (u.created_at, u.id))
                THEN 'Reply to a later input'
            -- Silent observations may be imported history, so they are not dated evidence.
            WHEN EXISTS (SELECT 1 FROM message o WHERE o.organization_id = u.organization_id
                    AND o.source_id = u.target_id AND o.target_id = u.source_id
                    AND o.created_at > u.sent AND NOT o.silent)
                OR EXISTS (SELECT 1 FROM session_activity s WHERE s.contact_id = u.target_id
                    AND s.instance_id = u.target_instance_id AND s.observed_at > u.sent
                    AND s.state IN ('working','thinking','permission','question'))
                THEN 'Uncorrelated session activity'
            ELSE 'No later evidence'
        END AS class
    FROM unanswered u
)
SELECT 'Transmitted without direct reply (24h, messages, client starts, median age s, max age s)', class, count(*), count(started_at),
       round(percentile_disc(0.5) WITHIN GROUP (ORDER BY extract(epoch FROM statement_timestamp()-created_at)), 0),
       round(max(extract(epoch FROM statement_timestamp()-created_at)), 0)
FROM evidence GROUP BY class ORDER BY class;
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
