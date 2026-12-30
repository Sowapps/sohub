-- @author Florent HAZARD <f.hazard@sowapps.com>
ALTER TABLE terminal_permission ADD COLUMN observation text,
    ADD CONSTRAINT permission_observation CHECK (
        observation IS NULL OR (state='unknown' AND observation IN ('different','identical','successor'))
    );
