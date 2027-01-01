<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Infrastructure;

use PDO;
use Sowapps\SoHub\Protocol\{Contract,Fault};
use Symfony\Component\Uid\Uuid;

/** Installation console only. Never resolve a person or grant by display label. */
final readonly class AssistantProjectAdmin
{
    public function __construct(private Database $db) {}

    public function run(array $arguments): array
    {
        $action = array_shift($arguments);
        $size = match ($action) {
            'identify'=>[2,3], 'publish','trial'=>[6], 'observe'=>[9],
            'withdraw','withdraw-trial'=>[5], default=>[],
        };
        if (!in_array(count($arguments),$size,true)) throw Fault::invalid();
        $identifiers = $action==='identify' ? count($arguments) : ($action==='publish' ? 4 : 5);
        foreach (array_slice($arguments,0,$identifiers) as $id) {
            if (!Uuid::isValid($id)) throw Fault::invalid();
        }
        return $this->db->transaction(function () use ($action,$arguments) {
            [$client,$phone] = $arguments;
            $contact = $action==='identify' ? ($arguments[2] ?? null) : $arguments[3];
            $rows = $this->db->run('SELECT ch.consent_id,ch.contact_id,r.organization_id,r.owner_id,a.context_id
                FROM assistant_channel ch JOIN assistant_registration r USING (client_id)
                JOIN assistant_consent a ON a.id=ch.consent_id
                WHERE ch.client_id=? AND r.phone_id=? AND (?::uuid IS NULL OR ch.contact_id=?)
                LIMIT 2 FOR SHARE',[$client,$phone,$contact,$contact])->fetchAll(PDO::FETCH_ASSOC);
            if (count($rows)!==1) throw Fault::hidden();
            $row = $rows[0];
            $consent = $row['consent_id'];
            if ($action!=='identify' && $consent!==$arguments[2]) throw Fault::hidden();
            $scope = [$consent,$row['organization_id'],$row['owner_id']];
            if ($action==='withdraw' || $action==='withdraw-trial') {
                // Recovery remains possible after the assistant disconnects.
                $query = $action==='withdraw'
                    ? 'UPDATE assistant_project SET revoked_at=clock_timestamp()
                       WHERE id=? AND consent_id=? AND organization_id=? AND owner_id=? AND revoked_at IS NULL'
                    : 'UPDATE assistant_project_trial t SET revoked_at=clock_timestamp() FROM assistant_project p
                       WHERE t.id=? AND p.id=t.project_id AND p.consent_id=? AND p.organization_id=?
                           AND p.owner_id=? AND t.revoked_at IS NULL';
                if (!$this->db->run($query,[$arguments[4],...$scope])->rowCount()) throw Fault::hidden();
                return ['withdrawn'=>$arguments[4]];
            }
            $caller = (new CurrentAccess($this->db))->current($row['context_id']);
            if ($caller->channel!=='assistant' || $caller->source!==$row['contact_id']
                || [$caller->delegation,$caller->organization,$caller->represented]!==$scope) throw Fault::denied();
            if ($action==='identify') return ['consent'=>$consent,'contact'=>$caller->source];
            $time = end($arguments);
            $date = \DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s\Z',$time,new \DateTimeZone('UTC'));
            if (!$date || $date->format('Y-m-d\TH:i:s\Z')!==$time
                || (($date->getTimestamp()>time())!==($action!=='observe'))) throw Fault::invalid();
            if ($action==='publish') {
                Contract::text($arguments[4]);
                return ['project'=>$this->db->run('INSERT INTO assistant_project
                    (consent_id,organization_id,owner_id,name,expires_at) VALUES (?,?,?,?,?) RETURNING id',
                    [...$scope,$arguments[4],$time])->fetchColumn()];
            }
            $project = $arguments[4];
            if (!$this->db->run('SELECT 1 FROM assistant_project WHERE id=? AND consent_id=?
                AND organization_id=? AND owner_id=? AND revoked_at IS NULL AND expires_at>clock_timestamp()
                FOR UPDATE',[$project,...$scope])->fetchColumn()) throw Fault::hidden();
            if ($action==='trial') {
                return ['trial'=>$this->db->run('INSERT INTO assistant_project_trial
                    (project_id,expires_at) VALUES (?,?) RETURNING id',[$project,$time])->fetchColumn()];
            }
            Contract::text($arguments[6]);
            $changed = $this->db->run('INSERT INTO assistant_project_service
                (project_id,position,name,state,observed_at) VALUES (?,?,?,?,?)
                ON CONFLICT (project_id,position) DO UPDATE SET state=excluded.state,observed_at=excluded.observed_at
                WHERE assistant_project_service.name=excluded.name
                    AND assistant_project_service.observed_at<excluded.observed_at',array_slice($arguments,4));
            if (!$changed->rowCount()) throw Fault::invalid();
            return ['observed_at'=>$time];
        });
    }
}
