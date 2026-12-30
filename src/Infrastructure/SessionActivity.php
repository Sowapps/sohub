<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Infrastructure;

use PDO;
use Sowapps\SoHub\Application\{Context,Outcome};
use Sowapps\SoHub\Protocol\Fault;
use stdClass;
use Symfony\Component\Uid\Uuid;

final class SessionActivity
{
    // Membership comes exclusively from the recorded native handoff. A failed
    // batch followed by individual retries never shares evidence or replies.
    public const string BATCH_MEMBERS = <<<'SQL'
        SELECT h.id AS head_delivery, h.message_id AS head_message, d.id AS member_delivery,
            d.message_id AS member_message, d.organization_id, a.batch_position, m.source_id, m.target_id
        FROM delivery_attempt a
        JOIN delivery_attempt root ON root.id=a.batch_head AND root.outcome='transmitted'
            AND root.context_id=a.context_id AND root.instance_id=a.instance_id
            AND root.organization_id=a.organization_id AND root.batch_head IS NULL
        JOIN delivery h ON h.id=root.delivery_id AND h.organization_id=root.organization_id
        JOIN delivery d ON d.id=a.delivery_id AND d.organization_id=a.organization_id
        JOIN message first ON first.id=h.message_id AND first.organization_id=h.organization_id
            AND first.target_instance_id=root.instance_id AND first.channel IN ('web','phone')
        JOIN message m ON m.id=d.message_id AND m.organization_id=d.organization_id
            AND m.source_id=first.source_id AND m.target_id=first.target_id AND m.target_instance_id=a.instance_id
            AND m.actor_id=first.actor_id AND m.client_id=first.client_id AND m.channel=first.channel
            AND m.represented_id IS NOT DISTINCT FROM first.represented_id
        WHERE a.batch_head IS NOT NULL AND a.outcome='transmitted'
        SQL;

