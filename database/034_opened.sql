-- @author Florent HAZARD <f.hazard@sowapps.com>
-- A device may decode an envelope before its conversation is opened.
ALTER TABLE delivery ADD COLUMN unopened boolean NOT NULL DEFAULT false,
    ADD CONSTRAINT unopened_received CHECK (NOT unopened OR state='received');
CREATE INDEX delivery_unopened ON delivery (organization_id, message_id) WHERE unopened;
