<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Infrastructure;

use PDO;
use RuntimeException;

final readonly class Migrations
{
    public function __construct(private PDO $pdo) {}

    /** Apply a complete, ordered release. Never call this during a request. */
    public function apply(): array
    {
        $this->pdo->beginTransaction();
        try {
            $this->pdo->exec("SET LOCAL lock_timeout = '10s'");
            $this->pdo->exec("SELECT pg_advisory_xact_lock(hashtextextended('sohub:migrate:' || current_schema(), 0))");
            $this->pdo->exec(<<<'SQL'
                CREATE TABLE IF NOT EXISTS sohub_migration (
                    version integer PRIMARY KEY,
                    name text NOT NULL,
                    checksum text NOT NULL,
                    applied_at timestamptz NOT NULL DEFAULT clock_timestamp()
                )
                SQL);
            $record = $this->pdo->prepare('INSERT INTO sohub_migration (version, name, checksum) VALUES (?, ?, ?)');
            $applied = [];
            foreach ($this->pending() as [$version, $name, $checksum, $sql]) {
                $this->pdo->exec($sql);
                $record->execute([$version, $name, $checksum]);
                $applied[] = $name;
            }
            $this->pdo->commit();
            return $applied;
        } catch (\Throwable $error) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $error;
        }
    }

    public function current(): bool
    {
        return !$this->pending();
    }

    private function pending(): array
    {
        $scripts = glob(__DIR__.'/../../database/*.sql');
        if (!$scripts) {
            throw new RuntimeException('No migrations found.');
        }
        sort($scripts, SORT_STRING);
        $installed = $this->pdo->query('SELECT version, name, checksum FROM sohub_migration ORDER BY version')
            ->fetchAll(PDO::FETCH_ASSOC);
        if (count($installed) > count($scripts)) {
            throw new RuntimeException('This database is newer than the release.');
        }
        $pending = [];
        foreach ($scripts as $index => $path) {
            $name = basename($path);
            $version = $index + 1;
            if (!preg_match('/^([0-9]{3})_[a-z0-9_]+\.sql$/D', $name, $parts) || (int) $parts[1] !== $version) {
                throw new RuntimeException('Migrations must be consecutively numbered.');
            }
            $sql = file_get_contents($path);
            if ($sql === false || trim($sql) === '') {
                throw new RuntimeException('Cannot read migration '.$name);
            }
            $checksum = hash('sha256', $sql);
            if (isset($installed[$index])) {
                if ($installed[$index] !== compact('version', 'name', 'checksum')) {
                    throw new RuntimeException('Installed migration differs from '.$name);
                }
                continue;
            }
            $pending[] = [$version, $name, $checksum, $sql];
        }
        return $pending;
    }
}
