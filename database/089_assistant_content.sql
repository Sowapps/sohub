-- @author Florent HAZARD <f.hazard@sowapps.com>
ALTER TABLE assistant_channel
    ADD COLUMN forms_allowed boolean NOT NULL DEFAULT false,
    ADD COLUMN documents_allowed boolean NOT NULL DEFAULT false,
    ADD COLUMN content_revision uuid NOT NULL DEFAULT gen_random_uuid();
