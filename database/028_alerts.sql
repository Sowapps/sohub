-- @author Florent HAZARD <f.hazard@sowapps.com>
-- Last permission incident already announced to this subscription. No endpoint or content.
ALTER TABLE web_push ADD COLUMN last_intervention uuid,
    ADD COLUMN announced uuid[] NOT NULL DEFAULT '{}',
    ADD COLUMN waking_for_intervention boolean NOT NULL DEFAULT false;
