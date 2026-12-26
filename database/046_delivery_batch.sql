-- @author Florent HAZARD <f.hazard@sowapps.com>
-- Historic and legacy attempts are singletons. Positions are relative to the first attempt.
ALTER TABLE delivery_attempt
    ADD COLUMN batch_head uuid REFERENCES delivery_attempt(id),
    ADD COLUMN batch_position smallint,
    ADD COLUMN batch_limit smallint NOT NULL DEFAULT 1 CHECK (batch_limit BETWEEN 1 AND 5),
    ADD CHECK ((batch_head IS NULL AND batch_position IS NULL)
        OR (batch_head IS NOT NULL AND batch_head <> id AND batch_position IS NOT NULL AND batch_position BETWEEN 1 AND 4));
CREATE UNIQUE INDEX delivery_batch_positions ON delivery_attempt(batch_head, batch_position) WHERE batch_head IS NOT NULL;
