<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Infrastructure\Realtime;
use Symfony\Component\Uid\Uuid;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require dirname(__DIR__).'/vendor/autoload.php';

// Private Forge adapter. No payload, identifier or credential crosses back
// through this pipe. Every input still requires a normal authenticated poll.
try {
    $dsn = getenv('SOHUB_DSN');
    $pair = json_decode((string) fgets(STDIN, 128), true, 3, JSON_THROW_ON_ERROR);
    if (!$dsn || !str_starts_with($dsn, 'pgsql:') || $argc !== 1 || !is_array($pair)
        || count($pair) !== 2 || !Uuid::isValid($pair[0]) || !Uuid::isValid($pair[1])) exit(2);
    $pdo = PDO::connect($dsn, getenv('PGUSER') ?: null, getenv('PGPASSWORD') ?: null);
    $pdo->exec("SET application_name = 'sohub-delivery-wake'");
    $pdo->exec('LISTEN '.Realtime::CHANNEL);
    if (!stream_set_blocking(STDIN, false)) exit(2);
    // Cover any message committed between the last poll and LISTEN.
    if (fwrite(STDOUT, '!') !== 1) exit(1);
    $probe = time() + 30;
    // EOF on the supervisor's pipe retires this listener, even while idle.
    while (fread(STDIN, 1) === '' && !feof(STDIN)) {
        $change = $pdo->getNotify(PDO::FETCH_ASSOC, 1000);
        if (time() >= $probe) {
            $pdo->query('SELECT 1');
            $probe = time() + 30;
        }
        if (!$change) continue;
        $data = json_decode($change['payload'], true, 3);
        if (($data['o'] ?? null) === $pair[0] && ($data['p'] ?? null) === $pair[1]) {
            if (fwrite(STDOUT, '!') !== 1) break;
        }
    }
} catch (Throwable) {
    exit(1);
}
