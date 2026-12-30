<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Infrastructure\Backup;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require dirname(__DIR__).'/vendor/autoload.php';

umask(0077);

function databaseName(): string
{
    $name = getenv('PGDATABASE');
    if (!$name || !preg_match('/^[a-zA-Z_][a-zA-Z0-9_-]{0,62}$/D', $name)) {
        throw new RuntimeException('Set PGDATABASE to a database name.');
    }
    return $name;
}

function readBackupKey(): string
{
    $file = getenv('SOHUB_BACKUP_KEY_FILE');
    if (!$file || !str_starts_with($file, '/') || !is_file($file) || (fileperms($file) & 0077) !== 0) {
        throw new RuntimeException('Set SOHUB_BACKUP_KEY_FILE to a private key file.');
    }
    $key = file_get_contents($file, length: SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_KEYBYTES + 1);
    if ($key === false || strlen($key) !== SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_KEYBYTES) {
        throw new RuntimeException('Expected a 32-byte binary backup key.');
    }
    return $key;
}

function createArchive(string $path, #[SensitiveParameter] string $key): void
{
    $database = databaseName();
    $temporary = $path.'.'.bin2hex(random_bytes(12)).'.part';
    $file = @fopen($temporary, 'xb');
    if (!$file) {
        throw new RuntimeException('Cannot create backup. Use a new file.');
    }
    try {
        $process = proc_open(['pg_dump', '--format=custom', '--no-owner', '--no-privileges', '--no-password',
            '--exclude-table-data=public.recovery_state', '--exclude-table-data=public.terminal_image',
            '--exclude-table-data=public.saved_capture',
            '--exclude-table-data=public.terminal_permission',
            '--exclude-table-data=public.terminal_cancel', '--exclude-table-data=public.terminal_draft', $database],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => STDERR], $pipes);
        if (!is_resource($process)) {
            throw new RuntimeException('Cannot start pg_dump.');
        }
        try {
            Backup::seal($pipes[1], $file, $key);
        } finally {
            fclose($pipes[1]);
            $status = proc_close($process);
        }
        if ($status !== 0 || !fsync($file)) {
            throw new RuntimeException('Backup did not complete.');
        }
        if (!@link($temporary, $path)) {
            throw new RuntimeException('Cannot publish backup. Use a new file.');
        }
        $directory = fopen(dirname($path), 'r');
        if (!$directory || !fsync($directory)) {
            throw new RuntimeException('Cannot persist backup directory.');
        }
        fclose($directory);
    } finally {
        fclose($file);
        unlink($temporary);
    }
}

function restoreArchive($source, #[SensitiveParameter] string $key): void
{
    $database = databaseName();
    $host = getenv('PGHOST');
    $port = getenv('PGPORT') ?: '5432';
    if (!$host || !preg_match('~^/[a-zA-Z0-9_./-]+$~D', $host) || !ctype_digit($port)
        || getenv('PGSERVICE') || getenv('PGHOSTADDR') || in_array($database, ['template0', 'template1', 'postgres'], true)) {
        throw new RuntimeException('Restore requires an isolated local PostgreSQL socket and a new database.');
    }
    $db = new PDO("pgsql:host=$host;port=$port;dbname=$database", getenv('PGUSER') ?: null, getenv('PGPASSWORD') ?: null);
    if ($db->query(<<<'SQL'
        SELECT EXISTS (
            SELECT 1 FROM pg_namespace WHERE nspname NOT IN ('information_schema', 'public') AND nspname !~ '^pg_'
            UNION ALL SELECT 1 FROM pg_class WHERE relnamespace = 'public'::regnamespace
            UNION ALL SELECT 1 FROM pg_proc WHERE pronamespace = 'public'::regnamespace
            UNION ALL SELECT 1 FROM pg_type WHERE typnamespace = 'public'::regnamespace
        )
        SQL)->fetchColumn()) {
        throw new RuntimeException('Restore target is not empty.');
    }
    $process = proc_open(['pg_restore', '--no-password', '--no-owner', '--no-privileges', '--single-transaction',
        '--exit-on-error', '--host', $host, '--port', $port, '--dbname', $database],
        [0 => ['pipe', 'r'], 1 => STDOUT, 2 => STDERR], $pipes);
    if (!is_resource($process)) {
        throw new RuntimeException('Cannot start pg_restore.');
    }
    try {
        Backup::open($source, $key, $pipes[0]);
    } catch (Throwable $e) {
        proc_terminate($process);
        throw $e;
    } finally {
        fclose($pipes[0]);
        $status = proc_close($process);
    }
    if ($status !== 0) {
        throw new RuntimeException('Database restore failed.');
    }
}

try {
    if ($argc !== 3 || !in_array($argv[1], ['create', 'verify', 'restore'], true) || !str_starts_with($argv[2], '/')) {
        throw new RuntimeException('Usage: php scripts/backup.php create|verify|restore /absolute/path');
    }
    $key = readBackupKey();
    if ($argv[1] === 'create') {
        createArchive($argv[2], $key);
    } else {
        $source = fopen($argv[2], 'rb');
        if (!$source || !flock($source, LOCK_SH)) {
            throw new RuntimeException('Cannot lock backup for reading.');
        }
        // Authenticate the complete stream before opening the destination.
        Backup::open($source, $key);
        if ($argv[1] === 'restore') {
            restoreArchive($source, $key);
        }
        fclose($source);
    }
    echo "Completed ".$argv[1].".\n";
} catch (Throwable $error) {
    fwrite(STDERR, get_class($error) === RuntimeException::class ? $error->getMessage()."\n" : "Backup operation failed.\n");
    exit(1);
}
