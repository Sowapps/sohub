<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Infrastructure\Database;
use Sowapps\SoHub\Infrastructure\Queue\ScheduledWorker;
use Symfony\Component\Clock\MockClock;

$health = new \Sowapps\SoHub\Infrastructure\Health($db);
$clock = new MockClock('2030-01-01 10:00:00 UTC');
$worker = new ScheduledWorker(new Database($db), $clock);
$worker->tick();
$count = static fn () => $f->sql('SELECT count(*) FROM delivery_work')->fetchColumn();
$f->check($count() === 1, 'One queue entry');
$f->check($health->inspect() === [
    'schema' => 'current', 'queue' => 'consistent',
    'deliveries' => ['queued' => 1, 'missing' => 0, 'stale' => 0, 'failed' => 0, 'uncertain' => 0],
], 'Only aggregate queue counts');
$f->sql('DELETE FROM delivery_work');
$drift = $health->inspect();
$f->check($drift['queue'] === 'reconciliation_needed' && $drift['deliveries']['missing'] === 1 && !$count(),
    'Supervision detects lost work without mutating it');
$f->check($f->api('host', $poll, 200)['result']['items'] === [], 'Lost queue temporarily pauses dispatch');
$f->api('host', $dispatch, 503, $try, 'unavailable');
$f->check($f->sql('SELECT count(*) FROM delivery_attempt')->fetchColumn() === 0, 'No phantom attempt');
$clock->sleep(61);
$worker->tick();
$f->check($count() === 1, 'Scheduled repair recovers pending work');
$worker->reconcile();
$f->check($count() === 1, 'Idempotent repair');
$f->check($f->api('host', $poll, 200)['result']['items'][0]['id'] === $delivery, 'Original delivery retained');
