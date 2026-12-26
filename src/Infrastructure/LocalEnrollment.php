<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Infrastructure;

use Sowapps\SoHub\Application\Context;
use Sowapps\SoHub\Application\EnrollmentOffers;
use Sowapps\SoHub\Application\Registry;
use Sowapps\SoHub\Protocol\Fault;
use Sowapps\SoHub\Protocol\Operation;
use Symfony\Component\Uid\Uuid;

// Development-only local recipient for the existing host enrollment operation.
// No socket path, command, credential or terminal selector is accepted from a browser.
final class LocalEnrollment implements EnrollmentOffers
{
    public function __construct(private readonly Registry $registry) {}

    public function pendingOffers(Context $viewer): array
    {
        return self::offers($viewer);
    }

    public function acceptOffer(Context $viewer, string $id, ?string $sharing): void
    {
        self::approve($this->registry, $viewer, $id, $sharing);
    }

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
        $id = (string) Uuid::v4();
        $path .= '.'.$id;
        $socket = self::socket($path);
        $file = fopen($path, 'x+');
        if (!$file) throw Fault::denied();
        try {
            if (!flock($file, LOCK_EX | LOCK_NB)) throw Fault::denied();
            $server = stream_socket_server('unix://'.$socket);
            if (!$server) throw Fault::denied();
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
            @unlink($path);
            @unlink($socket);
            @unlink($path.'.claim');
            fclose($file);
        }
    }

    private static function socket(string $path): string
    {
        // Keep the socket short even in a disposable test directory.
        return dirname($path).'/'.substr(hash('sha256', basename($path)), 0, 32).'.sock';
    }

    private static function pending(Context $viewer, string $path): ?array
    {
        if (is_link($path) || !is_file($path) || !($file = @fopen($path, 'r'))) return null;
        try {
            // An unlocked file is an abandoned offer, even before its deadline.
            if (flock($file, LOCK_SH | LOCK_NB)) return null;
            $info = json_decode(stream_get_contents($file, 2048), true);
            if (!Uuid::isValid($info['id'] ?? '') || !str_ends_with($path, '.'.$info['id'])
                || ($info['until'] ?? 0) <= time() + 60 || !isset($info['name'])
                || (isset($info['prior']) && empty($info['prior']['optional']) && $info['prior']['source_id'] !== $viewer->source)) {
                return null;
            }
            if (isset($info['prior']) && $info['prior']['source_id'] !== $viewer->source) unset($info['prior']);
            return $info;
        } finally {
            fclose($file);
        }
    }

    /** The owner of a closed session wants it back. The host decides if its client still runs. Nothing is granted here. */
    public static function ask(Context $viewer, string $thread): void
    {
        $prefix = self::path($viewer->actor, $viewer->organization);
        if (!$prefix || !$viewer->source || !$viewer->administrator || !in_array(Operation::Enroll, $viewer->operations, true)
            || !preg_match('/^[0-9a-f]{64}$/D', $thread)) {
            throw Fault::denied();
        }
        $path = $prefix.'.reopen.'.$thread;
        if (is_link($path) || !touch($path) || !chmod($path, 0600)) {
            throw Fault::unavailable();
        }
    }

    /** @return list<string> conversations asked in the last ninety seconds, each given once */
    public static function asked(): array
    {
        $dir = getenv('SOHUB_ENROLLMENT_DIR');
        if (!$dir || realpath($dir) !== $dir || (fileperms($dir) & 0777) !== 0700) {
            return [];
        }
        $threads = [];
        foreach (new \FilesystemIterator($dir) as $file) {
            if (!preg_match('/^[0-9a-f]{32}\.reopen\.([0-9a-f]{64})$/D', $file->getFilename(), $match) || $file->isLink()) {
                continue;
            }
            $fresh = $file->getMTime() >= time() - 90;
            if (@unlink($file->getPathname()) && $fresh) {
                $threads[] = $match[1];
            }
        }
        return array_values(array_unique($threads));
    }

    public static function offers(Context $viewer): array
    {
        if (!$viewer->source || !$viewer->administrator || !in_array(Operation::Enroll, $viewer->operations, true)) {
            return [];
        }
        $prefix = self::path($viewer->actor, $viewer->organization);
        if (!$prefix) return [];
        $items = [];
        foreach (new \FilesystemIterator(dirname($prefix)) as $file) {
            if (!str_starts_with($file->getFilename(), basename($prefix).'.')
                || !Uuid::isValid(substr($file->getFilename(), 33))) continue;
            $path = $file->getPathname();
            if (!is_file($path.'.claim') && ($info = self::pending($viewer, $path))) $items[] = $info;
        }
        usort($items, static fn ($a,$b) => [$a['until'],$a['id']] <=> [$b['until'],$b['id']]);
        return $items;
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

    /** The choice comes from the card. A page without it keeps explicit sharing. */
    public static function approve(Registry $registry, Context $viewer, string $id, ?string $sharing = null): void
    {
        if ($sharing !== null && !in_array($sharing, ['default', 'continuous', 'demand', 'explicit'], true)) throw Fault::denied();
        if (!Uuid::isValid($id) || !$viewer->source || !$viewer->administrator
            || !in_array(Operation::Enroll, $viewer->operations, true)) throw Fault::denied();
        $prefix = self::path($viewer->actor, $viewer->organization) ?? throw Fault::denied();
        $path = $prefix.'.'.$id;
        $info = self::pending($viewer, $path);
        if (!$info || $info['id'] !== $id) throw Fault::denied();
        // Two tabs or devices can approve at once. Only one may issue a credential.
        $claim = @fopen($path.'.claim', 'x');
        if (!$claim) throw Fault::denied();
        fclose($claim);
        $issued = false;
        try {
            $peer = @stream_socket_client('unix://'.self::socket($path), $errno, $error, 1);
            if (!$peer || self::pending($viewer, $path) !== $info) throw Fault::denied();
            $device = isset($info['prior'])
                ? ['device_id'=>$info['prior']['device_id'], 'resume_contact'=>$info['prior']['contact']]
                : ['create_device'=>true];
            $result = $registry->call($viewer->id, Operation::Enroll, (object) [
                'request_id' => $id,
                'expires_at' => gmdate('Y-m-d\TH:i:s\Z', time() + 60),
                'input' => (object) ($device + ['name' => $info['name'],
                    'valid_until' => gmdate('Y-m-d\TH:i:s\Z', $info['until'])]),
            ])->result;
            $issued = true;
            if ($sharing !== null) {
                $registry->chooseSharing($viewer->id, $result['id'], $sharing, $info['prior']['contact'] ?? null);
            }
            $line = $id.' '.($result['credential'] ?? throw Fault::denied())."\n";
            if (fwrite($peer, $line) !== strlen($line)) {
                throw Fault::denied();
            }
        } finally {
            if (isset($peer) && is_resource($peer)) fclose($peer);
            if (!$issued) @unlink($path.'.claim');
        }
    }
}
