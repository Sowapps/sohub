<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Infrastructure\Realtime;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require dirname(__DIR__).'/vendor/autoload.php';

$dsn = getenv('SOHUB_DSN');
if (!$dsn || !str_starts_with($dsn, 'pgsql:') || $argc !== 1) {
    fwrite(STDERR, "Set SOHUB_DSN and run php scripts/realtime.php.\n");
    exit(2);
}
try {
    $live = Realtime::configured();
    if (!$live) {
        // Optional feature: stay quiet and let the supervisor idle or skip it.
        fwrite(STDERR, "Realtime is not configured.\n");
        exit(0);
    }
    $pdo = PDO::connect($dsn, getenv('PGUSER') ?: null, getenv('PGPASSWORD') ?: null);
    // Bounded run; recycle under the process supervisor.
    $live->listen($pdo, 3600);
} catch (Throwable $e) {
    fwrite(STDERR, "Realtime relay failed (".$e::class.").\n");
    exit(1);
}
