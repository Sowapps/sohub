<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Infrastructure;

use PDO;
use Sowapps\SoHub\Application\{Context, LaunchedSession, LaunchStore};
use Sowapps\SoHub\Protocol\Fault;
use Symfony\Component\Uid\Uuid;

final readonly class RunJournal implements LaunchStore
{
    public function __construct(private Database $db) {}

    private function identity(Context $viewer): array
    {
        return [$viewer->id,$viewer->organization,$viewer->actor];
    }

    private const string VISIBLE = <<<'SQL'
        JOIN launch_profile p ON p.id=r.profile_id
        JOIN launch_access a ON a.profile_id=p.id
        WHERE a.context_id=? AND p.organization_id=? AND p.owner_id=?
            AND (NOT r.hidden_names OR (a.hidden_names AND p.expires_at>clock_timestamp()))
            AND ((r.kind='agent' AND p.contract='agent.start.v1' AND a.agent_start)
                 OR (r.kind<>'agent' AND p.contract='inspect.files.v1'))
        SQL;

    public function offers(Context $viewer): array
    {
        $profiles = $this->db->run(<<<'SQL'
            SELECT p.id,p.folder,p.team AS "group",p.scope,p.revision AS version,p.contract,p.agent_name AS agent,
                   EXISTS (SELECT 1 FROM launch_run r WHERE r.profile_id=p.id AND r.kind='agent'
                        AND r.agent_revision=p.revision) AS consumed,
                   p.expires_at>clock_timestamp() AS current,a.hidden_names
            FROM launch_profile p JOIN launch_access a ON p.id=a.profile_id
            WHERE a.context_id=? AND p.organization_id=? AND p.owner_id=?
                AND (p.contract='inspect.files.v1' OR (p.contract='agent.start.v1' AND a.agent_start))
            ORDER BY p.id LIMIT 64 FOR SHARE OF p,a
            SQL,$this->identity($viewer))->fetchAll(PDO::FETCH_ASSOC);
        $offers=[];
        foreach ($profiles as $profile) {
            $hosts = $this->db->run(<<<'SQL'
                SELECT host_id,label,definition,online_until>clock_timestamp() AS online
                FROM launch_target WHERE profile_id=? ORDER BY priority,host_id LIMIT 33 FOR SHARE
                SQL,[$profile['id']])->fetchAll(PDO::FETCH_ASSOC);
            // A heartbeat may change availability but never authorize a different definition.
            $bindings = array_map(static fn($h)=>[$h['host_id'],$h['definition'],$h['label']],$hosts);
            $identity=[$profile['id'],$profile['scope'],$profile['version'],$profile['folder'],$profile['group'],$bindings];
            if ($profile['contract']==='agent.start.v1') {
                $identity[]=[$profile['contract'],$profile['agent']];
                $profile['hidden_names']=false;
            }
            $profile['revision']=hash('sha256',json_encode($identity,JSON_THROW_ON_ERROR));
            $offers[$profile['id']]=$profile+['hosts'=>$hosts];
        }
        return $offers;
    }

    public function receipt(Context $viewer, string $request, string $intent): ?array
    {
        $this->db->run("SELECT pg_advisory_xact_lock(hashtextextended(?,0))",['launch/'.$viewer->id.'/'.$request]);
        $row=$this->db->run('SELECT intent,result,profile_id FROM launch_receipt WHERE context_id=? AND request_id=?',
            [$viewer->id,$request])->fetch(PDO::FETCH_ASSOC);
        if (!$row) return null;
        $profile=$this->offers($viewer)[$row['profile_id']] ?? throw Fault::denied();
        if ($intent!==$row['intent']) throw new Fault('conflict',409,'The request ID is already in use.');
        $result=json_decode($row['result'],true,flags:JSON_THROW_ON_ERROR);
        if (($result['items'][0]['kind']==='agent') !== ($profile['contract']==='agent.start.v1')) throw Fault::hidden();
        if (!empty($result['items'][0]['hidden_names']) && (!$profile['current'] || !$profile['hidden_names'])) {
            throw Fault::hidden();
        }
        return $result;
    }

    public function remember(Context $viewer, string $request, string $profile, string $intent, array $result): void
    {
        $this->db->run('INSERT INTO launch_receipt VALUES (?,?,?,?,?)',
            [$viewer->id,$request,$profile,$intent,json_encode($result,JSON_THROW_ON_ERROR)]);
    }

    // Use the same observed state for history filters and individual receipts.
    private const string STATE = <<<'SQL'
        CASE WHEN r.state IN ('running','stop_requested') AND r.claimed_at < clock_timestamp()-interval '1 minute'
            THEN 'unknown' ELSE r.state END
        SQL;

    private const string FIELDS = <<<'SQL'
        r.id, r.profile_id, r.context_id, r.host_id, r.definition, r.offer_revision, r.folder, r.server,
        r.author, r.kind, r.hidden_names, r.agent_name AS agent, r.agent_revision,
        r.agent_until>clock_timestamp() AS within_deadline,
        SQL
        . ' ' . self::STATE . <<<'SQL'
         AS state, r.claimed_at, r.revision, r.percent, r.answer,
        to_char(r.created_at AT TIME ZONE 'UTC','YYYY-MM-DD"T"HH24:MI:SS"Z"') AS created_at,
        (r.kind<>'agent' AND r.state='failed' AND NOT EXISTS(SELECT 1 FROM launch_run t WHERE t.retry_of=r.id)) AS retryable
        SQL;

    public function history(Context $viewer, array $filters): array
    {
        $sql='SELECT '.self::FIELDS.' FROM launch_run r '.self::VISIBLE;
        $params=$this->identity($viewer);
        foreach (['folder'=>'lower(r.folder)=lower(?)','author'=>'lower(r.author)=lower(?)','state'=>self::STATE.'=?',
                     'date'=>"(r.created_at AT TIME ZONE 'UTC')::date=?::date",'cursor'=>'r.id<?'] as $key=>$condition) {
            if (isset($filters[$key])) {
                $sql.=' AND '.$condition;
                $params[]=$filters[$key];
            }
        }
        return $this->db->run($sql.' ORDER BY r.id DESC LIMIT 21',$params)->fetchAll(PDO::FETCH_ASSOC);
    }

    public function find(Context $viewer, string $id): array
    {
        $row=$this->db->run('SELECT '.self::FIELDS.',r.output FROM launch_run r '.self::VISIBLE.
            ' AND r.id=? FOR UPDATE OF r FOR SHARE OF p,a',[...$this->identity($viewer),$id])->fetch(PDO::FETCH_ASSOC);
        if (!$row) throw Fault::hidden();
        $row['output']=json_decode($row['output'],true,flags:JSON_THROW_ON_ERROR);
        return $row;
    }

    public function record(Context $viewer, array $profile, array $host, string $kind,
        ?string $prior = null, bool $hidden = false, ?string $startUntil = null): array
    {
        $id=(string)Uuid::v7();
        $statement=$this->db->run(<<<'SQL'
            INSERT INTO launch_run (id,profile_id,context_id,host_id,definition,offer_revision,
                author,folder,server,kind,state,retry_of,hidden_names,agent_name,agent_revision,agent_until)
            VALUES (?,?,?,?,?,?,(SELECT left(name,120) FROM contact_point WHERE id=?),?,?,?,?,?,?,?,?,?)
            ON CONFLICT (profile_id,agent_revision) WHERE kind='agent' DO NOTHING
            SQL,[$id,$profile['id'],$viewer->id,$host['host_id'],$host['definition'],
                $profile['revision'],$viewer->source,$profile['folder'],$host['label'],$kind,
                $host['online']?'recorded':'failed',$prior,$hidden?'true':'false',
                $profile['agent'],$kind==='agent'?$profile['version']:null,$startUntil]);
        if (!$statement->rowCount()) throw new Fault('conflict',409,'Review the original launch receipt.');
        return $this->find($viewer,$id);
    }

    /** Host control can retire a revoked job, but cannot fetch its output or change its executor. */
    public function assigned(string $id, string $context, string $profile, string $host, string $definition): array
    {
        $row=$this->db->run('SELECT '.self::FIELDS.' FROM launch_run r WHERE
            id=? AND context_id=? AND profile_id=? AND host_id=? AND definition=? FOR UPDATE OF r',
            [$id,$context,$profile,$host,$definition])->fetch(PDO::FETCH_ASSOC);
        return $row ?: throw Fault::denied();
    }

    /** Persist the exclusive claim before starting work outside the transaction. */
    public function claim(array $run): array
    {
        $statement=$this->db->run("UPDATE launch_run SET claimed_at=clock_timestamp()
            WHERE id=? AND revision=? AND claimed_at IS NULL
              AND ((kind='agent' AND state='recorded') OR (kind<>'agent' AND state='running' AND answer IS NOT NULL))",
            [$run['id'],$run['revision']]);
        if (!$statement->rowCount()) throw Fault::unavailable();
        return $this->update($run,'running',80);
    }

    /** Bind only a newly registered instance on the selected device. A missing
     * or duplicate witness never changes the outcome or rearms the run. */
    public function bindSession(array $run, LaunchedSession $session): void
    {
        $this->db->run('INSERT INTO launch_session (run_id,contact_id,instance_id)
            SELECT ?,p.id,p.instance_id FROM contact_point p
            JOIN access_context s ON s.source_id=p.id
            JOIN managed_credential k ON k.context_id=s.id AND k.kind=\'session\'
            JOIN launch_profile l ON l.organization_id=p.organization_id
            WHERE l.id=? AND p.id=? AND p.instance_id=? AND p.device_id=? AND p.name=?
                AND k.created_at >= ?::timestamptz AND p.ended_at IS NULL
            ON CONFLICT DO NOTHING',
            [$run['id'],$run['profile_id'],$session->contact,$session->instance,$run['host_id'],$run['agent'],$run['claimed_at']]);
    }

    public function readyContact(Context $viewer, array $run): ?string
    {
        // Reuse the authority behind the phone directory and its 15-second
        // observation window. Never follow a replacement by name or thread.
        $point=$this->db->run('WITH owned AS ('.SessionWindow::OWNED.') '.<<<'SQL'
            SELECT w.contact FROM launch_session j
            JOIN owned w ON w.contact=j.contact_id AND w.instance_id=j.instance_id
            JOIN launch_target t ON t.host_id=w.device_id AND t.profile_id=? AND t.online_until>statement_timestamp()
            JOIN session_activity a ON a.contact_id=w.contact AND a.instance_id=w.instance_id
            WHERE j.run_id=? AND w.issuer=? AND w.actor_id=? AND w.source_id=? AND w.organization_id=?
                AND w.device_id=? AND w.name=? AND w.closed IS NULL AND a.project=?
                AND a.observed_at >= ?::timestamptz AND a.observed_at > statement_timestamp()-interval '15 seconds'
                AND a.state IN ('idle','working','thinking')
                AND NOT EXISTS (SELECT FROM unavailable_session WHERE contact_id=w.contact)
            SQL,[$run['profile_id'],$run['id'],$viewer->id,$viewer->actor,$viewer->source,$viewer->organization,
                $run['host_id'],$run['agent'],$run['folder'],$run['claimed_at']])->fetchColumn();
        return $point ?: null;
    }

    /** Find only work addressed to this installed host and definition. */
    public function pending(string $profile, string $host, string $definition, bool $agents=false): array
    {
        return $this->db->run("SELECT context_id,id FROM launch_run
            WHERE profile_id=? AND host_id=? AND definition=? AND (kind='agent')=?::boolean
            AND state IN ('stop_requested','running','recorded') AND claimed_at IS NULL
            ORDER BY id LIMIT 32",[$profile,$host,$definition,$agents?'true':'false'])->fetchAll(PDO::FETCH_ASSOC);
    }

    public function update(array $run, string $state, int $percent, ?string $answer = null, ?array $lines = null): array
    {
        $changed=$this->db->run(<<<'SQL'
            UPDATE launch_run SET state=?,percent=?,revision=revision+1,answer=coalesce(?,answer),
                output=coalesce(?::jsonb,output)
            WHERE id=? AND revision=?
            SQL,[$state,$percent,$answer,isset($lines)?json_encode($lines,JSON_THROW_ON_ERROR):null,$run['id'],$run['revision']]);
        if (!$changed->rowCount()) throw new Fault('conflict',409,'The run has changed.');
        return array_replace($run,['state'=>$state,'revision'=>$run['revision']+1,'percent'=>$percent,
            'answer'=>$answer ?? $run['answer'],'retryable'=>$state==='failed' && $run['kind']!=='agent']);
    }
}
