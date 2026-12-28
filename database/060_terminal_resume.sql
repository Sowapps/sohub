-- @author Florent HAZARD <f.hazard@sowapps.com>
-- Distinct in-flight states keep an older poll handler from claiming a resume as a cancellation.
ALTER TABLE terminal_cancel
    ADD COLUMN resume_supported boolean NOT NULL DEFAULT false,
    DROP CONSTRAINT terminal_cancel_state_check,
    ADD CONSTRAINT terminal_cancel_state_check CHECK (state IN
        ('pending','claimed','resume_pending','resume_claimed','failed','unknown','sent','dismissed','resumed'));
