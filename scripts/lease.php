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
        checkContinuation($db,$row,$pin);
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

function checkContinuation(Database $db, array $row, array $pin): void
{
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
}

// An outage can span a scheduled continuation. The controller presents both
// keys and one private replacement pair over stdin. Never revive a retired
// point or make the expired pair usable again, even for an instant.
function restartLease(Database $db, array $pin, bool $resolve=false): int|string
{
    return $db->transaction(function () use ($db, $pin, $resolve) {
        $db->run("SET LOCAL lock_timeout='2s'");
        $previous = strtotime($pin['deadline']);
        $next = $pin['until'];
        if (!$previous || $previous>time()+60 || !is_int($next) || (!$resolve && $next<=time()+60)
            || $next>time()+86400 || $next<=$previous) throw Fault::denied();
        $keys = [$pin['host'],$pin['session'],$pin['new_host'],$pin['new_session']];
        foreach ($keys as $key) if (!preg_match('/^sh_[a-f0-9]{64}$/D',$key)) throw Fault::denied();
        if (count(array_unique($keys)) !== 4) throw Fault::denied();

        $rows = $db->run('WITH owned AS ('.SessionWindow::OWNED.') '.<<<'SQL'
            SELECT o.issuer,o.device_id,h.id AS host,s.id AS session,o.source_id,
                h.expires_at=to_timestamp(?) AS already
            FROM owned o JOIN host_binding b ON b.target_id=o.contact AND b.instance_id=o.instance_id
            JOIN access_context h ON h.id=b.context_id AND h.channel='host'
            JOIN managed_credential kh ON kh.context_id=h.id AND kh.kind='host' AND kh.audience='api' AND kh.issuer_id=o.issuer
            JOIN managed_credential ks ON ks.issuer_id=h.id AND ks.kind='session' AND ks.audience='mcp'
            JOIN access_context s ON s.id=ks.context_id AND s.channel='session' AND s.source_id=o.contact
            JOIN session_thread t ON t.contact_id=o.contact
            JOIN contact_point p ON p.id=o.contact AND p.ended_at IS NULL
            JOIN device d ON d.id=o.device_id AND d.revoked_at IS NULL
            WHERE o.contact=? AND o.instance_id=? AND o.source_id=? AND t.thread_key=?
                AND o.actor_id=? AND o.organization_id=? AND o.name=?
                AND (((h.expires_at=to_timestamp(?) OR
                    (h.expires_at=to_timestamp(?) AND EXISTS (SELECT FROM management_receipt r WHERE r.context_id=h.id
                        AND r.operation='session.continue' AND r.intent->>'contact'=o.contact::text
                        AND r.result->>'valid_until'=extract(epoch FROM h.expires_at)::bigint::text)))
                    AND kh.fingerprint=? AND ks.fingerprint=?)
                  OR (h.expires_at=to_timestamp(?) AND kh.fingerprint=? AND ks.fingerprint=?))
                AND s.expires_at=h.expires_at AND s.revoked_at IS NULL AND h.revoked_at IS NULL
                AND b.revoked_at IS NULL AND s.organization_id=o.organization_id AND h.organization_id=o.organization_id
                AND NOT EXISTS (SELECT FROM host_binding other WHERE other.context_id=h.id AND other.target_id<>o.contact
                    AND other.revoked_at IS NULL)
                AND NOT EXISTS (SELECT FROM session_thread other JOIN contact_point newer ON newer.id=other.contact_id
                    WHERE other.thread_key=t.thread_key AND other.contact_id>o.contact AND newer.organization_id=o.organization_id)
            FOR UPDATE OF b,h,s,kh,ks,p,d
            SQL, [$next,$pin['contact'],$pin['instance'],$pin['recipient'],$pin['resume_thread'],
                $pin['actor'],$pin['org'],$pin['label'],$previous,$previous+28800,hash('sha256',$keys[0]),hash('sha256',$keys[1]),
                $next,hash('sha256',$keys[2]),hash('sha256',$keys[3])])->fetchAll(PDO::FETCH_ASSOC);
        if (count($rows)!==1) throw Fault::denied();
        $row=$rows[0];
        if ($resolve) return $row['already'] ? 'new' : 'old';
        if (!$row['already']) {
            foreach (['host','session'] as $name) {
                if ($db->run('UPDATE managed_credential SET fingerprint=? WHERE context_id=?',
                    [hash('sha256',$pin['new_'.$name]),$row[$name]])->rowCount()!==1) throw Fault::denied();
            }
            if ($db->run('UPDATE access_context SET expires_at=to_timestamp(?) WHERE id IN (?,?) AND revoked_at IS NULL',
                [$next,$row['host'],$row['session']])->rowCount()!==2) throw Fault::denied();
        }
        checkContinuation($db,$row,$pin);
        if (!$row['already']) {
            $db->run('INSERT INTO management_receipt (context_id,request_id,operation,intent,result) VALUES (?,?,?,?,?)',
                [$row['host'],(string) Symfony\Component\Uid\Uuid::v7(),'session.restart',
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
        echo match ($argv[1]??'extend') {
            'extend' => continueLease($db,$pin),
            'restart' => restartLease($db,$pin),
            'resolve' => restartLease($db,$pin,true),
            default => throw Fault::denied(),
        }."\n";
    } catch (Throwable) {
        fwrite(STDERR,"No verified lease extension.\n");
        exit(1);
    }
}
