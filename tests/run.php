<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

require dirname(__DIR__).'/vendor/autoload.php';
require __DIR__.'/Fixture.php';

$dsn = getenv('SOHUB_TEST_DSN');
if (!$dsn || !str_starts_with($dsn, 'pgsql:')) {
    throw new RuntimeException('Set SOHUB_TEST_DSN to a dedicated PostgreSQL test database.');
}
$db = new PDO($dsn, getenv('PGUSER') ?: null, getenv('PGPASSWORD') ?: null);
$schema = 'test_'.bin2hex(random_bytes(12));
$db->exec("CREATE SCHEMA $schema");
try {
    $db->exec("SET search_path TO $schema");
    $f = new Fixture($db);
    $run = static function (string $file) use ($db, $schema, $f): void {
        require $file;
    };
    $run(__DIR__.'/migrations.php');
    $run(__DIR__.'/backup.php');
    $f->seed();
    $run(__DIR__.'/ports.php');
    $run(__DIR__.'/versioning.php');
    $run(__DIR__.'/directory.php');
    $run(__DIR__.'/device-profile.php');
    $run(__DIR__.'/device-report.php');
    $run(__DIR__.'/mcp.php');
    $run(__DIR__.'/admission.php');
    $run(__DIR__.'/integrity.php');
    $run(__DIR__.'/concurrent.php');
    $run(__DIR__.'/administration.php');
    $run(__DIR__.'/pairing.php');
    $run(__DIR__.'/web.php');
    $resetDeliveries = static fn () => $db->exec(
        'TRUNCATE message_reaction_request, message_reaction, agent_task_notice, message_image, form_resolution, automatic_cancel_used, delivery_work, delivery_evidence, delivery_attempt, delivery, message, conversation, message_audit'
    );
    $resetDeliveries();
    $run(__DIR__.'/machine.php');
    $resetDeliveries();
    if (in_array('--http', $argv, true)) {
        $run(__DIR__.'/http/run.php');
    }
    $resetDeliveries();
    $run(__DIR__.'/message-lifetime.php');
    $resetDeliveries();
    $run(__DIR__.'/messages.php');
    $run(__DIR__.'/audit.php');
    echo "Passed $f->checks checks\n";
} finally {
    if ($db->inTransaction()) {
        $db->rollBack();
    }
    $db->exec("DROP SCHEMA $schema CASCADE");
}
