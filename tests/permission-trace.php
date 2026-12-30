<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Link\{AgentClient, LocalPermissionJournal, PermissionEvent, PermissionTrace};
use Symfony\Component\Uid\Uuid;

require_once dirname(__DIR__).'/vendor/autoload.php';

(function (): void {
    $assert = static function (bool $ok, string $test): void {
        if (!$ok) throw new LogicException($test);
    };
    $dir = sys_get_temp_dir().'/sohub-proof-'.bin2hex(random_bytes(10));
    mkdir($dir, 0700);
    $contact = (string) Uuid::v4();
    $instance = (string) Uuid::v4();
    $id = (string) Uuid::v4();
    $ticket = (string) Uuid::v4();
    $path = $dir.'/permission-'.$contact.'.jsonl';
    $rows = static fn () => array_map(static fn ($line) => json_decode($line, true, flags: JSON_THROW_ON_ERROR), file($path));
    try {
        $journal = new LocalPermissionJournal($dir, $contact, $instance, AgentClient::Codex);
        $trace = new PermissionTrace($id, $journal->record(...));
        $trace->note(PermissionEvent::Offered);
        $trace->claim(3, $ticket);
        $trace->note(PermissionEvent::SignalAttempt, 3);
        $trace->note(PermissionEvent::SignalAccepted, 3);
        $trace->note(PermissionEvent::Unconfirmed);
        $trace->note(PermissionEvent::ReportLost);
        $records = $rows();
        $assert(count($records) === 6 && (fileperms($path) & 0777) === 0600, 'Private occurrence history');
        $assert($records[0]['event'] === 'offered' && !isset($records[0]['choice']) && !isset($records[1]['key'])
            && $records[3]['event'] === 'tmux_accepted' && $records[3]['key'] === 3
            && $records[4]['event'] === 'unconfirmed' && $records[5]['event'] === 'report_lost'
            && $records[5]['elapsed_ms'] >= $records[0]['elapsed_ms']
            && abs(time() - $records[5]['unix_ms']/1000) < 10, 'A key is not a native acknowledgement');
        foreach ([$instance, $ticket, $contact] as $private) {
            $assert(!str_contains(file_get_contents($path), $private), 'No full ticket, contact or instance');
        }
        foreach (['secret body', '../file', 'line'.chr(10)] as $private) {
            try {
                $journal->record($private, PermissionEvent::Offered, null, null, null, 0);
                throw new LogicException('Untrusted occurrence accepted');
            } catch (RuntimeException) {}
        }
        $next = new LocalPermissionJournal($dir, $contact, (string) Uuid::v4(), AgentClient::Claude);
        $other = new PermissionTrace((string) Uuid::v4(), $next->record(...));
        for ($i=0; $i<130; ++$i) $other->note(PermissionEvent::Offered);
        for ($i=0; $i<20; ++$i) $other->note(PermissionEvent::PollLost);
        $entries = $rows();
        $assert(count($entries) === 128 && $entries[0]['client'] === 'claude'
            && $entries[0]['instance_hash'] !== $records[0]['instance_hash']
            && count(array_keys(array_column($entries, 'event'), 'poll_lost', true)) === 1,
            'Bounded history and collapsed outage');
        rename($path, $dir.'/protected');
        symlink($dir.'/protected', $path);
        $before = file_get_contents($dir.'/protected');
        try {
            $journal->record($id, PermissionEvent::Offered, null, null, null, 0);
            throw new LogicException('Journal followed a symlink');
        } catch (RuntimeException) {}
        $assert(is_link($path) && file_get_contents($dir.'/protected') === $before, 'Protected target');
        $assert(count(scandir($dir)) === 4, 'No temporary files left');
    } finally {
        foreach ([$path, $dir.'/protected'] as $file) if (is_link($file) || is_file($file)) unlink($file);
        rmdir($dir);
    }
    echo "Bounded permission evidence, timestamps, disclosure, identity and refusal passed.\n";
})();
