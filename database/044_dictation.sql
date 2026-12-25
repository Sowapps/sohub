-- @author Florent HAZARD <f.hazard@sowapps.com>
-- Whether a person sees the words while speaking. Without a row, the choice of the installation applies.
CREATE TABLE dictation_choice (
    actor_id uuid PRIMARY KEY,
    live boolean NOT NULL,
    changed_at timestamptz NOT NULL DEFAULT clock_timestamp()
);
