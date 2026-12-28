<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Infrastructure;

use PDO;
use Sowapps\SoHub\Application\{LocalPairing, Registry, WorkstationLeases};
use Sowapps\SoHub\Protocol\{Fault, Operation};
use Symfony\Component\Uid\Uuid;

final readonly class WorkstationGrant implements WorkstationLeases
{
    public function __construct(private Database $db, private string $source) {}

    /** Local deployment action only. The three random credentials never leave the workstation at enrollment. */
    public function provision(Registry $registry, string $owner, string $label, array $prints): void
    {
        if (PHP_SAPI !== 'cli' || !$this->source || count($prints)!==3 || count(array_unique($prints))!==3) {
            throw Fault::denied();
        }
        foreach (['host','session','lease'] as $name) {
            if (!preg_match('/^[0-9a-f]{64}$/D', $prints[$name] ?? '')) throw Fault::invalid();
        }
        foreach ($prints as $print) {
            if ($this->db->run('SELECT 1 FROM managed_credential WHERE fingerprint=? UNION ALL
                SELECT 1 FROM workstation_lease WHERE fingerprint=?',[$print,$print])->fetchColumn()) throw Fault::denied();
        }
        $viewer = $registry->view($owner);
        $until = time()+86400;
        $host = (new LocalPairing($registry,$this->source))->enroll($owner,$viewer->actor,$viewer->organization,$label,$until,null);
        $hostId = $this->db->run("SELECT context_id FROM managed_credential WHERE fingerprint=? AND kind='host' AND issuer_id=?",
            [hash('sha256',$host),$owner])->fetchColumn() ?: throw Fault::denied();
        $instance = (string) Uuid::v4();
        $entry = $registry->call($hostId,Operation::Register,(object)[
            'request_id'=>(string) Uuid::v4(), 'expires_at'=>gmdate('Y-m-d\TH:i:s\Z',time()+60),
            'input'=>(object)['instance'=>$instance,'name'=>$label,'valid_until'=>gmdate('Y-m-d\TH:i:s\Z',$until),
                'thread_key'=>hash('sha256','workstation/'.$prints['lease']), 'sharing'=>true,'outbound'=>true],
        ])->result;
        if ($entry['recipient_id'] !== $this->source) throw Fault::denied();
        $this->db->transaction(function () use ($entry,$instance,$hostId,$host,$prints) {
            // Bind the new, unpublished pair once. Never replace keys on a previously enrolled workstation.
            foreach (['host'=>[$hostId,$host], 'session'=>[$entry['id'],$entry['credential']]] as $kind=>[$id,$initial]) {
                if ($this->db->run('UPDATE managed_credential SET fingerprint=? WHERE context_id=? AND kind=? AND fingerprint=?',
                    [$prints[$kind],$id,$kind,hash('sha256',$initial)])->rowCount()!==1) throw Fault::denied();
            }
            $this->db->run("DELETE FROM allowed_operation WHERE context_id=? AND operation NOT IN (?,?,?,?)",
                [$hostId,Operation::Poll->operation(),Operation::Dispatch->operation(),Operation::Acknowledge->operation(),Operation::Activity->operation()]);
            $this->db->run('INSERT INTO workstation_lease VALUES (?,?,?,?,?,?)',
                [$prints['lease'],$hostId,$entry['id'],$entry['contact_point_id'],$instance,$this->source]);
        });
    }

    public function refresh(string $fingerprint, bool $images = false): array
    {
        if (!$this->source) throw Fault::denied();
        return $this->db->transaction(function () use ($fingerprint, $images) {
            $row = $this->db->run('WITH owned AS ('.SessionWindow::OWNED.') '.<<<'SQL'
                SELECT w.*, o.issuer, o.device_id, extract(epoch FROM h.expires_at)::bigint AS deadline
                FROM workstation_lease w
                JOIN owned o ON o.contact=w.contact_id AND o.instance_id=w.instance_id AND o.source_id=w.recipient_id
                JOIN host_binding b ON b.context_id=w.host_id AND b.target_id=w.contact_id AND b.instance_id=w.instance_id
                JOIN access_context h ON h.id=w.host_id AND h.channel='host'
                JOIN access_context s ON s.id=w.session_id AND s.channel='session' AND s.source_id=w.contact_id
                JOIN managed_credential k ON k.context_id=s.id AND k.issuer_id=h.id AND k.kind='session'
                JOIN contact_point p ON p.id=w.contact_id AND p.ended_at IS NULL
                JOIN device d ON d.id=o.device_id AND d.revoked_at IS NULL
                WHERE w.fingerprint=? AND w.recipient_id=? AND h.expires_at=s.expires_at
                  AND b.revoked_at IS NULL AND h.revoked_at IS NULL AND s.revoked_at IS NULL
                  AND NOT EXISTS (SELECT FROM host_binding other WHERE other.context_id=h.id AND other.target_id<>p.id)
                FOR UPDATE OF w,b,h,s,p,d
                SQL, [$fingerprint,$this->source])->fetch(PDO::FETCH_ASSOC) ?: throw Fault::denied();
            $access = new CurrentAccess($this->db);
            $viewer = $access->current(SessionWindow::viewer($this->db,$row['issuer'],$row['contact_id']));
            if (!$viewer->administrator || $viewer->source !== $row['recipient_id']
                || !in_array(Operation::Enroll,$viewer->operations,true) || !in_array(Operation::Send,$viewer->operations,true)
                || !$this->db->run('SELECT 1 FROM allowed_device WHERE context_id=? AND device_id=? FOR SHARE',
                    [$viewer->id,$row['device_id']])->fetchColumn()) throw Fault::denied();
            $deadline=(int)$row['deadline'];
            if ($deadline <= time()+28800) {
                $deadline=time()+86400;
                if ($this->db->run('UPDATE access_context SET expires_at=to_timestamp(?) WHERE id IN (?,?) AND revoked_at IS NULL',
                    [$deadline,$row['host_id'],$row['session_id']])->rowCount()!==2) throw Fault::denied();
                $this->db->run('INSERT INTO management_receipt (context_id,request_id,operation,intent,result) VALUES (?,?,?,?,?)',
                    [$row['host_id'],(string) Uuid::v7(),'workstation.continue',
                    json_encode(['contact'=>$row['contact_id']]),json_encode(['valid_until'=>$deadline])]);
            }
            $host=$access->current($row['host_id']);
            $session=$access->current($row['session_id']);
            if (!in_array(Operation::Dispatch,$host->operations,true) || !in_array(Operation::Send,$session->operations,true)) {
                throw Fault::denied();
            }
            $target = $access->target($viewer,$row['contact_id']);
            $access->target($session,$row['recipient_id']);
            if ($images !== in_array('image.receive.v1', $target['capabilities'], true)) {
                $this->db->run($images
                    ? "UPDATE contact_point SET revision=revision+1, capabilities=capabilities || '[\"image.receive.v1\"]'::jsonb WHERE id=?"
                    : "UPDATE contact_point SET revision=revision+1, capabilities=capabilities - 'image.receive.v1' WHERE id=?",
                    [$row['contact_id']]);
            }
            return ['contact'=>$row['contact_id'],'instance'=>$row['instance_id'],'recipient'=>$row['recipient_id'],'until'=>$deadline];
        });
    }
}
