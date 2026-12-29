-- @author Florent HAZARD <f.hazard@sowapps.com>
-- A recipient asked the hub for this entry. No claim about model execution.
ALTER TABLE agent_dialogue_message ADD COLUMN requested_at timestamptz;
