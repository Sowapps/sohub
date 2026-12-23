<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Infrastructure;

use PDO;
use RuntimeException;
use Symfony\Component\Uid\Uuid;

final readonly class Recovery
{
    public function __construct(private PDO $pdo) {}

    public function requireReady(): void
    {
        if (!$this->pdo->query('SELECT NOT pg_is_in_recovery() AND checkpoint_id IS NULL FROM recovery_state')
            ->fetchColumn()) {
            throw new RuntimeException('Recovery evidence required.');
        }
    }

    // Only on a quiesced dedicated cluster with an independent WAL archive.
    // The operator retains the latest trusted identifier outside the backup.
    public function mark(): string
    {
        $this->requireReady();
        if ($this->pdo->query('SHOW archive_mode')->fetchColumn() !== 'on'
            || !(new Migrations($this->pdo))->current()) {
            throw new RuntimeException('Archiving and a current schema are required.');
        }
        $id = (string) Uuid::v4();
        $close = $this->pdo->prepare('UPDATE recovery_state SET checkpoint_id = ? WHERE checkpoint_id IS NULL');
        $close->execute([$id]);
        if ($close->rowCount() !== 1) {
            throw new RuntimeException('Concurrent checkpoint.');
        }
        try {
            $this->pdo->prepare('SELECT pg_create_restore_point(?)')->execute(['sohub-'.$id]);
            $this->pdo->query('SELECT pg_switch_wal()');
        } finally {
            // This later commit is absent at the named recovery point.
            $this->release($id);
        }
        return $id;
    }

    public function resume(string $id): void
    {
        if (!Uuid::isValid($id) || !(new Migrations($this->pdo))->current()) {
            throw new RuntimeException('Invalid checkpoint or schema.');
        }
        $check = $this->pdo->prepare(<<<'SQL'
            SELECT pg_is_in_recovery()
                AND pg_get_wal_replay_pause_state() = 'paused'
                AND current_setting('recovery_target_name') = ?
                AND current_setting('recovery_target_action') = 'pause'
                AND current_setting('listen_addresses') = ''
                AND current_setting('primary_conninfo') = ''
                AND inet_server_addr() IS NULL
                AND checkpoint_id = ?
            FROM recovery_state
            SQL);
        $check->execute(['sohub-'.$id, $id]);
        if (!$check->fetchColumn()) {
            throw new RuntimeException('Recovery has not reached the authorized checkpoint.');
        }
        $this->pdo->query('SELECT pg_wal_replay_resume()');
        $deadline = hrtime(true) + 10_000_000_000;
        while ($this->pdo->query('SELECT pg_is_in_recovery()')->fetchColumn()) {
            if (hrtime(true) >= $deadline) {
                throw new RuntimeException('Promotion not confirmed.');
            }
            usleep(100000);
        }
        $this->release($id);
    }

    private function release(string $id): void
    {
        $open = $this->pdo->prepare('UPDATE recovery_state SET checkpoint_id = NULL WHERE checkpoint_id = ?');
        $open->execute([$id]);
        if ($open->rowCount() !== 1) {
            throw new RuntimeException('Cannot release this checkpoint.');
        }
    }
}
