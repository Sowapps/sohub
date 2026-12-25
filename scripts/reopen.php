<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

// Read once by the host supervisor: conversations that their owner asked to open again. Prints thread keys only.
require dirname(__DIR__).'/vendor/autoload.php';
if (PHP_SAPI !== 'cli' || $argc !== 1) {
    fwrite(STDERR, "Usage: php scripts/reopen.php\n");
    exit(2);
}
foreach (Sowapps\SoHub\Infrastructure\LocalEnrollment::asked() as $thread) echo $thread."\n";
