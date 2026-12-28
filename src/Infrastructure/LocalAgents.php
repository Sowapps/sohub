<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Infrastructure;

use Sowapps\SoHub\Application\{Access, AgentDirectory, Context, FolderAgents};
use Sowapps\SoHub\Protocol\Fault;

// A short-lived inventory next to the development enrollment offers. Only the guard supplies declarations.
final readonly class LocalAgents implements AgentDirectory
{
    public function __construct(private Database $db) {}

    public function snapshot(Context $viewer): array
    {
        $owner = FolderAgents::owner($viewer);
        [$rows, $until] = $this->locked();
        $out = [];
        foreach ($rows as $row) {
            if ($row['owner'] !== $owner) continue;
            $item = array_intersect_key($row, array_flip(['id', 'label', 'project', 'server', 'state']));
            if ($until <= time()) {
                $item['state'] = 'unavailable';
            } elseif (isset($row['request']) || isset($row['claimed'])) {
                $item['state'] = 'pending';
            } elseif (!isset($row['mode']) && $row['state'] === 'running' && isset($row['thread'])) {
                $contact = $this->contact($viewer, $row);
                if ($contact) $item['contact'] = $contact;
            }
            if (isset($row['mode'])) {
                $item['actions'] = FolderAgents::actions($viewer, $item + $row);
                if ($item['actions'] === ['join'] && !$this->contact($viewer, $row)) $item['actions'] = [];
            }
            $out[] = $item;
        }
        // Keep only this owner's labels during a guard outage. Never reuse a previous contact or action.
        $remaining = $out ? max(0, $until - time()) : 0;
        if (!$remaining) {
            foreach ($out as &$item) {
                $item['state'] = 'unavailable';
                if (isset($item['actions'])) $item['actions'] = [];
                unset($item['contact']);
            }
        }
        return ['fresh' => !$out || $remaining > 0, 'expires_in' => $remaining, 'items' => $out];
    }

    private function contact(Context $viewer, array $row): ?string
    {
        $contacts = $this->db->run('WITH owned AS ('.SessionWindow::OWNED.') '.<<<'SQL'
            SELECT o.contact FROM owned o
            JOIN allowed_contact g ON g.contact_id=o.contact AND g.context_id=?
            JOIN allowed_device d ON d.device_id=o.device_id AND d.context_id=g.context_id
            JOIN session_thread t ON t.contact_id=o.contact AND t.thread_key=?
            JOIN session_activity a ON a.contact_id=o.contact AND a.instance_id=o.instance_id
            WHERE o.actor_id=? AND o.source_id=? AND o.organization_id=? AND o.closed IS NULL
              AND a.server_name=? AND a.project=? AND a.observed_at >= statement_timestamp() - interval '15 seconds'
              AND o.instance_id = coalesce(?::uuid, o.instance_id)
              AND NOT EXISTS (SELECT 1 FROM unavailable_session u WHERE u.contact_id=o.contact)
            SQL, [$viewer->id, $row['thread'], $viewer->actor, $viewer->source, $viewer->organization,
                $row['server'], $row['project'], $row['run'] ?? null])->fetchAll(\PDO::FETCH_COLUMN);
        return count($contacts) === 1 && SessionWindow::bound($this->db, $viewer->actor,
            $viewer->organization, $contacts[0], $row['thread']) ? $contacts[0] : null;
    }

    public function request(Context $viewer, string $observation, ?string $action = null): ?string
    {
        $owner = FolderAgents::owner($viewer);
        return $this->locked(function (array &$rows) use ($viewer, $observation, $owner, $action): ?string {
            foreach ($rows as &$row) {
                if ($row['owner'] !== $owner || $row['id'] !== $observation) continue;
                if (!in_array($action, FolderAgents::actions($viewer, $row), true)) throw Fault::unavailable();
                if ($action === 'join') return $this->contact($viewer, $row) ?? throw Fault::unavailable();
                if (!isset($row['claimed'])) $row['request'] ??= [$viewer->id, time() + 60, $action];
                return null;
            }
            throw Fault::hidden();
        }, readOnly: $action === 'join');
    }

    /** Replace the snapshot and consume at most one matching intent before returning its private key to the guard. */
    public function exchange(array $inventory, Access $access): ?string
    {
        if (PHP_SAPI !== 'cli' || count($inventory) > 32) throw Fault::invalid();
        foreach ($inventory as $key => $row) {
            if (!is_string($key) || !preg_match('/^[0-9a-f]{64}$/D', $key) || !is_array($row)
                || count(array_filter($row, 'is_string')) !== count($row)
                || array_diff(array_keys($row), ['owner','server','project','label','state','thread','mode','run'])
                || !in_array($row['state'] ?? '', ['running','stopped','unavailable','failed'], true)
                || !preg_match('/^[0-9a-f]{64}$/D', $row['owner'] ?? '')
                || (isset($row['thread']) && !preg_match('/^[0-9a-f]{64}$/D', $row['thread']))
                || (array_key_exists('mode', $row) && !in_array($row['mode'], ['foreground','background'], true))
                || (array_key_exists('run', $row) && (!isset($row['mode'])
                    || !preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/D', $row['run'] ?? '')))
                || (isset($row['mode']) && $row['state'] === 'running' && !isset($row['run']))
                || (($row['mode'] ?? null) === 'foreground' && $row['state'] === 'running' && !isset($row['thread']))
                || (($row['mode'] ?? null) === 'background' && isset($row['thread']))) {
                throw Fault::invalid();
            }
            foreach (['label','server','project'] as $name) {
                $value = $row[$name] ?? '';
                if (!is_string($value) || trim($value) === '' || strlen($value) > 90 || preg_match('~[\p{C}/\\\\]~u', $value)) {
                    throw Fault::invalid();
                }
            }
        }
        return $this->locked(static function (array &$rows) use ($inventory, $access): ?string {
            $chosen = null;
            foreach ($inventory as $key => &$next) {
                $old = $rows[$key] ?? [];
                // A stale request cannot start an agent after a stop, replacement or loss of identity.
                $previous = array_diff_key($old, array_flip(['id','request','claimed']));
                ksort($previous);
                ksort($next);
                $same = !isset($old['claimed']) && $previous === $next;
                $next['id'] = $same ? $old['id'] : bin2hex(random_bytes(16));
                if (!$same || ($old['request'][1] ?? 0) <= time()) continue;
                if ($chosen !== null) {
                    $next['request'] = $old['request'];
                    continue;
                }
                try {
                    $viewer = $access->current($old['request'][0]);
                    $action = $old['request'][2] ?? null;
                    if (FolderAgents::owner($viewer) !== $next['owner'] || $action === 'join'
                        || !in_array($action, FolderAgents::actions($viewer, $next), true)) continue;
                } catch (Fault) {
                    continue;
                }
                $chosen = $action === null ? $key : $key.' '.$action.(isset($next['run']) ? ' '.$next['run'] : '');
                $next['claimed'] = true;
            }
            $rows = $inventory;
            return $chosen;
        }, heartbeat: true);
    }

    private function locked(?callable $work = null, bool $heartbeat = false, bool $readOnly = false): mixed
    {
        $write = $work !== null && !$readOnly;
        $dir = getenv('SOHUB_ENROLLMENT_DIR');
        if (!$dir || realpath($dir) !== $dir || !is_dir($dir) || (fileperms($dir) & 0777) !== 0700) {
            if ($work === null) return [[], 0];
            throw Fault::unavailable();
        }
        $path = $dir.'/agent-directory.json';
        if (!$write && !is_file($path)) {
            if ($work !== null) throw Fault::hidden();
            return [[], 0];
        }
        if (is_link($path) || !($file = @fopen($path, $write ? 'c+' : 'r'))) throw Fault::unavailable();
        try {
            if (!flock($file, $write ? LOCK_EX : LOCK_SH)) throw Fault::unavailable();
            $raw = json_decode(stream_get_contents($file, 65536), true);
            if (!$write) {
                if (!is_array($raw['items'] ?? null) || !is_int($raw['until'] ?? null)) throw Fault::unavailable();
                if ($work === null) return [$raw['items'], $raw['until']];
                if ($raw['until'] <= time()) throw Fault::hidden();
                $result = $work($raw['items']);
                if ($raw['until'] <= time()) throw Fault::unavailable();
                return $result;
            }
            // An expired request or button cannot be revived by the next heartbeat.
            $rows = ($raw['until'] ?? 0) > time() ? $raw['items'] : [];
            $result = $work($rows);
            // A phone write must never extend the guard's lease.
            $until = $heartbeat ? time() + 60 : $raw['until'];
            $content = json_encode(['until' => $until, 'items' => $rows], JSON_THROW_ON_ERROR);
            if (!chmod($path, 0600) || !rewind($file) || !ftruncate($file, 0)
                || fwrite($file, $content) !== strlen($content) || !fflush($file)) throw Fault::unavailable();
            return $result;
        } finally {
            fclose($file);
        }
    }
}
