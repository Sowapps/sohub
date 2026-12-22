-- @author Florent HAZARD <f.hazard@sowapps.com>
CREATE TABLE personal_scope (
    context_id uuid PRIMARY KEY REFERENCES managed_credential,
    operation text NOT NULL CHECK (operation IN ('devices.list.v1', 'contacts.list.v1')),
    targets uuid[] NOT NULL CHECK (cardinality(targets) BETWEEN 1 AND 100)
);
CREATE INDEX personal_owner ON access_context (organization_id, represented_id, id)
    WHERE channel = 'personal' AND revoked_at IS NULL;
