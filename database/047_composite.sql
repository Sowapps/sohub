-- @author Florent HAZARD <f.hazard@sowapps.com>
-- Keep the existing projections and unique answer index. Replace the check atomically.
ALTER TABLE message DROP CONSTRAINT message_form_shape, ADD CONSTRAINT message_form_shape CHECK (
    NOT (jsonb_exists(content, 'form') AND jsonb_exists(content, 'answers'))
    AND (NOT jsonb_exists(content, 'parts') OR jsonb_exists(content, 'form'))
    AND jsonb_exists(content, 'parts') = jsonb_exists(content, 'caption')
    AND (NOT jsonb_exists(content, 'form') OR (
        jsonb_typeof(content->'form') = 'array' AND jsonb_array_length(content->'form') BETWEEN 1 AND 8
        AND NOT jsonb_exists(content, 'timing')
        AND CASE WHEN jsonb_exists(content, 'parts') THEN
            jsonb_typeof(content->'caption') = 'boolean'
            AND CASE WHEN jsonb_exists(content, 'images') THEN
                in_reply_to IS NOT NULL AND content->'parts' = '["images","interaction"]'::jsonb
                AND jsonb_typeof(content->'images') = 'array' AND jsonb_array_length(content->'images') BETWEEN 1 AND 4
            ELSE content->'parts' = '["interaction"]'::jsonb END
        ELSE in_reply_to IS NULL AND NOT jsonb_exists(content, 'images') END))
    AND (NOT jsonb_exists(content, 'answers') OR (
        jsonb_typeof(content->'answers') = 'array' AND jsonb_array_length(content->'answers') BETWEEN 1 AND 8
        AND in_reply_to IS NOT NULL
        AND NOT jsonb_exists(content, 'timing') AND NOT jsonb_exists(content, 'images')))
);
