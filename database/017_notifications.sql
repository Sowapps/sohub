-- @author Florent HAZARD <f.hazard@sowapps.com>
CREATE TABLE web_push (
    fingerprint text PRIMARY KEY,
    context_id uuid NOT NULL REFERENCES access_context,
    sealed_endpoint text NOT NULL,
    next_check timestamptz NOT NULL DEFAULT clock_timestamp(),
    last_delivery uuid
);
CREATE INDEX push_schedule ON web_push (next_check);
