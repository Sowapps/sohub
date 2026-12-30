-- @author Florent HAZARD <f.hazard@sowapps.com>
-- A listing never grants a read. Pin one current folder to one contact and context.
CREATE TABLE shared_text_grant (
    id uuid NOT NULL UNIQUE DEFAULT gen_random_uuid(),
    context_id uuid NOT NULL,
    contact_id uuid NOT NULL,
    profile_id uuid NOT NULL,
    host_id uuid NOT NULL,
    definition uuid NOT NULL,
    profile_revision integer NOT NULL CHECK (profile_revision > 0),
    PRIMARY KEY (context_id, contact_id),
    FOREIGN KEY (context_id, contact_id) REFERENCES allowed_contact ON DELETE CASCADE,
    FOREIGN KEY (context_id, profile_id) REFERENCES launch_access ON DELETE CASCADE,
    FOREIGN KEY (profile_id, host_id) REFERENCES launch_target ON DELETE CASCADE
);
