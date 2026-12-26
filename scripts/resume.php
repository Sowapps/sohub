<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Infrastructure\{Database, SessionWindow};

require dirname(__DIR__).'/vendor/autoload.php';

$check = PHP_SAPI === 'cli' && $argc === 6 && $argv[5] === '--check';
if (PHP_SAPI !== 'cli' || (!$check && $argc !== 5) || !preg_match('/^[0-9a-f]{64}$/D', $argv[4])) {
    exit(2);
}
try {
    $db = new Database(new PDO(getenv('SOHUB_DSN'), getenv('PGUSER') ?: null, getenv('PGPASSWORD') ?: null));
    if ($check) {
        exit(SessionWindow::bound($db, ...array_slice($argv, 1, 4)) ? 0 : 1);
    }
    if (SessionWindow::resume($db, ...array_slice($argv, 1))) {
        echo "Conversation active.\n";
        exit(0);
    }
} catch (Throwable) {
}
fwrite(STDERR, "No unique active binding confirmed. Filing unchanged.\n");
exit(1);
