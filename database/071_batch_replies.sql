-- @author Florent HAZARD <f.hazard@sowapps.com>
-- Historic dispatches cannot claim the new capability on replay.
ALTER TABLE delivery_attempt ADD COLUMN batch_replies boolean NOT NULL DEFAULT false;
