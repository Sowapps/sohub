-- @author Florent HAZARD <f.hazard@sowapps.com>
-- Questions and answers live inside message.content (type text, version 1).
-- Existing rows have neither key, so nothing is rewritten.
ALTER TABLE message ADD CONSTRAINT message_form_shape CHECK (
    NOT (jsonb_exists(content, 'form') AND jsonb_exists(content, 'answers'))
    AND (NOT jsonb_exists(content, 'form') OR (
        jsonb_typeof(content->'form') = 'array' AND jsonb_array_length(content->'form') BETWEEN 1 AND 8
        AND in_reply_to IS NULL
        AND NOT jsonb_exists(content, 'timing') AND NOT jsonb_exists(content, 'images')))
    AND (NOT jsonb_exists(content, 'answers') OR (
        jsonb_typeof(content->'answers') = 'array' AND jsonb_array_length(content->'answers') BETWEEN 1 AND 8
        AND in_reply_to IS NOT NULL
        AND NOT jsonb_exists(content, 'timing') AND NOT jsonb_exists(content, 'images')))
);

-- Final guard against two concurrent answers to one question. It also serves
-- the answered_by lookup of history and get.
CREATE UNIQUE INDEX message_one_answer ON message (in_reply_to) WHERE jsonb_exists(content, 'answers');
