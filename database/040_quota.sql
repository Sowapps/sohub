-- @author Florent HAZARD <f.hazard@sowapps.com>
-- Latest provider capacity read on a trusted host. Independent of any agent session.
CREATE TABLE quota_reading (
    actor_id uuid NOT NULL,
    provider text NOT NULL CHECK (provider IN ('claude','codex')),
    account text NOT NULL CHECK (length(account) BETWEEN 1 AND 40),
    window_minutes integer NOT NULL CHECK (window_minutes BETWEEN 1 AND 100000),
    used numeric(5,2) NOT NULL CHECK (used BETWEEN 0 AND 100),
    renews_at timestamptz,
    resets_available integer CHECK (resets_available >= 0),
    observed_at timestamptz NOT NULL,
    PRIMARY KEY (actor_id, provider, account, window_minutes)
);

-- One row per threshold and renewal period, whatever the number of readings or sessions.
CREATE TABLE quota_alert (
    id uuid PRIMARY KEY,
    actor_id uuid NOT NULL,
    provider text NOT NULL,
    account text NOT NULL,
    window_minutes integer NOT NULL,
    period timestamptz NOT NULL,
    threshold integer NOT NULL CHECK (threshold IN (20, 10, 5, 1)),
    created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    UNIQUE (actor_id, provider, account, window_minutes, period, threshold)
);

ALTER TABLE web_push ADD COLUMN quota_wake boolean NOT NULL DEFAULT false;
