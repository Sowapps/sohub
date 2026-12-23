<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Infrastructure\Recovery;

if (PHP_SAPI !== 'cli') {
    exit(1);
}
require dirname(__DIR__).'/vendor/autoload.php';

try {
    $host = getenv('PGHOST');
    $name = getenv('PGDATABASE');
    if (!preg_match('~^/[a-zA-Z0-9_./-]+$~D', (string) $host)
        || !preg_match('/^[a-zA-Z_][a-zA-Z0-9_-]{0,62}$/D', (string) $name)
        || getenv('PGHOSTADDR') || getenv('PGSERVICE')) {
        throw new RuntimeException();
    }
    $pdo = new PDO("pgsql:host=$host;dbname=$name", getenv('PGUSER') ?: null, getenv('PGPASSWORD') ?: null);
    $recovery = new Recovery($pdo);
    if ($argc === 2 && $argv[1] === 'mark') {
        echo $recovery->mark()."\n";
    } elseif ($argc === 3 && $argv[1] === 'resume') {
        $recovery->resume($argv[2]);
        echo "Recovered the authorized checkpoint. Verify health before reconnecting.\n";
    } else {
        throw new RuntimeException();
    }
} catch (Throwable) {
    fwrite(STDERR, "Recovery refused. Verify the isolated cluster, schema and latest independent checkpoint.\n");
    exit(1);
}
