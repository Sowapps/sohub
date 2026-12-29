-- @author Florent HAZARD <f.hazard@sowapps.com>
-- A browser can disappear without a final visibility event. Never persist a mute flag.
ALTER TABLE web_push ADD COLUMN foreground_until timestamptz;
