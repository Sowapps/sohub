-- @author Florent HAZARD <f.hazard@sowapps.com>
CREATE TABLE password_recovery (
    actor_id uuid PRIMARY KEY REFERENCES account,
    digest text NOT NULL UNIQUE,
    deadline timestamptz NOT NULL
);
