<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Protocol\{Operation, Fault};

require dirname(__DIR__,2).'/vendor/autoload.php';
require dirname(__DIR__).'/Fixture.php';

[$schema,$viewer,$input] = json_decode(stream_get_contents(STDIN),false,flags:JSON_THROW_ON_ERROR);
if (!preg_match('/^test_[0-9a-f]{24}$/D',$schema)) throw new RuntimeException();
$db = PDO::connect(getenv('SOHUB_TEST_DSN'), getenv('PGUSER') ?: null, getenv('PGPASSWORD') ?: null);
$db->exec("SET search_path TO $schema");
$fixture = new Fixture($db);
echo $db->query('SELECT pg_backend_pid()')->fetchColumn(),"\n";
fflush(STDOUT);
try {
    $fixture->registry->call($viewer, Operation::Send, $input, true);
    exit(1);
} catch (Fault $error) {
    if ($error->status!==409 || $error->reason!=='interaction_closed') throw $error;
}
