-- @author Florent HAZARD <f.hazard@sowapps.com>
-- The sharing announced on the approval card, applied when that host registers its session.
-- A host credential issued without this card keeps explicit sharing.
CREATE TABLE sharing_choice (
    context_id uuid PRIMARY KEY REFERENCES access_context ON DELETE CASCADE,
    mode text NOT NULL CHECK (mode IN ('explicit','continuous','demand')),
    detail text NOT NULL CHECK (detail IN ('final','dialogue','progress')),
    catch_up smallint NOT NULL DEFAULT 5 CHECK (catch_up BETWEEN 1 AND 10)
);
