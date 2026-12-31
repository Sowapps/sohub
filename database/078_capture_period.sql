-- @author Florent HAZARD <f.hazard@sowapps.com>
-- Optional metadata on the existing transient ticket. Older viewers have no period.
ALTER TABLE terminal_image ADD COLUMN period_seconds smallint CHECK (period_seconds IN (1,2,5,10,20,30,60));
