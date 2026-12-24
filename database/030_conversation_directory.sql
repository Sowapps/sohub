-- @author Florent HAZARD <f.hazard@sowapps.com>
-- Two bounded index probes find the newest message in a direct exchange.
CREATE INDEX message_peer_recent ON message
    (organization_id, source_id, target_id, created_at DESC, id DESC);

-- The active queue index excludes late replies. Keep badge counts off the
-- full delivery history even after an alert deadline passes.
CREATE INDEX directory_waiting ON delivery (organization_id, message_id)
    WHERE state IN ('recorded','expired');
