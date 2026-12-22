<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Infrastructure\Health;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require dirname(__DIR__).'/vendor/autoload.php';

$dsn = getenv('SOHUB_DSN');
if (!$dsn || !str_starts_with($dsn, 'pgsql:') || $argc !== 1) {
    fwrite(STDERR, "Set SOHUB_DSN and run php scripts/health.php.\n");
    exit(2);
}
try {
    $db = new PDO($dsn, getenv('PGUSER') ?: null, getenv('PGPASSWORD') ?: null);
    $report = (new Health($db))->inspect();
    echo json_encode($report, JSON_THROW_ON_ERROR)."\n";
    exit($report['queue'] === 'consistent' ? 0 : 1);
} catch (Throwable) {
    echo "{\"schema\":\"unavailable\"}\n";
    exit(1);
}
