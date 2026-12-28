<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Infrastructure\{CurrentAccess, Database, LocalAgents};

require dirname(__DIR__).'/vendor/autoload.php';

if (PHP_SAPI !== 'cli' || $argc !== 1) exit(2);
try {
    $payload = stream_get_contents(STDIN, 65537);
    if (!$payload || strlen($payload) > 65536) exit(2);
    $db = new Database(new PDO(getenv('SOHUB_DSN'), getenv('PGUSER') ?: null, getenv('PGPASSWORD') ?: null));
    $inventory = json_decode($payload, true, 6, JSON_THROW_ON_ERROR);
    $claim = (new LocalAgents($db))->exchange($inventory, new CurrentAccess($db));
    if ($claim !== null) echo $claim."\n";
} catch (Throwable) {
    fwrite(STDERR, "Agent inventory unavailable.\n");
    exit(1);
}
