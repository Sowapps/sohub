-- @author Florent HAZARD <f.hazard@sowapps.com>
-- One budget can cover several active access contexts. Limits are supplied
-- by the installation, never by the client.
CREATE TABLE request_budget (
    id uuid PRIMARY KEY,
    capacity integer NOT NULL CHECK (capacity > 0),
    window_seconds integer NOT NULL CHECK (window_seconds > 0),
    used bigint NOT NULL DEFAULT 0 CHECK (used >= 0),
    resets_at timestamptz NOT NULL DEFAULT '-infinity'
);
ALTER TABLE access_context ADD COLUMN budget_id uuid REFERENCES request_budget;
