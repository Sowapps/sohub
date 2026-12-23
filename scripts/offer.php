<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Infrastructure\LocalEnrollment;

require dirname(__DIR__).'/vendor/autoload.php';

if (PHP_SAPI !== 'cli' || $argc !== 5 || stream_isatty(STDOUT)) {
    fwrite(STDERR, "Usage: php scripts/offer.php ACTOR ORGANIZATION NAME UNTIL | php scripts/link.php ...\n");
    exit(2);
}
try {
    umask(0077);
    $secret = LocalEnrollment::wait($argv[1], $argv[2], $argv[3], (int) strtotime($argv[4]));
    fwrite(STDOUT, $secret."\n");
} catch (Throwable) {
    fwrite(STDERR, "No host credential received. Check expiry and device approval.\n");
    exit(1);
}
