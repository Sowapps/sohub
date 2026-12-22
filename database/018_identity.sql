-- @author Florent HAZARD <f.hazard@sowapps.com>
CREATE TABLE account (
    actor_id uuid PRIMARY KEY REFERENCES person_access,
    email text NOT NULL UNIQUE,
    name text NOT NULL CHECK (char_length(name) BETWEEN 1 AND 100),
    password_hash text NOT NULL
);
CREATE TABLE organization_name (
    organization_id uuid PRIMARY KEY REFERENCES organization,
    name text NOT NULL
);
CREATE TABLE invitation (
    digest text PRIMARY KEY,
    issued_by uuid REFERENCES account,
    organization_id uuid REFERENCES organization,
    name text NOT NULL,
    email text NOT NULL,
    first_organization text,
    deadline timestamptz NOT NULL,
    CHECK ((issued_by IS NULL) = (first_organization IS NOT NULL))
);
CREATE TABLE sign_in_attempt (
    bucket text PRIMARY KEY,
    attempts integer NOT NULL,
    until_at timestamptz NOT NULL
);
CREATE TABLE login_session (
    id uuid PRIMARY KEY,
    digest text UNIQUE NOT NULL,
    actor_id uuid NOT NULL REFERENCES account,
    created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    deadline timestamptz NOT NULL,
    revoked_at timestamptz
);
CREATE TABLE login_event (
    sequence bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    occurred_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    actor_id uuid,
    event text NOT NULL,
    reference uuid
);
CREATE TABLE relying_party (
    id uuid PRIMARY KEY,
    name text NOT NULL,
    redirect_uri text UNIQUE NOT NULL,
    kind text NOT NULL CHECK (kind IN ('hub','app','assistant')),
    enabled boolean NOT NULL DEFAULT true
);
CREATE TABLE app_permission (
    actor_id uuid REFERENCES account,
    client_id uuid REFERENCES relying_party,
    PRIMARY KEY (actor_id, client_id)
);
CREATE TABLE web_login (
    digest text PRIMARY KEY,
    login_id uuid NOT NULL REFERENCES login_session,
    context_id uuid UNIQUE NOT NULL REFERENCES access_context
);
CREATE FUNCTION revoke_web_login() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    UPDATE access_context SET revoked_at = clock_timestamp()
        WHERE revoked_at IS NULL AND id IN (SELECT context_id FROM web_login WHERE login_id = NEW.id);
    RETURN NULL;
END;
$$;
CREATE TRIGGER login_closed AFTER UPDATE OF revoked_at ON login_session
    FOR EACH ROW WHEN (OLD.revoked_at IS NULL AND NEW.revoked_at IS NOT NULL)
    EXECUTE FUNCTION revoke_web_login();

CREATE TABLE authorization_code (
    digest text PRIMARY KEY,
    login_id uuid NOT NULL REFERENCES login_session,
    client_id uuid NOT NULL REFERENCES relying_party,
    organization_id uuid NOT NULL REFERENCES organization,
    redirect_uri text NOT NULL,
    challenge text NOT NULL,
    nonce text NOT NULL,
    deadline timestamptz NOT NULL
);
CREATE TABLE app_grant (
    id uuid PRIMARY KEY,
    login_id uuid NOT NULL REFERENCES login_session,
    client_id uuid NOT NULL REFERENCES relying_party,
    organization_id uuid NOT NULL REFERENCES organization,
    revoked_at timestamptz
);
CREATE TABLE app_token (
    digest text PRIMARY KEY,
    grant_id uuid NOT NULL REFERENCES app_grant,
    kind text NOT NULL CHECK (kind IN ('access','refresh')),
    deadline timestamptz NOT NULL,
    used_at timestamptz
);
CREATE TABLE web_challenge (
    digest text PRIMARY KEY,
    state text NOT NULL,
    verifier text NOT NULL,
    nonce text NOT NULL,
    deadline timestamptz NOT NULL
);
ALTER TABLE web_login ADD COLUMN device_hash text NOT NULL;
CREATE INDEX browser_by_device ON web_login (device_hash);
