<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

// Hold a reader on every session until both writers are waiting. Without
// serialization both writers already hold a shared lock on their own row.
$writers = [];
try {
    for ($i = 0; $i < 2; ++$i) {
        $deviceLogin = $accounts->signIn($email, $password, 'local');
        $worker = proc_open([PHP_BINARY, __DIR__.'/logout-worker.php'], [
            0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => STDERR,
        ], $pipes);
        if (!is_resource($worker)) {
            throw new RuntimeException('Cannot start logout check.');
        }
        $writers[] = [$worker, $pipes];
        fwrite($pipes[0], json_encode([$schema, $deviceLogin], JSON_THROW_ON_ERROR)."\n");
    }
    $single = $accounts->signIn($email, $password, 'local');
    $accounts->logout($deviceLogin, $accounts->person($single)['id']);
    $deny(fn () => $accounts->person($single));
    $beforeLogout = $f->sql("SELECT count(*) FROM login_event WHERE actor_id = ? AND event = 'sign_out'", [$admin])->fetchColumn();
    $pids = [];
    foreach ($writers as [, $pipes]) {
        stream_set_timeout($pipes[1], 5);
        $pids[] = (int) fgets($pipes[1]);
    }
    $db->beginTransaction();
    $f->sql('SELECT id FROM login_session WHERE actor_id = ? AND revoked_at IS NULL FOR SHARE', [$admin]);
    foreach ($writers as [, $pipes]) {
        fwrite($pipes[0], "go\n");
    }
    $until = microtime(true) + 0.8;
    do {
        $waiting = $f->sql('SELECT cardinality(pg_blocking_pids(?)) > 0 AND cardinality(pg_blocking_pids(?)) > 0',
            $pids)->fetchColumn();
        if (!$waiting) usleep(1000);
    } while (!$waiting && microtime(true) < $until);
    $db->commit();
    $f->check($waiting, 'Both logouts reached the reader barrier before the lock timeout');
    $statuses = [];
    foreach ($writers as [, $pipes]) {
        $statuses[] = (int) fgets($pipes[1]);
    }
    sort($statuses);
    $f->check($statuses === [200, 403], 'One logout commits, the stale session loses authority: '.implode(', ', $statuses));
    $f->check(!$f->sql('SELECT 1 FROM login_session WHERE actor_id = ? AND revoked_at IS NULL', [$admin])->fetchColumn(),
        'Sign out everywhere invalidates every session');
    $f->check($f->sql("SELECT count(*) FROM login_event WHERE actor_id = ? AND event = 'sign_out'", [$admin])->fetchColumn()
        === $beforeLogout + 1, 'Only the successful revocation is audited');
    $f->check($accounts->person($switched)['actor_id'] === $sam, 'Another account remains signed in');
} finally {
    if ($db->inTransaction()) $db->rollBack();
    foreach ($writers as [$worker, $pipes]) {
        fclose($pipes[0]);
        fclose($pipes[1]);
        proc_close($worker);
    }
}