    // An observation replaces the previous sample. A late retry cannot make it fresh.
    public static function record(Database $db, Context $host, stdClass $write): Outcome
    {
        $data = $write->input;
        if (isset($data->incident) && $data->state !== 'permission') throw Fault::invalid();
        if (isset($data->permission_offer) && !isset($data->incident)) throw Fault::invalid();
        $bound = isset($data->permission_offer) ? 'true' : 'false';
        $stamp = strtotime($data->observed_at);
        if ($stamp > time()+2 || $stamp < time()-14 || strtotime($write->expires_at) > $stamp+15) {
            throw Fault::invalid();
        }
        foreach ([$data->client,$data->server??null,$data->project??null] as $label) {
            if ($label !== null && (trim($label) === '' || preg_match('~[\p{C}/\\\\]~u',$label))) {
                throw Fault::invalid();
            }
        }
        $id = $data->contact_point_id;
        $queue = $data->queued_messages ?? [];
        $started = $data->started_message ?? null;
        $withheld = $data->withheld_message ?? null;
        $messages = $started ? [...$queue,$started] : $queue;
        if ($withheld) $messages[] = $withheld;
        if (count($messages) !== count(array_unique(array_map('strtolower',$messages)))) {
            throw Fault::invalid();
        }
        $fingerprint = $messages ? hash('sha256',json_encode($withheld ? [$queue,$started,$withheld] : [$queue,$started], JSON_THROW_ON_ERROR)) : null;
        // A text receipt is independent of the queue and native work milestones.
        // Keep the previous fingerprint for clients without this extension.
        $reference = $data->referenced_message ?? null;
        $retrieved = $data->retrieved_message ?? null;
        if ($reference || $retrieved) {
            $fingerprint = hash('sha256',json_encode([$fingerprint,$reference,$retrieved], JSON_THROW_ON_ERROR));
            $messages = array_unique(array_map('strtolower', array_filter([...$messages,$reference,$retrieved])));
        }
        $point = $db->run(<<<'SQL'
            SELECT p.capabilities FROM host_binding b
            JOIN contact_point p ON p.id=b.target_id AND p.instance_id=b.instance_id
            WHERE b.target_id=? AND b.instance_id=? AND b.context_id=? AND b.organization_id=?
                AND b.revoked_at IS NULL AND p.ended_at IS NULL
                AND NOT EXISTS (SELECT FROM unavailable_session WHERE contact_id=p.id)
            FOR UPDATE OF b
            SQL, [$id,$data->instance,$host->id,$host->organization])->fetchColumn();
        if (!$point) throw Fault::hidden();
        if ($queue || $withheld) {
            $capabilities = json_decode($point, true, flags: JSON_THROW_ON_ERROR);
            $legacy = LegacyMilestones::for($data->client);
            if (($queue && !in_array('queue.report.v1', [...$capabilities, ...$legacy], true))
                || ($withheld && !in_array('withheld.report.v1', [...$capabilities, ...$legacy], true))) {
                throw Fault::invalid();
            }
        }
        $blocked = $data->steer_blocked_message ?? null;
        $reason = $data->steer_reason ?? null;
        if (($blocked === null) !== ($reason === null)) throw Fault::invalid();
        if ($blocked !== null) {
            if (!$db->run(<<<'SQL'
                SELECT 1 FROM message m JOIN delivery d ON d.message_id=m.id
                WHERE m.id=? AND m.organization_id=? AND m.target_id=? AND m.target_instance_id=?
                    AND m.channel IN ('phone','web') AND m.observed_as IS NULL
                SQL, [$blocked,$host->organization,$id,$data->instance])->fetchColumn()) throw Fault::hidden();
            $fingerprint = hash('sha256',json_encode([$fingerprint,$blocked,$reason], JSON_THROW_ON_ERROR));
        }
        // The retry fingerprint describes the request. The stored binding can also
        // be inherited when an older client keeps the existing incident alive.
        if (isset($data->permission_offer)) $fingerprint = hash('sha256','offer/'.$fingerprint);
        $row = $db->run(<<<'SQL'
            INSERT INTO session_activity AS a (contact_id, instance_id, request_id, state, client, server_name,
                project, observed_at, intervention, milestone_key, steer_blocked_message, steer_reason, native_queue, permission_offer)
                VALUES (?,?,?,?,?,?,?,?::timestamptz,?,?,?,?,?,?)
            ON CONFLICT (contact_id) DO UPDATE SET
                steer_blocked_message=excluded.steer_blocked_message, steer_reason=excluded.steer_reason,
                native_queue=excluded.native_queue,
                state=excluded.state, milestone_key=excluded.milestone_key, request_id=excluded.request_id, observed_at=excluded.observed_at,
                client=excluded.client, server_name=excluded.server_name, project=excluded.project,
                (intervention,permission_offer)=(SELECT kept.id, excluded.permission_offer
                    OR (a.permission_offer AND kept.id IS NOT DISTINCT FROM a.intervention)
                    FROM (SELECT CASE WHEN ?::uuid IS NOT NULL THEN excluded.intervention
                    WHEN a.state='permission' AND excluded.state='permission'
                    AND a.observed_at >= excluded.observed_at - interval '15 seconds'
                    THEN a.intervention ELSE excluded.intervention END AS id) kept)
            WHERE a.instance_id=excluded.instance_id AND a.observed_at < excluded.observed_at
                AND a.request_id<>excluded.request_id
            RETURNING contact_id
            SQL, [$id,$data->instance,$write->request_id,$data->state,$data->client,$data->server??null,
                $data->project??null,$data->observed_at,$data->state==='permission'?($data->incident??(string)Uuid::v7()):null,
                $fingerprint,$blocked,$reason,isset($data->native_queue)?'true':'false',$bound,$data->incident??null])->fetchColumn();
        if (!$row && !$db->run(<<<'SQL'
            SELECT 1 FROM session_activity WHERE contact_id=? AND instance_id=? AND request_id=? AND state=?
                AND observed_at=?::timestamptz AND client=? AND server_name IS NOT DISTINCT FROM ?
                AND project IS NOT DISTINCT FROM ? AND milestone_key IS NOT DISTINCT FROM ? AND native_queue=? AND (?::uuid IS NULL OR intervention=?::uuid)
            SQL, [$id,$data->instance,$write->request_id,$data->state,$data->observed_at,$data->client,
                $data->server??null,$data->project??null,$fingerprint,isset($data->native_queue)?'true':'false',$data->incident??null,$data->incident??null])->fetchColumn()) {
            throw new Fault('stale_revision',409,'A newer observation is available.');
        }
        if ($row) SessionWindow::succeeded($db, $id);
        if ($row && $messages) {
            // A delivery can be acknowledged before a late text read. Only a
            // still-transmitted anchor can acquire new queue or start evidence.
            $members = self::BATCH_MEMBERS;
            $count = $db->run(<<<SQL
                WITH validated AS (
                    SELECT d.id, d.state, (m.id IS NOT DISTINCT FROM ?::uuid) AS started,
                        (m.id IS NOT DISTINCT FROM ?::uuid) AS withheld,
                        (m.id IS NOT DISTINCT FROM ?::uuid) AS referenced,
                        (m.id IS NOT DISTINCT FROM ?::uuid) AS retrieved,
                        (m.id IN (SELECT value::uuid FROM jsonb_array_elements_text(?::jsonb))) AS queued
                    FROM delivery d JOIN message m ON m.id=d.message_id AND m.organization_id=d.organization_id
                    JOIN delivery_attempt a ON a.delivery_id=d.id AND a.outcome='transmitted'
                    WHERE m.target_id=? AND m.target_instance_id=? AND m.organization_id=?
                        AND m.id IN (SELECT value::uuid FROM jsonb_array_elements_text(?::jsonb))
                        AND a.context_id=? AND a.instance_id=m.target_instance_id AND a.batch_head IS NULL
                        AND d.state IN ('transmitted','received') AND m.observed_as IS NULL
                    FOR UPDATE OF d
                ), eligible AS (
                    SELECT id, started AND state='transmitted' AS started,
                        withheld AND state='transmitted' AS withheld, referenced, retrieved,
                        queued AND state='transmitted' AS queued FROM validated
                ), recipients AS (
                    SELECT * FROM eligible
                    UNION ALL
                    SELECT b.member_delivery, e.started, e.withheld, e.referenced, e.retrieved, e.queued
                    FROM eligible e JOIN ($members) b ON b.head_delivery=e.id
                ), marked AS (
                    UPDATE delivery d SET
                        referenced_at=CASE WHEN e.referenced THEN COALESCE(d.referenced_at,clock_timestamp()) ELSE d.referenced_at END,
                        retrieved_at=CASE WHEN e.retrieved THEN COALESCE(d.retrieved_at,clock_timestamp()) ELSE d.retrieved_at END,
                        queued_at=CASE WHEN e.queued AND d.started_at IS NULL AND d.withheld_at IS NULL
                            THEN COALESCE(d.queued_at,clock_timestamp()) ELSE d.queued_at END,
                        started_at=CASE WHEN e.started AND d.withheld_at IS NULL
                            THEN COALESCE(d.started_at,clock_timestamp()) ELSE d.started_at END,
                        withheld_at=CASE WHEN e.withheld THEN COALESCE(d.withheld_at,clock_timestamp()) ELSE d.withheld_at END
                    FROM recipients e WHERE e.id=d.id AND d.state IN ('transmitted','received')
                        AND ((e.referenced AND d.referenced_at IS NULL) OR (e.retrieved AND d.retrieved_at IS NULL)
                            OR (d.withheld_at IS NULL AND (e.withheld
                                OR (d.started_at IS NULL AND (e.started OR (e.queued AND d.queued_at IS NULL))))))
                ) SELECT count(*) FROM validated
                SQL, [$started,$withheld,$reference,$retrieved,json_encode($queue,JSON_THROW_ON_ERROR),
                    $id,$data->instance,$host->organization,json_encode(array_values($messages),JSON_THROW_ON_ERROR),
                    $host->id])->fetchColumn();
            if ((int)$count !== count($messages)) throw Fault::hidden();
        }
        return new Outcome(['id'=>$id],$write->request_id);
    }

