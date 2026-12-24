<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Infrastructure\{Database,CurrentAccess,SessionWindow};
use Sowapps\SoHub\Protocol\{Fault,Operation};

require_once dirname(__DIR__).'/vendor/autoload.php';

// Local controller only. Continue the same two live contexts without minting
// a credential, moving a contact or increasing anyone's permissions.
function continueLease(Database $db, array $pin): int
{
    return $db->transaction(function () use ($db, $pin) {
        $db->run("SET LOCAL lock_timeout='2s'");
        $previous = strtotime($pin['deadline']);
        if (!$previous || $previous <= time() || $previous > time()+57600) throw Fault::denied();
        // An identical retry after a lost response returns the same deadline.
        $next = $previous + 28800;
        $matches = $db->run('WITH owned AS ('.SessionWindow::OWNED.') '.<<<'SQL'
            SELECT o.issuer,o.device_id,h.id AS host,s.id AS session,o.source_id,
                extract(epoch FROM h.expires_at)::bigint AS current_until
            FROM owned o JOIN host_binding b ON b.target_id=o.contact AND b.instance_id=o.instance_id
            JOIN access_context h ON h.id=b.context_id AND h.channel='host'
            JOIN managed_credential kh ON kh.context_id=h.id AND kh.kind='host' AND kh.audience='api'
                AND kh.issuer_id=o.issuer
            JOIN managed_credential ks ON ks.issuer_id=h.id AND ks.kind='session' AND ks.audience='mcp'
            JOIN access_context s ON s.id=ks.context_id AND s.channel='session' AND s.source_id=o.contact
            JOIN session_thread t ON t.contact_id=o.contact
            JOIN contact_point p ON p.id=o.contact AND p.ended_at IS NULL
            JOIN device d ON d.id=o.device_id AND d.revoked_at IS NULL
            WHERE o.closed IS NULL AND o.contact=? AND o.instance_id=? AND o.source_id=? AND t.thread_key=?
                AND kh.fingerprint=? AND ks.fingerprint=? AND s.expires_at=h.expires_at
                AND h.expires_at IN (to_timestamp(?),to_timestamp(?))
                AND s.revoked_at IS NULL AND h.revoked_at IS NULL AND b.revoked_at IS NULL
                AND s.organization_id=o.organization_id AND h.organization_id=o.organization_id
                AND NOT EXISTS (SELECT FROM host_binding other WHERE other.context_id=h.id
                    AND other.target_id<>o.contact AND other.revoked_at IS NULL)
            FOR UPDATE OF b,h,s,kh,ks,p,d
            SQL, [$pin['contact'],$pin['instance'],$pin['recipient'],$pin['resume_thread'],
                hash('sha256',$pin['host']), hash('sha256',$pin['session']),$previous,$next])->fetchAll(PDO::FETCH_ASSOC);
        if (count($matches)!==1) throw Fault::denied();
        $row = $matches[0];
        $access = new CurrentAccess($db);
        $viewer = $access->current(SessionWindow::viewer($db,$row['issuer'],$pin['contact']));
        $host = $access->current($row['host']);
        $session = $access->current($row['session']);
        if (!$viewer->administrator || $viewer->source !== $row['source_id']
            || !in_array(Operation::Enroll,$viewer->operations,true)
            || !in_array(Operation::Send,$viewer->operations,true)
            || !in_array(Operation::Register,$host->operations,true)
            || !in_array(Operation::Dispatch,$host->operations,true)
            || !in_array(Operation::Send,$session->operations,true)
            || !$db->run('SELECT 1 FROM allowed_device WHERE context_id=? AND device_id=? FOR SHARE',
                [$viewer->id,$row['device_id']])->fetchColumn()) throw Fault::denied();
        $access->target($viewer,$pin['contact']);
        $access->target($session,$pin['recipient']);
        if ($db->run('UPDATE access_context SET expires_at=to_timestamp(?) WHERE id IN (?,?)
            AND revoked_at IS NULL AND expires_at>clock_timestamp() AND to_timestamp(?)>clock_timestamp()',
            [$next,$row['host'],$row['session'],$previous])->rowCount()!==2) throw Fault::denied();
        if ((int)$row['current_until']===$previous) {
            $db->run('INSERT INTO management_receipt (context_id,request_id,operation,intent,result)
                VALUES (?,?,?,?,?)', [$row['host'],(string) Symfony\Component\Uid\Uuid::v7(),'session.continue',
                json_encode(['contact'=>$pin['contact'],'instance'=>$pin['instance'],'until'=>$previous],JSON_THROW_ON_ERROR),
                json_encode(['valid_until'=>$next],JSON_THROW_ON_ERROR)]);
        }
        return $next;
    });
}

if (realpath($_SERVER['SCRIPT_FILENAME'])===__FILE__) {
    if (PHP_SAPI!=='cli' || stream_isatty(STDIN) || stream_isatty(STDOUT) || !getenv('SOHUB_ENROLLMENT_DIR')) exit(1);
    try {
        $pin=json_decode(fgets(STDIN,2049),true,8,JSON_THROW_ON_ERROR);
        $db=new Database(new PDO(getenv('SOHUB_DSN'),getenv('PGUSER')?:null,getenv('PGPASSWORD')?:null));
        echo continueLease($db,$pin)."\n";
    } catch (Throwable) {
        fwrite(STDERR,"No verified lease extension.\n");
        exit(1);
    }
}
