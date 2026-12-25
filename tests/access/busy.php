<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

// Runs after lifecycle.php. Another connection holds the audit journal, as a slow disk does on the development host.
use Sowapps\SoHub\Infrastructure\Database;
use Sowapps\SoHub\Protocol\{Fault, Operation};

$busyDb = new Database($db);
$busySchema = $db->query('SELECT current_schema()')->fetchColumn();
$holding = static function (float $seconds, callable $work) use ($busySchema): array {
    $code = '$c = new PDO(getenv("SOHUB_TEST_DSN"), getenv("PGUSER") ?: null, getenv("PGPASSWORD") ?: null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);'
        .'$c->exec("SET search_path TO ".$argv[1]); $c->beginTransaction(); $c->query("SELECT 1 FROM organization_audit FOR UPDATE")->fetchAll();'
        .'echo "held\n"; usleep((int) ($argv[2] * 1e6)); $c->rollBack();';
    $other = proc_open([PHP_BINARY, '-r', $code, $busySchema, (string) $seconds], [1 => ['pipe', 'w'], 2 => STDERR], $pipes);
    if (fgets($pipes[1]) !== "held\n") throw new RuntimeException('The journal is not held');
    $started = hrtime(true);
    try {
        $result = $work();
    } catch (Fault $fault) {
        $result = $fault->status;
    }
    $elapsed = (hrtime(true) - $started) / 1e9;
    proc_close($other);
    return [$result, $elapsed];
};
$journal = static fn () => (int) $busyDb->run('SELECT count(*) FROM audit_event')->fetchColumn();
$before = $journal();
[$page, $elapsed] = $holding(1.4, static fn () => $f->registry->call($ctx, Operation::Contacts, (object) [], true));
$f->check(is_object($page) && $elapsed > 1 && $elapsed < 3.5, 'A read waits for a journal held for a moment');
$f->check($journal() === $before + 1, 'The refused attempt left no trace and the read is recorded once');
[$refused, $elapsed] = $holding(4.6, static fn () => $f->registry->call($ctx, Operation::Contacts, (object) [], true));
$f->check($refused === 503 && $elapsed < 4.5, 'A longer outage is still reported before the browser gives up');
$f->check($journal() === $before + 1, 'A refused read records nothing');