    // Only attach to a previously authorized retained session. Never grant a new target.
    public static function describe(Database $db, string $contact, bool $closed): array
    {
        $row = $db->run(<<<'SQL'
            SELECT client, server_name AS server, project,
                (SELECT true FROM workstation_lease w WHERE w.contact_id=a.contact_id AND w.instance_id=a.instance_id) AS workstation,
                CASE WHEN a.state='unknown' AND NOT a.capture_issued AND a.observed_at-a.episode_since>=interval '6 seconds'
                    AND a.observed_at>statement_timestamp()-interval '15 seconds' THEN a.capture_episode END AS capture_hint,
                CASE WHEN a.observed_at + interval '15 seconds' > statement_timestamp() THEN state ELSE 'unknown' END AS state,
                to_char(a.observed_at, 'YYYY-MM-DD"T"HH24:MI:SS"Z"') AS observed_at
            FROM session_activity a JOIN contact_point p ON p.id=a.contact_id AND p.instance_id=a.instance_id
            WHERE contact_id=?
            SQL, [$contact])->fetch(PDO::FETCH_ASSOC);
        if (!$row) return [];
        if ($row['workstation']) unset($row['capture_hint']);
        if ($closed) {
            $row['state']='offline';
            unset($row['capture_hint']);
        }
        return ['activity'=>array_filter($row,static fn ($v) => $v !== null)];
    }
}
