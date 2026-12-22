<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Infrastructure\Migrations;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require dirname(__DIR__).'/vendor/autoload.php';

$dsn = getenv('SOHUB_DSN');
if (!$dsn || !str_starts_with($dsn, 'pgsql:') || $argc !== 1) {
    fwrite(STDERR, "Set SOHUB_DSN to the installation's PostgreSQL database and run php scripts/migrate.php.\n");
    exit(2);
}
try {
    $db = new PDO($dsn, getenv('PGUSER') ?: null, getenv('PGPASSWORD') ?: null);
    $applied = (new Migrations($db))->apply();
    echo $applied ? 'Applied '.implode(', ', $applied)."\n" : "Database is current.\n";
} catch (PDOException $error) {
    fwrite(STDERR, "Database operation failed. Check the PostgreSQL log. SQLSTATE ".$error->getCode()."\n");
    exit(1);
} catch (RuntimeException $error) {
    fwrite(STDERR, $error->getMessage()."\n");
    exit(1);
}
