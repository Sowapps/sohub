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
    // An observation replaces the previous sample. A late retry cannot make it fresh.
    public static function record(Database $db, Context $host, stdClass $write): Outcome
    {
        $data = $write->input;
        if (isset($data->incident) && $data->state !== 'permission') throw Fault::invalid();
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
        $point = $db->run(<<<'SQL'
            SELECT b.target_id FROM host_binding b
            JOIN contact_point p ON p.id=b.target_id AND p.instance_id=b.instance_id
            WHERE b.target_id=? AND b.instance_id=? AND b.context_id=? AND b.organization_id=?
                AND b.revoked_at IS NULL AND p.ended_at IS NULL
                AND NOT EXISTS (SELECT FROM unavailable_session WHERE contact_id=p.id)
            FOR UPDATE OF b
            SQL, [$id,$data->instance,$host->id,$host->organization])->fetchColumn();
        if (!$point) throw Fault::hidden();
        $row = $db->run(<<<'SQL'
            INSERT INTO session_activity AS a (contact_id, instance_id, request_id, state, client, server_name,
                project, observed_at, intervention) VALUES (?,?,?,?,?,?,?,?::timestamptz,?)
            ON CONFLICT (contact_id) DO UPDATE SET
                state=excluded.state, request_id=excluded.request_id, observed_at=excluded.observed_at,
                client=excluded.client, server_name=excluded.server_name, project=excluded.project,
                intervention=CASE WHEN ?::uuid IS NOT NULL THEN excluded.intervention
                    WHEN a.state='permission' AND excluded.state='permission'
                    AND a.observed_at >= excluded.observed_at - interval '15 seconds'
                    THEN a.intervention ELSE excluded.intervention END
            WHERE a.instance_id=excluded.instance_id AND a.observed_at < excluded.observed_at
                AND a.request_id<>excluded.request_id
            RETURNING contact_id
            SQL, [$id,$data->instance,$write->request_id,$data->state,$data->client,$data->server??null,
                $data->project??null,$data->observed_at,$data->state==='permission'?($data->incident??(string)Uuid::v7()):null,
                $data->incident??null])->fetchColumn();
        if (!$row && !$db->run(<<<'SQL'
            SELECT 1 FROM session_activity WHERE contact_id=? AND instance_id=? AND request_id=? AND state=?
                AND observed_at=?::timestamptz AND client=? AND server_name IS NOT DISTINCT FROM ?
                AND project IS NOT DISTINCT FROM ? AND (?::uuid IS NULL OR intervention=?::uuid)
            SQL, [$id,$data->instance,$write->request_id,$data->state,$data->observed_at,$data->client,
                $data->server??null,$data->project??null,$data->incident??null,$data->incident??null])->fetchColumn()) {
            throw new Fault('stale_revision',409,'A newer observation is available.');
        }
        return new Outcome(['id'=>$id],$write->request_id);
    }

    // Only attach to a previously authorized retained session. Never grant a new target.
    public static function describe(Database $db, string $contact, bool $closed): array
    {
        $row = $db->run(<<<'SQL'
            SELECT client, server_name AS server, project,
                CASE WHEN a.observed_at + interval '15 seconds' > statement_timestamp() THEN state ELSE 'unknown' END AS state,
                to_char(a.observed_at, 'YYYY-MM-DD"T"HH24:MI:SS"Z"') AS observed_at
            FROM session_activity a JOIN contact_point p ON p.id=a.contact_id AND p.instance_id=a.instance_id
            WHERE contact_id=?
            SQL, [$contact])->fetch(PDO::FETCH_ASSOC);
        if (!$row) return [];
        if ($closed) $row['state']='offline';
        return ['activity'=>array_filter($row,static fn ($v) => $v !== null)];
    }
}
