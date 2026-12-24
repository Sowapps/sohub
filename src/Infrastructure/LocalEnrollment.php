<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Infrastructure;

use Sowapps\SoHub\Application\Context;
use Sowapps\SoHub\Application\Registry;
use Sowapps\SoHub\Protocol\Fault;
use Sowapps\SoHub\Protocol\Operation;
use Symfony\Component\Uid\Uuid;

// Development-only local recipient for the existing host enrollment operation.
// No socket path, command, credential or terminal selector is accepted from a browser.
final class LocalEnrollment
{
    private static function path(string $actor, string $organization): ?string
    {
        $dir = getenv('SOHUB_ENROLLMENT_DIR');
        if (!$dir || realpath($dir) !== $dir || !is_dir($dir) || (fileperms($dir) & 0777) !== 0700) {
            return null;
        }
        return $dir.'/'.substr(hash('sha256', $actor.'/'.$organization), 0, 32);
    }

    public static function wait(string $actor, string $organization, string $name, int $until, ?array $prior = null): string
    {
        $path = self::path($actor, $organization);
        if (PHP_SAPI !== 'cli' || !$path || !Uuid::isValid($actor) || !Uuid::isValid($organization)
            || $until <= time() + 60 || $until > time() + 86400 || trim($name) === '' || strlen($name) > 90) {
            throw Fault::invalid();
        }
        $file = fopen($path, 'c+');
        if (!$file || !flock($file, LOCK_EX | LOCK_NB)) {
            throw Fault::denied();
        }
        try {
            @unlink($path.'.sock');
            $server = stream_socket_server('unix://'.$path.'.sock');
            if (!$server) {
                throw Fault::denied();
            }
            $id = (string) Uuid::v4();
            ftruncate($file, 0);
            fwrite($file, json_encode(compact('id', 'name', 'until', 'prior'), JSON_THROW_ON_ERROR));
            fflush($file);
            fwrite(STDERR, "Waiting for device approval.\n");
            while ($until - time() > 60) {
                $read = [$server, STDIN];
                $write = $except = [];
                if (stream_select($read, $write, $except, 10) === false
                    || in_array(STDIN, $read, true)) {
                    break;
                }
                if (!$read) {
                    continue;
                }
                $peer = @stream_socket_accept($server, 1);
                if (!$peer) {
                    continue;
                }
                stream_set_timeout($peer, 5);
                $line = fgets($peer, 128);
                fclose($peer);
                if ($line && preg_match('/^'.preg_quote($id, '/').' (sh_[a-f0-9]{64})\n$/D', $line, $match)) {
                    return $match[1];
                }
            }
            throw Fault::denied();
        } finally {
            @unlink($path.'.sock');
            ftruncate($file, 0);
            fclose($file);
        }
    }

    public static function offer(Context $viewer): ?array
    {
        if (!$viewer->source || !$viewer->administrator || !in_array(Operation::Enroll, $viewer->operations, true)) {
            return null;
        }
        $path = self::path($viewer->actor, $viewer->organization);
        if (!$path || !($file = @fopen($path, 'r'))) {
            return null;
        }
        try {
            if (flock($file, LOCK_SH | LOCK_NB)) {
                return null;
            }
            $info = json_decode(stream_get_contents($file, 2048), true);
            if (isset($info['prior']) && $info['prior']['source_id'] !== $viewer->source) {
                return null;
            }
            return ($info['until'] ?? 0) > time() + 60 && Uuid::isValid($info['id'] ?? '') ? $info : null;
        } finally {
            fclose($file);
        }
    }

    public static function connection(Database $db, string $context, string $offer, ?string &$contact = null): ?string
    {
        $contact = null;
        if (!Uuid::isValid($offer)) return null;
        $row = $db->run('WITH owned AS ('.SessionWindow::OWNED.') '.<<<'SQL'
            SELECT count(o.contact) AS total, min(o.contact::text) AS contact
            FROM management_receipt r
            LEFT JOIN host_binding b ON b.context_id=(r.result->>'id')::uuid AND b.revoked_at IS NULL
            LEFT JOIN owned o ON o.contact=b.target_id AND o.issuer=r.context_id AND o.closed IS NULL
            WHERE r.context_id=? AND r.request_id=? AND r.operation=?
            GROUP BY r.request_id
            SQL, [$context,$offer,Operation::Enroll->value])->fetch(\PDO::FETCH_ASSOC);
        if (!$row) return null;
        if ((int)$row['total'] === 1) $contact = $row['contact'];
        return $row['total'] ? 'linked' : 'approved';
    }

    public static function approve(Registry $registry, Context $viewer, string $id): void
    {
        $info = self::offer($viewer);
        if (!$info || $info['id'] !== $id) {
            throw Fault::denied();
        }
        $path = self::path($viewer->actor, $viewer->organization);
        $peer = @stream_socket_client('unix://'.$path.'.sock', $errno, $error, 1);
        if (!$peer) {
            throw Fault::denied();
        }
        try {
            if (self::offer($viewer) !== $info) {
                throw Fault::denied();
            }
            $device = isset($info['prior'])
                ? ['device_id'=>$info['prior']['device_id'], 'resume_contact'=>$info['prior']['contact']]
                : ['create_device'=>true];
            $result = $registry->call($viewer->id, Operation::Enroll, (object) [
                'request_id' => $id,
                'expires_at' => gmdate('Y-m-d\TH:i:s\Z', time() + 60),
                'input' => (object) ($device + ['name' => $info['name'],
                    'valid_until' => gmdate('Y-m-d\TH:i:s\Z', $info['until'])]),
            ])->result;
            $line = $id.' '.($result['credential'] ?? throw Fault::denied())."\n";
            if (fwrite($peer, $line) !== strlen($line)) {
                throw Fault::denied();
            }
        } finally {
            fclose($peer);
        }
    }
}
