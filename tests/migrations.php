<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Infrastructure\Migrations;

$migrations = new Migrations($db);
// Force a late DDL failure. Neither data tables nor the ledger may survive.
$db->exec('CREATE TABLE mcp_session (id uuid)');
try {
    $migrations->apply();
    throw new RuntimeException('Expected a conflicting table to fail.');
} catch (PDOException $e) {
    $f->check($e->getCode() === '42P07', 'Conflicting table rejected');
    $f->check($db->query("SELECT to_regclass('device') IS NULL AND to_regclass('sohub_migration') IS NULL")->fetchColumn(),
        'Entire migration run rolled back');
}
$db->exec('DROP TABLE mcp_session');
$applied = $migrations->apply();
$f->check(count($applied) === count(glob(dirname(__DIR__).'/database/*.sql')), 'Fresh database');
$f->check($migrations->apply() === [], 'Idempotent schema');
$checksum = $db->query('SELECT checksum FROM sohub_migration WHERE version = 1')->fetchColumn();
$db->exec("UPDATE sohub_migration SET checksum = 'changed' WHERE version = 1");
try {
    $migrations->apply();
    throw new LogicException('Expected checksum mismatch.');
} catch (RuntimeException $e) {
    $f->check(str_contains($e->getMessage(), 'differs'), 'History change refused');
}
$f->sql('UPDATE sohub_migration SET checksum = ? WHERE version = 1', [$checksum]);
$db->exec("INSERT INTO sohub_migration VALUES (999, '999_future.sql', 'future')");
try {
    $migrations->apply();
    throw new LogicException('Expected incompatible database refusal.');
} catch (RuntimeException $e) {
    $f->check(str_contains($e->getMessage(), 'newer'), 'Unknown later schema refused');
}
$db->exec('DELETE FROM sohub_migration WHERE version = 999');

$db->beginTransaction();
$db->exec('DELETE FROM sohub_migration WHERE version = (SELECT max(version) FROM sohub_migration)');
$f->check(!$migrations->current(), 'Read-only pending migration detection');
$db->rollBack();
$f->check($migrations->current(), 'Current migration history');
