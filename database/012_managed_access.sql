-- @author Florent HAZARD <f.hazard@sowapps.com>
CREATE TABLE managed_credential (
    context_id uuid PRIMARY KEY,
    organization_id uuid NOT NULL,
    issuer_id uuid NOT NULL,
    kind text NOT NULL CHECK (kind IN ('host','session','personal')),
    audience text NOT NULL CHECK (audience IN ('api','mcp')),
    label text NOT NULL CHECK (char_length(label) BETWEEN 1 AND 100),
    fingerprint text NOT NULL UNIQUE,
    created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    last_used_at timestamptz,
    FOREIGN KEY (organization_id, context_id) REFERENCES access_context (organization_id, id),
    FOREIGN KEY (organization_id, issuer_id) REFERENCES access_context (organization_id, id)
);
CREATE INDEX credential_issuer ON managed_credential (issuer_id);

CREATE TABLE management_receipt (
    context_id uuid NOT NULL REFERENCES access_context,
    request_id uuid NOT NULL,
    operation text NOT NULL,
    intent jsonb NOT NULL,
    result jsonb NOT NULL CHECK (NOT result ? 'credential'),
    PRIMARY KEY (context_id, request_id)
);
