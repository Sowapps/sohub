<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Infrastructure\Database;
use Sowapps\SoHub\Infrastructure\FilesystemImages;
use Sowapps\SoHub\Infrastructure\ImageStore;
use Sowapps\SoHub\Infrastructure\Queue\ScheduledWorker;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require dirname(__DIR__).'/vendor/autoload.php';

$dsn = getenv('SOHUB_DSN');
if (!$dsn || !str_starts_with($dsn, 'pgsql:') || ($argc !== 1 && $argv !== [$argv[0], '--once'])) {
    fwrite(STDERR, "Set SOHUB_DSN and run php scripts/worker.php [--once].\n");
    exit(2);
}
try {
    $pdo = new PDO($dsn, getenv('PGUSER') ?: null, getenv('PGPASSWORD') ?: null);
    (new Sowapps\SoHub\Infrastructure\Recovery($pdo))->requireReady();
    $db = new Database($pdo);
    $worker = new ScheduledWorker($db);
    $held = new Sowapps\SoHub\Infrastructure\Queue\HeldMessages($db);
    $held->tick();
    $worker->reconcile();
    $images = new ImageStore($db, new FilesystemImages());
    $images->purge();
    $files = new Sowapps\SoHub\Infrastructure\FormFiles($db, new FilesystemImages());
    $files->purge();
    $cancels = new Sowapps\SoHub\Infrastructure\TerminalCancel($db);
    $cancels->purge();
    $nextPurge = time() + 60;
    $drafts = new Sowapps\SoHub\Infrastructure\TerminalDraft($db);
    $drafts->purge();
    $permissions = new Sowapps\SoHub\Infrastructure\TerminalPermission($db);
    $permissions->purge();
    $captures = new Sowapps\SoHub\Infrastructure\TerminalImage($db);
    $captures->purge();
    $nextCapturePurge = time() + 5;
    $push = \Sowapps\SoHub\Infrastructure\WebPush::configured($db);
    $subscriptions = \Sowapps\SoHub\Infrastructure\AssistantSubscriptions::configured($db);
    $wake = $subscriptions ? new \Sowapps\SoHub\Infrastructure\AssistantWakeQueue($db, $subscriptions) : null;
    $notify = static function () use ($wake) {
        try {
            $wake?->tick();
        } catch (Throwable $failure) {
            // Optional notification failure must not stop ordinary mobile delivery.
            fwrite(STDERR,"Assistant notification unavailable (".$failure::class.").\n");
        }
    };
    $push?->tick();
    $notify();
    if ($argc === 1) {
        // Recycle under the process supervisor.
        $stop = hrtime(true) + 3600_000_000_000;
        while (hrtime(true) < $stop) {
            $worker->tick();
            if (time() >= $nextCapturePurge) {
                $captures->purge();
                $drafts->purge();
                $permissions->purge();
                $nextCapturePurge = time() + 5;
            }
            if (time() >= $nextPurge) {
                $images->purge();
                $files->purge();
                $cancels->purge();
                $held->tick();
                $nextPurge = time() + 60;
            }
            $push?->tick();
            $notify();
            sleep(1);
        }
    }
} catch (Throwable $e) {
    fwrite(STDERR, "Delivery worker failed (".$e::class.").\n");
    exit(1);
}
