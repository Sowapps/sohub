<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Infrastructure;

use PDO;
use Sowapps\SoHub\Application\{Context,ProjectStore};
use Sowapps\SoHub\Protocol\{Fault,Operation,ProjectContract};
use stdClass;

final readonly class ProjectOffers implements ProjectStore
{
    private const string SCOPE = 'p.consent_id=? AND p.organization_id=? AND p.owner_id=?';

    public function __construct(private Database $db) {}

    public function operations(string $consent, Context $owner): array
    {
        $action = $this->db->run('SELECT bool_or(p.trial_id IS NOT NULL) AS trial
            FROM offered_assistant_project p WHERE '.self::SCOPE.' HAVING count(*)>0',
            [$consent,$owner->organization,$owner->actor])->fetch(PDO::FETCH_ASSOC);
        if (!$action) return [];
        return $action['trial'] ? [Operation::Projects,Operation::ProjectTrial] : [Operation::Projects];
    }

    private function scope(Context $caller): array
    {
        return [$caller->delegation,$caller->organization,$caller->represented];
    }

    public function page(Context $caller, ?string $cursor): array
    {
        $sql = <<<'SQL'
            SELECT p.id,p.name,
                to_char(p.expires_at AT TIME ZONE 'UTC','YYYY-MM-DD"T"HH24:MI:SS"Z"') AS expires_at,
                p.trial_id,p.enabled,p.revision,
                to_char(p.trial_until AT TIME ZONE 'UTC','YYYY-MM-DD"T"HH24:MI:SS"Z"') AS trial_until,
                (SELECT jsonb_agg(jsonb_build_object('name',s.name,'state',s.state,'observed_at',
                    to_char(s.observed_at AT TIME ZONE 'UTC','YYYY-MM-DD"T"HH24:MI:SS"Z"')) ORDER BY s.position)
                    FROM assistant_project_service s WHERE s.project_id=p.id) AS services
            FROM offered_assistant_project p
            WHERE (?::uuid IS NULL OR p.id>?) AND
            SQL;
        $rows = $this->db->run($sql.' '.self::SCOPE.' ORDER BY p.id LIMIT 26',
            [$cursor,$cursor,...$this->scope($caller)])->fetchAll(PDO::FETCH_ASSOC);
        $result = ['items'=>[]];
        foreach (array_slice($rows,0,25) as $row) {
            $item = ['id'=>$row['id'],'name'=>$row['name'],'expires_at'=>$row['expires_at'],
                'services'=>json_decode($row['services'] ?? '[]',true,flags:JSON_THROW_ON_ERROR)];
            if ($row['trial_id'] && in_array(Operation::ProjectTrial,$caller->operations,true)) {
                $item['trial'] = ['id'=>$row['trial_id'],'enabled'=>$row['enabled'],'revision'=>$row['revision'],
                    'action'=>ProjectContract::ACTION,'expires_at'=>$row['trial_until']];
            }
            $result['items'][] = $item;
        }
        if (count($rows)>25) $result['next_cursor'] = $rows[24]['id'];
        return $result;
    }

    public function lockTrial(Context $caller, string $project, string $trial): int
    {
        $state = $this->db->run('SELECT t.revision FROM offered_assistant_project p
            JOIN assistant_project a ON a.id=p.id JOIN assistant_project_trial t ON t.id=p.trial_id
            WHERE p.id=? AND p.trial_id=? AND '.self::SCOPE.' FOR SHARE OF a FOR UPDATE OF t',
            [$project,$trial,...$this->scope($caller)])->fetchColumn();
        if ($state===false) throw Fault::hidden();
        return $state;
    }

    public function receipt(Context $caller, stdClass $write): ?array
    {
        $this->db->run('SELECT pg_advisory_xact_lock(hashtextextended(?,0))',[$caller->delegation.$write->request_id]);
        $row = $this->db->run('SELECT trial_id AS id,revision,revision=1 AS enabled,
            trial_id=? AND revision=? AND (revision=1)=?::boolean AND expires_at=?::timestamptz AS identical
            FROM assistant_trial_receipt WHERE consent_id=? AND request_id=?',
            [$write->input->trial_id,$write->expected_revision+1,$write->input->enabled?'true':'false',
                $write->expires_at,$caller->delegation,$write->request_id])->fetch(PDO::FETCH_ASSOC);
        if (!$row) return null;
        if (!$row['identical']) throw new Fault('request_conflict',409,'This request has a different intent.');
        unset($row['identical']);
        return $row;
    }

    public function switchTrial(Context $caller, stdClass $write): array
    {
        $state = $this->db->run('UPDATE assistant_project_trial SET revision=revision+1,enabled=?::boolean
            WHERE id=? AND revision=? AND revoked_at IS NULL AND expires_at>clock_timestamp()
            AND ?::timestamptz>clock_timestamp() RETURNING id,revision,enabled',
            [$write->input->enabled?'true':'false',$write->input->trial_id,$write->expected_revision,$write->expires_at])
            ->fetch(PDO::FETCH_ASSOC);
        if (!$state) throw new Fault('expired',410,'The trial or request expired.');
        $this->db->run('INSERT INTO assistant_trial_receipt (consent_id,request_id,trial_id,revision,expires_at)
            VALUES (?,?,?,?,?)',[$caller->delegation,$write->request_id,$state['id'],$state['revision'],$write->expires_at]);
        return $state;
    }

    public function confirm(Context $caller, array $result): void
    {
        // Another live project must not validate an expired or withdrawn one.
        if (isset($result['items'])) {
            $visible = $this->db->run("SELECT count(*) FROM offered_assistant_project p
                JOIN jsonb_array_elements(?::jsonb) item ON p.id=(item->>'id')::uuid
                    AND (item->'trial' IS NULL OR p.trial_id=(item->'trial'->>'id')::uuid)
                WHERE ".self::SCOPE,[json_encode($result['items'],JSON_THROW_ON_ERROR),...$this->scope($caller)])
                ->fetchColumn();
            if ($visible!==count($result['items'])) throw Fault::denied();
        } elseif (!$this->db->run('SELECT 1 FROM offered_assistant_project p WHERE p.trial_id=? AND '.self::SCOPE,
            [$result['id'],...$this->scope($caller)])->fetchColumn()) {
            throw Fault::denied();
        }
    }
}
