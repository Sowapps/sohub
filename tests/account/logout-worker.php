<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Identity\Accounts;
use Sowapps\SoHub\Infrastructure\Database;
use Sowapps\SoHub\Protocol\Fault;

require dirname(__DIR__, 2).'/vendor/autoload.php';

[$schema, $login] = json_decode(fgets(STDIN), true, flags: JSON_THROW_ON_ERROR);
if (!preg_match('/^test_[a-f0-9]{24}$/D', $schema)) {
    throw new RuntimeException('Test schema required.');
}
$connection = new PDO(getenv('SOHUB_TEST_DSN'), getenv('PGUSER') ?: null, getenv('PGPASSWORD') ?: null);
$connection->exec("SET search_path TO $schema");
$accounts = new Accounts(new Database($connection));
echo $connection->query('SELECT pg_backend_pid()')->fetchColumn()."\n";
if (fgets(STDIN) !== "go\n") {
    exit(1);
}
try {
    $accounts->logout($login);
    echo "200\n";
} catch (Fault $error) {
    echo $error->status."\n";
}
