-- @author Florent HAZARD <f.hazard@sowapps.com>
-- Separate states keep compaction outside the legacy cancellation grammar.
ALTER TABLE terminal_cancel
    ADD COLUMN context_used smallint CHECK (context_used BETWEEN 0 AND 100),
    ADD COLUMN compact_supported boolean NOT NULL DEFAULT false,
    ADD CONSTRAINT context_source CHECK (NOT compact_supported OR (context_used IS NOT NULL AND client='codex')),
    DROP CONSTRAINT terminal_cancel_state_check,
    ADD CONSTRAINT terminal_cancel_state_check CHECK (state IN
        ('pending','claimed','resume_pending','resume_claimed','compact_pending','compact_claimed',
         'failed','unknown','sent','dismissed','resumed','compacted'));
