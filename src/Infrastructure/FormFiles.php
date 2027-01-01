<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Infrastructure;

use PDO;
use Sowapps\SoHub\Application\{ChatDocument, Context, DocumentReader, FormAttachment, ImageStorage};
use Sowapps\SoHub\Protocol\{Fault, Operation};
use Symfony\Component\Uid\Uuid;

final readonly class FormFiles implements DocumentReader
{
    public function __construct(private Database $db, private ImageStorage $files) {}

    private static function recipient(Database $db, Context $caller, string $target, bool $document=false): string
    {
        if (!$caller->canChooseTiming()) throw Fault::denied();
        $point = (new CurrentAccess($db))->target($caller,$target);
        if ($document && !in_array('send.device.v1',$point['capabilities'],true)) {
            // A directory capability alone cannot authorize an upload. Check
            // the live delegate on every chunk and again at message commit.
            $context = $db->run('SELECT a.context_id FROM assistant_channel ch
                JOIN assistant_consent a ON a.id=ch.consent_id
                JOIN assistant_registration r ON r.client_id=ch.client_id
                WHERE ch.contact_id=? AND ch.documents_allowed AND r.phone_id=?
                    AND r.organization_id=? AND r.owner_id=? FOR SHARE',
                [$target,$caller->source,$caller->organization,$caller->actor])->fetchColumn();
            if (!$context || !in_array(Operation::Send,$caller->operations,true)) throw Fault::hidden();
            $delegate = (new CurrentAccess($db))->current($context);
            if ($delegate->source!==$target || !in_array(Operation::Document,$delegate->operations,true)) {
                throw Fault::hidden();
            }
            return $point['instance_id'];
        }
        if (!in_array('send.device.v1',$point['capabilities'],true)
            || !$db->run("SELECT 1 FROM host_binding b JOIN managed_credential k ON k.issuer_id=b.context_id
                JOIN access_context s ON s.id=k.context_id AND s.source_id=b.target_id
                WHERE b.target_id=? AND b.instance_id=? AND b.revoked_at IS NULL AND k.kind='session'
                AND s.revoked_at IS NULL AND s.expires_at>now() FOR SHARE OF b,s",[$target,$point['instance_id']])->fetchColumn()) {
            throw Fault::hidden();
        }
        return $point['instance_id'];
    }

    public function append(Context $caller, string $id, string $target, FormAttachment|ChatDocument $file, int $offset, string $chunk): int
    {
        $instance = self::recipient($this->db,$caller,$target,$file instanceof ChatDocument);
        if ($offset<0 || $chunk==='' || strlen($chunk)>1048576 || $offset+strlen($chunk)>$file->size) throw Fault::invalid();
        $org=$caller->organization;
        $this->db->run('SELECT pg_advisory_xact_lock(hashtextextended(?,0))',['form_files:'.$org]);
        $row=$this->db->run('SELECT *,expires_at>now() AS fresh FROM form_file WHERE id=? FOR UPDATE',[$id])->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            if ($offset!==0) throw Fault::invalid();
            $full=$this->db->run('SELECT count(*)>=1024 OR coalesce(sum(size_bytes),0)+?>268435456
                FROM form_file WHERE organization_id=?',[$file->size,$org])->fetchColumn();
            if ($full) throw new Fault('file_capacity',409,'Attachment capacity reached.');
            $storage=(string)Uuid::v4();
            $this->db->run('INSERT INTO form_file
                (id,organization_id,owner_id,source_id,target_id,instance_id,storage_id,filename,size_bytes,digest,media)
                VALUES (?,?,?,?,?,?,?,?,?,?,?)',[$id,$org,$caller->actor,$caller->source,$target,$instance,$storage,
                    $file->name,$file->size,$file->digest,$file->media]);
        } else {
            if ($row['organization_id']!==$org || $row['owner_id']!==$caller->actor || $row['source_id']!==$caller->source
                || $row['target_id']!==$target || $row['instance_id']!==$instance || !$row['fresh'] || $row['reference_id']
                || $row['digest']!==$file->digest || $row['size_bytes']!==$file->size || $row['filename']!==$file->name
                || $row['media']!==$file->media || $offset>$row['received']) throw Fault::hidden();
            if ($offset<$row['received']) return $row['received'];
            $storage=$row['storage_id'];
        }
        $end=$offset+strlen($chunk);
        $this->files->write($storage,$offset,$chunk,!$row);
        try {
            if ($end===$file->size) $file->verify($this->files->read($storage));
            $this->db->run('UPDATE form_file SET received=? WHERE id=?',[$end,$id]);
        } catch (\Throwable $error) {
            if (!$row) $this->files->delete($storage);
            throw $error;
        }
        return $end;
    }

    public static function claim(Database $db, Context $caller, string $target, string $instance,
        array $form, array $answers, string $reference): void
    {
        $ids=FormAttachment::references($form,$answers);
        if (!$ids) return;
        if (self::recipient($db,$caller,$target)!==$instance) throw Fault::hidden();
        foreach ($ids as $id) {
            if ($db->run("UPDATE form_file SET reference_id=?,source_id=?,expires_at=now()+interval '24 hours'
                WHERE id=? AND organization_id=? AND owner_id=? AND target_id=? AND instance_id=?
                AND received=size_bytes AND expires_at>now() AND reference_id IS NULL AND media<>?",
                [$reference,$caller->source,$id,$caller->organization,$caller->actor,$target,$instance,ChatDocument::MEDIA])->rowCount()!==1) throw Fault::hidden();
        }
    }

    /** Bind only completed opaque uploads from this exact sender in the message transaction. */
    public static function claimDocuments(Database $db, Context $caller, string $target, string $instance,
        array $documents, string $reference): void
    {
        if (self::recipient($db,$caller,$target,true)!==$instance) throw Fault::hidden();
        // Stable lock order without changing the order in the message.
        usort($documents,fn ($a,$b)=>strcmp($a->id,$b->id));
        foreach ($documents as $file) {
            if ($db->run("UPDATE form_file SET reference_id=?,expires_at=now()+interval '24 hours'
                WHERE id=? AND organization_id=? AND owner_id=? AND source_id=? AND target_id=? AND instance_id=?
                AND media=? AND filename=? AND size_bytes=? AND received=size_bytes
                AND expires_at>now() AND reference_id IS NULL",
                [$reference,$file->id,$caller->organization,$caller->actor,$caller->source,$target,$instance,
                    ChatDocument::MEDIA,$file->name,$file->size])->rowCount()!==1) throw Fault::hidden();
        }
    }

    public function get(Context $caller, string $id, bool $remove=false, ?string $answer=null): array
    {
        $r=$this->db->run('SELECT * FROM form_file WHERE id=? AND organization_id=? AND expires_at>now() FOR UPDATE',
            [$id,$caller->organization])->fetch(PDO::FETCH_ASSOC);
        if (!$r || ($answer !== null && ($caller->channel !== 'session' || $answer !== $r['reference_id']))) {
            throw Fault::hidden();
        }
        if ($caller->channel==='session') {
            if ($remove || !$r['reference_id'] || $caller->source!==$r['target_id']
                || ($r['media']===ChatDocument::MEDIA && $answer===null)
                || !in_array(Operation::Send,$caller->operations,true)
                || !$this->db->run("SELECT 1 FROM managed_credential k JOIN host_binding b ON b.context_id=k.issuer_id
                    WHERE k.context_id=? AND k.kind='session' AND b.revoked_at IS NULL AND b.target_id=? AND b.instance_id=?
                    FOR SHARE OF b",[$caller->id,$caller->source,$r['instance_id']])->fetchColumn()) throw Fault::hidden();
            $access = new CurrentAccess($this->db);
            $access->target($caller,$r['source_id']);
            // A file UUID in a text field is only a candidate. Recheck the accepted
            // answer and its sender on every read, including the resumed suffix.
            $message = $this->db->run(<<<'SQL'
                SELECT m.*, a.context_id, a.delegation_id, a.session_id
                FROM message m JOIN message_audit a ON a.message_id=m.id
                WHERE m.id=? AND m.organization_id=? AND m.source_id=? AND m.target_id=?
                    AND m.target_instance_id=? AND m.withdrawn_at IS NULL AND (jsonb_exists(m.content,'answers') OR EXISTS (
                        SELECT FROM jsonb_array_elements(m.content->'documents') AS f
                        WHERE (f->>'id')::uuid=?))
                FOR SHARE OF m
                SQL, [$r['reference_id'],$r['organization_id'],$r['source_id'],$r['target_id'],$r['instance_id'],$id])
                ->fetch(PDO::FETCH_ASSOC);
            if ($message) {
                CurrentAccess::checkSender($access,$message);
            } elseif ($answer !== null || $r['media']===ChatDocument::MEDIA || !$this->db->run('SELECT 1 FROM agent_task
                WHERE id=? AND organization_id=? AND contact_id=? AND instance_id=? FOR SHARE',
                [$r['reference_id'],$r['organization_id'],$r['target_id'],$r['instance_id']])->fetchColumn()) {
                throw Fault::hidden();
            }
        } elseif ($caller->actor!==$r['owner_id']
            || self::recipient($this->db,$caller,$r['target_id'],$r['media']===ChatDocument::MEDIA)!==$r['instance_id']) {
            throw Fault::hidden();
        }
        if ($remove) {
            if ($r['reference_id']) throw Fault::denied();
            $this->db->run('UPDATE form_file SET expires_at=now() WHERE id=?',[$id]);
            return [];
        }
        return $this->verified($r);
    }

    public function document(Context $caller, string $message, string $file): array
    {
        if ($caller->channel!=='assistant' || !in_array(Operation::Document,$caller->operations,true)) {
            throw Fault::denied();
        }
        $row = $this->db->run(<<<'SQL'
            SELECT m.*, a.context_id, a.delegation_id, a.session_id,
                f.storage_id, f.media, f.filename, f.size_bytes, f.digest, f.received
            FROM form_file f JOIN message m ON m.id=f.reference_id AND m.organization_id=f.organization_id
                AND m.source_id=f.source_id AND m.target_id=f.target_id AND m.target_instance_id=f.instance_id
            JOIN message_audit a ON a.message_id=m.id
            JOIN delivery d ON d.message_id=m.id AND d.state IN ('received','read')
            JOIN assistant_channel ch ON ch.contact_id=f.target_id AND ch.documents_allowed
            JOIN assistant_registration r ON r.client_id=ch.client_id AND r.phone_id=f.source_id
                AND r.owner_id=f.owner_id AND r.organization_id=f.organization_id
            JOIN contact_point p ON p.id=ch.contact_id AND p.instance_id=f.instance_id AND p.ended_at IS NULL
            WHERE ch.consent_id=? AND f.target_id=? AND f.organization_id=? AND f.owner_id=?
                AND m.id=? AND f.id=? AND f.media=? AND m.withdrawn_at IS NULL
                AND m.expires_at>clock_timestamp() AND f.expires_at>clock_timestamp()
                AND EXISTS (SELECT FROM jsonb_array_elements(m.content->'documents') doc
                    WHERE doc->>'id'=f.id::text AND doc->>'name'=f.filename AND doc->>'size'=f.size_bytes::text)
            FOR SHARE OF f,m,d,ch,r,p
            SQL,[$caller->delegation,$caller->source,$caller->organization,$caller->represented,
                $message,$file,ChatDocument::MEDIA])->fetch(PDO::FETCH_ASSOC);
        if (!$row) throw Fault::hidden();
        $access = new CurrentAccess($this->db);
        $access->target($caller,$row['source_id']);
        CurrentAccess::checkSender($access,$row);
        return $this->verified($row);
    }

    private function verified(array $r): array
    {
        if ($r['received']!==$r['size_bytes']) throw Fault::hidden();
        $bytes=$this->files->read($r['storage_id']);
        if (strlen($bytes)!==$r['size_bytes'] || hash('sha256',$bytes)!==$r['digest']) throw Fault::unavailable();
        return ['name'=>$r['filename'],'media'=>$r['media'],'bytes'=>$bytes,'digest'=>$r['digest']];
    }

    public function purge(): void
    {
        $this->db->transaction(function () {
            $this->db->run('DELETE FROM form_draft WHERE expires_at<=now()');
            if (!$this->files->enabled()) return;
            foreach ($this->db->run('SELECT id,storage_id FROM form_file WHERE expires_at<=now() LIMIT 50 FOR UPDATE SKIP LOCKED') as $row) {
                if ($this->files->delete($row['storage_id'])) $this->db->run('DELETE FROM form_file WHERE id=?',[$row['id']]);
            }
        });
    }
}
