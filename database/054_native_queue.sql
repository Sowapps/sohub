-- @author Florent HAZARD <f.hazard@sowapps.com>
-- The active adapter advertises a separate client queue on its existing heartbeat.
ALTER TABLE session_activity ADD COLUMN native_queue boolean NOT NULL DEFAULT false;
ALTER TABLE message_timing DROP CONSTRAINT message_timing_mode_check,
    ADD CONSTRAINT message_timing_mode_check CHECK (mode IN ('queue','steer','inherit','native')),
    ADD CHECK (mode <> 'native' OR contact_id IS NOT NULL);
