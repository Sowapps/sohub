-- @author Florent HAZARD <f.hazard@sowapps.com>
-- Empty by default. Operators provision a separate membership for each participating context.
CREATE TABLE launch_profile (
    id uuid PRIMARY KEY,
    organization_id uuid NOT NULL,
    owner_id uuid NOT NULL,
    folder text NOT NULL,
    team text NOT NULL,
    scope text NOT NULL CHECK (scope IN ('target','group','network','all')),
    contract text NOT NULL CHECK (contract='inspect.files.v1'),
    revision integer NOT NULL CHECK (revision>0),
    expires_at timestamptz NOT NULL,
    FOREIGN KEY (organization_id,owner_id) REFERENCES membership
);
CREATE TABLE launch_access (
    context_id uuid NOT NULL REFERENCES access_context ON DELETE CASCADE,
    profile_id uuid NOT NULL REFERENCES launch_profile ON DELETE CASCADE,
    PRIMARY KEY (context_id,profile_id)
);
CREATE TABLE launch_target (
    profile_id uuid NOT NULL REFERENCES launch_profile ON DELETE CASCADE,
    host_id uuid NOT NULL,
    label text NOT NULL,
    definition uuid NOT NULL,
    priority integer NOT NULL,
    online_until timestamptz NOT NULL,
    PRIMARY KEY (profile_id,host_id)
);
CREATE TABLE launch_run (
    id uuid PRIMARY KEY,
    profile_id uuid NOT NULL REFERENCES launch_profile,
    context_id uuid NOT NULL,
    host_id uuid NOT NULL,
    definition uuid NOT NULL,
    offer_revision text NOT NULL,
    author text NOT NULL,
    folder text NOT NULL,
    server text NOT NULL,
    kind text NOT NULL CHECK(kind IN ('documents','images')),
    state text NOT NULL DEFAULT 'recorded' CHECK(state IN ('recorded','running','waiting','stop_requested','stopped','completed','failed','unknown')),
    claimed_at timestamptz,
    revision integer NOT NULL DEFAULT 1,
    percent integer NOT NULL DEFAULT 0,
    answer text,
    output jsonb NOT NULL DEFAULT '[]',
    retry_of uuid UNIQUE REFERENCES launch_run,
    created_at timestamptz NOT NULL DEFAULT clock_timestamp()
);
CREATE INDEX launch_active ON launch_run(host_id,state,id);
CREATE INDEX launch_history ON launch_run(profile_id,id);
CREATE TABLE launch_receipt (
    context_id uuid NOT NULL,
    request_id uuid NOT NULL,
    profile_id uuid NOT NULL REFERENCES launch_profile,
    intent text NOT NULL,
    result jsonb NOT NULL,
    PRIMARY KEY(context_id,request_id)
);
