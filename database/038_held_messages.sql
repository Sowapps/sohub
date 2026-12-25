-- @author Florent HAZARD <f.hazard@sowapps.com>
-- The deadline first requested by the sender. Set only when the hub extends a waiting message,
-- so that an exact retry of the original submission still matches its receipt.
ALTER TABLE message ADD COLUMN requested_until timestamptz;
