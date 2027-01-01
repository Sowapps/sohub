-- @author Florent HAZARD <f.hazard@sowapps.com>
-- Register a fresh client. No existing directory consent may become a chat grant.
CREATE TABLE assistant_registration (
    client_id uuid PRIMARY KEY REFERENCES relying_party,
    organization_id uuid NOT NULL,
    owner_id uuid NOT NULL,
    phone_id uuid NOT NULL,
    peer_id uuid NOT NULL,
    CHECK (phone_id <> peer_id),
    FOREIGN KEY (organization_id, owner_id) REFERENCES membership,
    FOREIGN KEY (organization_id, phone_id) REFERENCES contact_point (organization_id, id),
    FOREIGN KEY (organization_id, peer_id) REFERENCES contact_point (organization_id, id)
);
CREATE TABLE assistant_channel (
    consent_id uuid PRIMARY KEY REFERENCES assistant_consent,
    client_id uuid NOT NULL REFERENCES assistant_registration,
    contact_id uuid UNIQUE NOT NULL REFERENCES contact_point,
    peer_allowed boolean NOT NULL,
    dialogue_id uuid UNIQUE REFERENCES agent_dialogue
);
