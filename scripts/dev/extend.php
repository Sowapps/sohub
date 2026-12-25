<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

// Run through scripts/dev/forge.sh extend. Read on standard input by the Forge web container.
// Shows counts and a deadline only. Never prints message text, devices or identifiers.
if (PHP_SAPI !== 'cli' || $argc < 2 || $argc > 3 || ($argc === 3 && $argv[2] !== '--apply')) {
    fwrite(STDERR, "Usage: forge.sh extend SESSION [--apply]\n");
    exit(2);
}
require 'vendor/autoload.php';

use Sowapps\SoHub\Infrastructure\{Database, Queue\HeldMessages};
use Symfony\Component\Uid\Uuid;

try {
    $db = new Database(new PDO(getenv('SOHUB_DSN'), getenv('PGUSER') ?: null, getenv('PGPASSWORD') ?: null));
    $apply = $argc === 3;
    $result = (new HeldMessages($db))->extend($argv[1], (string) Uuid::v7(), $apply);
} catch (Throwable) {
    fwrite(STDERR, "Queue unavailable. Nothing confirmed.\n");
    exit(1);
}
if ($result === null) {
    fwrite(STDERR, "No single live session has this exact name. See forge.sh sessions.\n");
    exit(1);
}
printf("%s %d waiting message(s)%s\n", $apply ? 'Extended' : 'Would extend', $result['messages'],
    $result['until'] ? ' until '.(new DateTimeImmutable($result['until']))->setTimezone(new DateTimeZone('Europe/Paris'))->format('d/m H:i') : '');
echo $apply ? '' : "Preview only. Add --apply to extend.\n";
