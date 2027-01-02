<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Infrastructure;

use PDO;
use Sowapps\SoHub\Application\{Access, ActionStore, Context};
use Sowapps\SoHub\Protocol\{Fault, Operation};

final readonly class AgentActions implements ActionStore
{
    private const string SCOPE = 'organization_id=? AND owner_id=? AND source_id=? AND contact_id=? AND instance_id=?';

    public function __construct(private Database $db, private Access $access) {}

    public function binding(Context $caller, string $contact, bool $agent, bool $write): array
    {
        if ($write) {
            $this->db->run('SELECT pg_advisory_xact_lock(hashtextextended(?,0))',['actions:'.$contact]);
        }
        $pair = $this->db->run(SessionWindow::OWNED.<<<'SQL'
             AND p.id=? AND p.organization_id=? AND p.ended_at IS NULL
             AND least(h.expires_at,s.expires_at)>clock_timestamp()
             AND EXISTS (SELECT 1 FROM allowed_operation g WHERE g.context_id=s.id AND g.operation='messages.send'
                 AND g.major=1 FOR SHARE)
             AND EXISTS (SELECT 1 FROM allowed_contact g WHERE g.context_id=s.id AND g.contact_id=owner.source_id FOR SHARE)
             FOR SHARE
            SQL, [$contact,$caller->organization])->fetch(PDO::FETCH_ASSOC) ?: throw Fault::hidden();
        $owner = $agent ? $this->access->current(SessionWindow::viewer($this->db,$pair['issuer'],$contact)) : $caller;
        if ($owner->source !== $pair['source_id'] || $owner->actor !== $pair['actor_id']
            || !in_array(Operation::Actions,$owner->operations,true)) throw Fault::hidden();
        $target = $this->access->target($owner,$contact);
        if (!in_array('text.receive.v1',$target['capabilities'],true)
            || $target['instance_id'] !== $pair['instance_id']) throw Fault::hidden();
        if ($agent) $this->access->target($caller,$owner->source);
        return ['organization'=>$caller->organization,'owner'=>$owner->actor,'source'=>$owner->source,
            'contact'=>$contact,'instance'=>$target['instance_id']];
    }

    public function authoredWork(Context $caller, array $binding): ?array
    {
        return (new OperationHistory($this->db))->summary($caller,$binding['source'])['work'];
    }

    public function guideVersions(array $binding, array $modules): array
    {
        return $this->db->run(<<<'SQL'
            SELECT g.module,g.active_version FROM contact_point p
            JOIN device d ON d.id=p.device_id AND d.organization_id=p.organization_id
            JOIN device_guide g ON g.device_id=d.id AND g.active_version IS NOT NULL
            WHERE p.id=? AND p.instance_id=? AND p.organization_id=? AND p.ended_at IS NULL
                AND d.owner_id=? AND d.revoked_at IS NULL
                AND g.module IN (SELECT jsonb_array_elements_text(?::jsonb))
            ORDER BY g.module FOR SHARE OF d,g
            SQL, [$binding['contact'],$binding['instance'],$binding['organization'],$binding['owner'],
                json_encode($modules,JSON_THROW_ON_ERROR)])->fetchAll(PDO::FETCH_KEY_PAIR);
    }

    public function receipt(string $sender, string $request, string $intent): ?array
    {
        $this->db->run('SELECT pg_advisory_xact_lock(hashtextextended(?,0))',['task:'.$sender.$request]);
        $row = $this->db->run('SELECT intent,receipt FROM agent_action_receipt WHERE sender_id=? AND request_id=?',
            [$sender,$request])->fetch(PDO::FETCH_ASSOC);
        if (!$row) return null;
        if ($row['intent'] !== $intent) throw new Fault('request_conflict',409,'The request ID already identifies another write.');
        return json_decode($row['receipt'],true,flags:JSON_THROW_ON_ERROR);
    }

    public function remember(string $sender, string $request, string $intent, array $receipt): void
    {
        $this->db->run('INSERT INTO agent_action_receipt VALUES (?,?,?,?,?)',[
            $sender,$request,$receipt['action_id'] ?? $receipt['id'],$intent,json_encode($receipt,JSON_THROW_ON_ERROR),
        ]);
    }

    public function taskId(string $source, string $request): string
    {
        return $this->db->run("SELECT receipt->>'id' FROM agent_action_receipt WHERE sender_id=? AND request_id=?",
            [$source,$request])->fetchColumn() ?: throw Fault::hidden();
    }

    public function declarations(array $binding, ?string $id = null, ?string $key = null): array
    {
        $where = $key !== null ? 'name=?' : ($id !== null ? 'id=?' : 'definition IS NOT NULL');
        $params = array_values($binding);
        if ($key !== null || $id !== null) $params[] = $key ?? $id;
        $rows = $this->db->run('SELECT id,name AS key,version,revision,definition FROM agent_action WHERE '
            .self::SCOPE.' AND '.$where.' ORDER BY name LIMIT 32', $params);
        $items = [];
        while ($row = $rows->fetch(PDO::FETCH_ASSOC)) {
            if ($row['definition'] !== null) $row['definition'] = json_decode($row['definition'],flags:JSON_THROW_ON_ERROR);
            $items[] = $row;
        }
        return $items;
    }

    public function saveDeclaration(array $binding, array $action): void
    {
        $this->db->run("DELETE FROM form_draft WHERE resource_type='action' AND resource_id=?",[$action['id']]);
        $this->db->run(<<<'SQL'
            INSERT INTO agent_action (organization_id,owner_id,source_id,contact_id,instance_id,id,name,version,revision,definition)
            VALUES (?,?,?,?,?,?,?,?,?,?) ON CONFLICT (id) DO UPDATE SET
                version=excluded.version, revision=excluded.revision, definition=excluded.definition
            SQL, [...array_values($binding),$action['id'],$action['key'],$action['version'],$action['revision'],
                isset($action['definition']) ? json_encode($action['definition'],JSON_THROW_ON_ERROR) : null]);
    }

    public function tasks(array $binding, ?string $id = null, ?string $cursor = null,
        ?array $action = null, bool $completed = false): array
    {
        $params = array_values($binding);
        $where = '';
        if ($id !== null || $cursor !== null) {
            $where = $id !== null ? ' AND id=?' : ' AND id<?';
            $params[] = $id ?? $cursor;
        }
        $limit = 26;
        if ($completed) $where .= " AND data->>'state'='completed'";
        if ($action !== null) {
            $where .= ' AND action_id=? AND version=?';
            $params[] = $action['id'];
            $params[] = $action['version'];
            $limit = 1;
        }
        $scope = self::SCOPE;
        $rows = $this->db->run(<<<SQL
            SELECT t.id,t.action_id,t.version,t.revision,t.data,t.message_id,
                to_char(t.created_at,'YYYY-MM-DD"T"HH24:MI:SS"Z"') AS created_at,
                to_char(t.expires_at,'YYYY-MM-DD"T"HH24:MI:SS"Z"') AS expires_at,
                a.version=t.version AND a.definition IS NOT NULL AS current,
                d.state AS delivery, m.withdrawn_at IS NOT NULL AS withdrawn
            FROM (SELECT * FROM agent_task WHERE $scope $where ORDER BY id DESC LIMIT $limit) t
            JOIN agent_action a ON a.id=t.action_id
            LEFT JOIN message m ON m.id=t.message_id
            LEFT JOIN delivery d ON d.message_id=m.id
            ORDER BY t.id DESC
            SQL, $params);
        $items = [];
        while ($row = $rows->fetch(PDO::FETCH_ASSOC)) {
            $row['data'] = (array) json_decode($row['data'],flags:JSON_THROW_ON_ERROR);
            $items[] = $row;
        }
        return $items;
    }

    public function previewMessage(array $binding, string $task): ?string
    {
        // Only a reply to this exact request, from the bound agent to the
        // original client. Never walk the thread or fall back past a replacement.
        $superseded = InteractionState::SUPERSEDED;
        $row = $this->db->run(<<<SQL
            SELECT m.id, m.withdrawn_at, d.state, ($superseded) AS superseded,
                m.content #>> '{form,0,plan,preview}' AS reason
            FROM agent_task_notice n JOIN message parent ON parent.id=n.message_id
            JOIN message m ON m.in_reply_to=n.message_id
            JOIN delivery_status d ON d.message_id=m.id
            WHERE n.task_id=? AND m.organization_id=? AND m.source_id=? AND m.target_id=?
                AND parent.target_id=m.source_id AND parent.source_id=m.target_id
                AND parent.target_instance_id=? AND parent.withdrawn_at IS NULL
                AND m.content #>> '{form,0,plan,key}' IS NOT NULL
            ORDER BY m.created_at DESC,m.id DESC LIMIT 1
            SQL, [$task,$binding['organization'],$binding['contact'],$binding['source'],$binding['instance']])
            ->fetch(PDO::FETCH_ASSOC);
        if (!$row || $row['superseded'] || $row['withdrawn_at'] || $row['reason'] === null
            || !in_array($row['state'],['transmitted','received','read'],true)) return null;
        return $row['id'];
    }

    public function saveTask(array $binding, array $task): void
    {
        $this->db->run("DELETE FROM form_draft WHERE resource_type='task' AND resource_id=?",[$task['id']]);
        $this->db->run(<<<'SQL'
            INSERT INTO agent_task (organization_id,owner_id,source_id,contact_id,instance_id,id,action_id,version,
                revision,data,message_id,expires_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)
            ON CONFLICT (id) DO UPDATE SET revision=excluded.revision, data=excluded.data, message_id=excluded.message_id
            SQL, [...array_values($binding),$task['id'],$task['action_id'],$task['version'],$task['revision'],
                json_encode($task['data'],JSON_THROW_ON_ERROR),$task['message_id'],$task['expires_at']]);
    }

    public function notice(string $message, string $task, string $state): void
    {
        $this->db->run('INSERT INTO agent_task_notice (message_id,task_id,state) VALUES (?,?,?)',[$message,$task,$state]);
    }

    public function files(Context $caller, array $binding, array $fields, array $answers, string $task): void
    {
        FormFiles::claim($this->db,$caller,$binding['contact'],$binding['instance'],$fields,$answers,$task);
    }
}
