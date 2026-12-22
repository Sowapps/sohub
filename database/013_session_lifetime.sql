-- @author Florent HAZARD <f.hazard@sowapps.com>
CREATE INDEX managed_source ON access_context (source_id) WHERE source_id IS NOT NULL;
CREATE VIEW unavailable_session AS
SELECT s.source_id AS contact_id
FROM managed_credential k
JOIN access_context s ON s.id = k.context_id
JOIN access_context h ON h.id = k.issuer_id
JOIN membership m ON m.actor_id = h.actor_id AND m.organization_id = h.organization_id
WHERE k.kind = 'session' AND (
    s.revoked_at IS NOT NULL OR h.revoked_at IS NOT NULL OR NOT m.enabled
    OR least(s.expires_at, h.expires_at) <= clock_timestamp()
    OR NOT EXISTS (SELECT 1 FROM host_binding b WHERE b.context_id = h.id
        AND b.target_id = s.source_id AND b.revoked_at IS NULL)
);
