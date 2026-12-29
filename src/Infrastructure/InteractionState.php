<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Infrastructure;

// Decision and alert checks for message m. Publication
// replaces an earlier card even before delivery or on another device of the same
// person. Only the state of the original request is exposed.
final class InteractionState
{
    public const string SUPERSEDED = <<<'SQL'
        CASE WHEN m.content #>> '{form,0,action,key}' IS NOT NULL THEN EXISTS (
            SELECT 1 FROM message newer JOIN contact_point recipient ON recipient.id=newer.target_id
            JOIN contact_point original ON original.id=m.target_id AND original.actor_id=recipient.actor_id
            WHERE newer.source_id=m.source_id AND newer.organization_id=m.organization_id
                AND newer.content #>> '{form,0,action,key}'=m.content #>> '{form,0,action,key}'
                AND (newer.content #>> '{form,0,action,version}')::int > (m.content #>> '{form,0,action,version}')::int
        ) WHEN m.content #>> '{form,0,plan,key}' IS NOT NULL THEN EXISTS (
            SELECT 1 FROM message newer JOIN contact_point recipient ON recipient.id=newer.target_id
            JOIN contact_point original ON original.id=m.target_id AND original.actor_id=recipient.actor_id
            WHERE newer.source_id=m.source_id AND newer.organization_id=m.organization_id
                AND (newer.created_at,newer.id)>(m.created_at,m.id)
                AND newer.content #>> '{form,0,plan,key}'=m.content #>> '{form,0,plan,key}'
        ) ELSE false END
        SQL;

    private const string OPEN_FORM = <<<'SQL'
        m.content #>> '{form,0,plan,preview}' IS NULL
        AND NOT EXISTS (SELECT 1 FROM form_resolution r WHERE r.message_id=m.id)
        AND NOT EXISTS (SELECT 1 FROM message answer WHERE answer.in_reply_to=m.id AND jsonb_exists(answer.content, 'answers'))
        AND NOT
        SQL
        .' ('.self::SUPERSEDED.')';

    public const string WORK_RESULT = <<<'SQL'
        m.observed_as IS NULL AND (m.content #>> '{operation,state}') IN ('completed','failed','cancelled')
        SQL;

    // Apply before coalescing and again on wake and display checks. Routine work
    // still reaches the ordinary inbox. A separate form can still require a reply.
    public const string ALERT = "CASE WHEN jsonb_exists(m.content, 'form') THEN (".self::OPEN_FORM.')'
        ." WHEN jsonb_exists(m.content, 'operation') THEN (".self::WORK_RESULT.') ELSE true END';
}
