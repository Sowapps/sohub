-- @author Florent HAZARD <f.hazard@sowapps.com>
-- The sender asked to hand this waiting message over now, with every earlier one of the same conversation.
ALTER TABLE message ADD COLUMN forced_at timestamptz;
