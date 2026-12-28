<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Infrastructure;

use Sowapps\SoHub\Application\Context;
use Sowapps\SoHub\Application\TaskState;
use Sowapps\SoHub\Protocol\Fault;
use Sowapps\SoHub\Protocol\Operation;
use stdClass;
use Symfony\Component\Uid\Uuid;

/** Reuse the reply authorization and delivery lock. A draft can never submit an answer. */
final readonly class FormDrafts
{
    public function __construct(private Database $db, private DirectMessages $messages) {}

    private function target(Context $caller, string $id, string $kind, int $version, ?string $contact): array
    {
        if ($kind==='message') return $this->messages->draftTarget($caller,$id);
        if (!$contact || !$caller->canChooseTiming()) throw Fault::hidden();
        $actions=new AgentActions($this->db,new CurrentAccess($this->db));
        $binding=$actions->binding($caller,$contact,false,true);
        if ($kind==='task') {
            $task=$actions->tasks($binding,$id)[0] ?? throw Fault::hidden();
            if ($task['revision']!==$version || TaskState::observe($task,time())!=='question') throw TaskState::stale();
            return [$task['data']['form'] ?? throw Fault::hidden(), $task['expires_at']];
        }
        $action=$actions->declarations($binding,$id)[0] ?? throw Fault::hidden();
        if ($kind!=='action' || $action['revision']!==$version) throw TaskState::stale();
        return [$action['definition']->form ?? throw Fault::hidden(), 'infinity'];
    }

    public function exchange(Context $caller, string $id, ?stdClass $update, string $kind='message',
        int $version=0, ?string $contact=null): array
    {
        [$fields, $until] = $this->target($caller,$id,$kind,$version,$contact);
        $key = [$caller->organization, $caller->actor, $kind, $id, $version];
        $this->db->run('DELETE FROM form_draft WHERE resource_type=? AND resource_id=? AND expires_at<=now()', [$kind,$id]);
        $row = $this->db->run('SELECT revision,body,extract(epoch from share_until)::bigint AS deadline
            FROM form_draft WHERE organization_id=? AND owner_id=?
            AND resource_type=? AND resource_id=? AND resource_revision=? FOR UPDATE',$key)->fetch(\PDO::FETCH_ASSOC);
        $revision = $row['revision'] ?? 0;
        if (!$update) return self::status($revision,$row['deadline'] ?? null)
            + ['draft'=>$row ? json_decode($row['body'], flags: JSON_THROW_ON_ERROR) : null];
        if (($update->revision ?? null) !== $revision) throw new Fault('draft_changed',409,'Another screen changed the draft.');
        if (property_exists($update,'share')) {
            if (!$row || !is_bool($update->share) || count((array)$update)!==2) throw Fault::invalid();
            $share=$update->share;
            $expiry=$this->db->run("UPDATE form_draft SET share_id=?,share_context=?,share_contact=?,
                share_until=CASE WHEN ?::boolean THEN least(expires_at,clock_timestamp()+interval '15 minutes') END
                WHERE organization_id=? AND owner_id=? AND resource_type=? AND resource_id=? AND resource_revision=?
                RETURNING extract(epoch from share_until)::bigint",
                [$share ? (string)Uuid::v4() : null,$share ? $caller->id : null,$share ? $contact : null,
                    $share ? 'true':'false',...$key])->fetchColumn();
            return self::status($revision,$expiry);
        }
        return $this->write($key,$fields,$update,$revision,$until);
    }

    private static function status(int $revision, ?int $deadline): array
    {
        $shared=$deadline>time();
        return compact('revision','shared') + ['shared_until'=>$shared ? gmdate('Y-m-d\TH:i:s\Z',$deadline) : null];
    }

    // The second screen needs its own live device and a pairing with the original device.
    // No contact, message, attachment or execution right is copied to the second screen.
    public function resume(Context $caller, ?string $id, ?stdClass $update): array
    {
        if (!$caller->canChooseTiming() || !in_array(Operation::History,$caller->operations,true)) throw Fault::hidden();
        if ($update && (property_exists($update,'share') || !$id)) throw Fault::denied();
        $rows=$this->db->run(<<<'SQL'
            SELECT d.*,extract(epoch from d.share_until)::bigint AS deadline
            FROM form_draft d JOIN access_context c ON c.id=d.share_context AND c.actor_id=d.owner_id
              AND c.organization_id=d.organization_id AND c.revoked_at IS NULL AND c.expires_at>clock_timestamp()
            JOIN contact_point origin ON origin.id=c.source_id AND origin.ended_at IS NULL
            JOIN contact_point peer ON peer.id=? AND peer.actor_id=d.owner_id AND peer.organization_id=d.organization_id
              AND peer.device_id<>origin.device_id AND peer.ended_at IS NULL
            JOIN device a ON a.id=origin.device_id AND a.owner_id=d.owner_id AND a.revoked_at IS NULL
            JOIN device b ON b.id=peer.device_id AND b.owner_id=d.owner_id AND b.revoked_at IS NULL
            JOIN allowed_device source_access ON source_access.context_id=c.id AND source_access.device_id=a.id
            JOIN allowed_device peer_access ON peer_access.context_id=? AND peer_access.device_id=b.id
            WHERE d.organization_id=? AND d.owner_id=? AND d.share_until>clock_timestamp() AND d.expires_at>clock_timestamp()
              AND (?::uuid IS NULL OR d.share_id=?)
              AND EXISTS(SELECT 1 FROM allowed_device g WHERE
                (g.context_id=peer_access.context_id AND g.device_id=a.id) OR (g.context_id=c.id AND g.device_id=b.id)
                FOR SHARE)
            ORDER BY d.share_until DESC LIMIT 20 FOR SHARE OF c,origin,peer,a,b,source_access,peer_access
            SQL,[$caller->source,$caller->id,$caller->organization,$caller->actor,$id,$id])->fetchAll(\PDO::FETCH_ASSOC);
        $items=[];
        foreach ($rows as $item) {
            try {
                $owner=(new CurrentAccess($this->db))->current($item['share_context']);
                $key=[$caller->organization,$caller->actor,$item['resource_type'],$item['resource_id'],$item['resource_revision']];
                [$fields,$expires]=$this->target($owner,$item['resource_id'],$item['resource_type'],
                    $item['resource_revision'],$item['share_contact']);
            } catch (Fault $error) {
                if ($error->status>=500) throw $error;
                continue;
            }
            $until=gmdate('Y-m-d\TH:i:s\Z',$item['deadline']);
            if (!$id) {
                $items[]=['id'=>$item['share_id'],'label'=>$fields[0]->label,'until'=>$until];
                continue;
            }
            $row=$this->db->run('SELECT revision,body FROM form_draft WHERE share_id=? AND share_until>clock_timestamp()
                FOR UPDATE',[$id])->fetch(\PDO::FETCH_ASSOC) ?: throw Fault::hidden();
            $draft=json_decode($row['body'],flags:JSON_THROW_ON_ERROR);
            if (!$update) return ['form'=>$fields,'revision'=>$row['revision'],'draft'=>$draft,'until'=>$until];
            if (($update->revision ?? null)!==$row['revision']) throw TaskState::stale();
            if (!(($update->values ?? null) instanceof stdClass)) throw Fault::invalid();
            foreach ($fields as $field) if ($field->kind==='file') {
                $files=$draft->values->{$field->id} ?? [];
                if (($update->values->{$field->id} ?? $files)!==$files) throw Fault::denied();
                $update->values->{$field->id}=$files;
            }
            return $this->write($key,$fields,$update,$row['revision'],$expires);
        }
        if ($id) throw Fault::hidden();
        return compact('items');
    }

    private function write(array $key, array $fields, stdClass $update, int $revision, string $until): array
    {
        $values = $update->values ?? null;
        $step = $update->step ?? null;
        if (!$values instanceof stdClass || ($step !== 'review' && (!is_int($step) || $step<1 || $step>16))) throw Fault::invalid();
        $known = array_column($fields,null,'id');
        foreach ($values as $keyName=>$list) {
            $field = $known[$keyName] ?? null;
            if (!$field || !is_array($list) || !array_is_list($list) || count($list)>match ($field->kind) {
                'file'=>4, 'multiple'=>20, default=>1,
            }) throw Fault::invalid();
            foreach ($list as $value) {
                if (!is_string($value) || str_contains($value,"\0") || mb_strlen($value)>4096) throw Fault::invalid();
                if ($field->kind==='file' && !preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/D',$value)) throw Fault::invalid();
            }
        }
        $this->db->run("INSERT INTO form_draft (organization_id,owner_id,resource_type,resource_id,resource_revision,body,expires_at)
            VALUES (?,?,?,?,?,?,least(?::timestamptz,now()+interval '24 hours'))
            ON CONFLICT (organization_id,owner_id,resource_type,resource_id) DO UPDATE SET revision=form_draft.revision+1,
            body=excluded.body,expires_at=excluded.expires_at",
            [...$key,json_encode(compact('step','values'), JSON_THROW_ON_ERROR),$until]);
        return ['revision'=>$revision+1];
    }
}
