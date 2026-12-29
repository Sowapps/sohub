-- @author Florent HAZARD <f.hazard@sowapps.com>
-- An installation opts in separately for one agent profile and each permitted context.
ALTER TABLE launch_access ADD COLUMN agent_start boolean NOT NULL DEFAULT false;
ALTER TABLE launch_profile DROP CONSTRAINT launch_profile_contract_check,
    ADD COLUMN agent_name text,
    ADD CONSTRAINT launch_profile_contract_check CHECK (
        (contract='inspect.files.v1' AND agent_name IS NULL) OR
        (contract='agent.start.v1' AND scope IN ('target','group') AND agent_name IS NOT NULL
            AND length(btrim(agent_name)) BETWEEN 1 AND 120 AND length(agent_name)<=120
            AND agent_name !~ '[[:cntrl:]]'));
ALTER TABLE launch_run DROP CONSTRAINT launch_run_kind_check,
    ADD COLUMN agent_name text,
    ADD COLUMN agent_revision integer,
    ADD COLUMN agent_until timestamptz,
    ADD CONSTRAINT launch_run_kind_check CHECK (
        (kind IN ('documents','images') AND agent_name IS NULL AND agent_revision IS NULL AND agent_until IS NULL) OR
        (kind='agent' AND agent_name IS NOT NULL AND agent_revision IS NOT NULL AND agent_revision>0
            AND agent_until IS NOT NULL AND NOT hidden_names AND retry_of IS NULL AND answer IS NULL AND output='[]'::jsonb));
-- A new request ID, a heartbeat or a host change cannot rearm a consumed revision.
CREATE UNIQUE INDEX launch_one_agent ON launch_run(profile_id,agent_revision) WHERE kind='agent';
