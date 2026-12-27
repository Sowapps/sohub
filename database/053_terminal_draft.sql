-- @author Florent HAZARD <f.hazard@sowapps.com>
-- A request targets one live control link. Never restore drafts or replay an editor action.
ALTER TABLE terminal_cancel ADD COLUMN draft_supported boolean NOT NULL DEFAULT false;
CREATE UNLOGGED TABLE terminal_draft (
    contact_id uuid PRIMARY KEY REFERENCES terminal_cancel ON DELETE CASCADE,
    link uuid NOT NULL,
    viewer_id uuid NOT NULL REFERENCES access_context ON DELETE CASCADE,
    ticket uuid UNIQUE NOT NULL,
    preview uuid,
    deadline timestamptz NOT NULL,
    state text NOT NULL CHECK (state IN ('pending','claimed','ready','shown','failed','cleared','unknown')),
    content text CHECK (octet_length(content) BETWEEN 1 AND 4096),
    CHECK ((state='ready')=(content IS NOT NULL)),
    CHECK (preview IS NULL OR state NOT IN ('ready','shown'))
);
