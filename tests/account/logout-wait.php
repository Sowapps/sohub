<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

// Runs after logout.php. One device signs out while an ordinary read holds the session longer than
// one lock wait. This was the isolated 503 seen under load: the click failed and access stayed open.
$slowLogin = $accounts->signIn($email, $password, 'local');
$worker = proc_open([PHP_BINARY, __DIR__.'/logout-worker.php'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => STDERR], $pipes);
if (!is_resource($worker)) {
    throw new RuntimeException('Cannot start logout check.');
}
try {
    stream_set_timeout($pipes[1], 8);
    fwrite($pipes[0], json_encode([$schema, $slowLogin], JSON_THROW_ON_ERROR)."\n");
    $f->check((int) fgets($pipes[1]) > 0, 'The signing-out device is ready');
    $db->beginTransaction();
    $f->sql('SELECT id FROM login_session WHERE digest = ? FOR SHARE', [hash('sha256', $slowLogin)]);
    fwrite($pipes[0], "go\n");
    usleep(1_600_000);
    $db->commit();
    $f->check((int) fgets($pipes[1]) === 200, 'The sign-out outlives a slow read');
    $deny(fn () => $accounts->person($slowLogin));
    // A read that never ends still gives a clear refusal, and never a false success.
    $stuckLogin = $accounts->signIn($email, $password, 'local');
    $f->check($accounts->person($stuckLogin)['actor_id'] === $admin, 'A new sign-in works after the global sign-out');
} finally {
    if ($db->inTransaction()) $db->rollBack();
    fclose($pipes[0]);
    fclose($pipes[1]);
    proc_close($worker);
}
// Two devices of one person signing in together under load: the second waits for the shared counter.
$worker = proc_open([PHP_BINARY, __DIR__.'/sign-in-worker.php'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => STDERR], $pipes);
try {
    stream_set_timeout($pipes[1], 8);
    fwrite($pipes[0], json_encode([$schema, $email, $password], JSON_THROW_ON_ERROR)."\n");
    $f->check(fgets($pipes[1]) === "ready\n", 'The second device is ready');
    $db->beginTransaction();
    $f->sql("INSERT INTO sign_in_attempt AS t VALUES (?, 1, now() + interval '5 minutes') ON CONFLICT (bucket) DO UPDATE SET attempts = 1",
        [hash('sha256', 'account:'.$email)]);
    fwrite($pipes[0], "go\n");
    usleep(1_600_000);
    $db->commit();
    $f->check(fgets($pipes[1]) === "200\n", 'A sign-in outlives another one in progress');
} finally {
    if ($db->inTransaction()) $db->rollBack();
    fclose($pipes[0]);
    fclose($pipes[1]);
    proc_close($worker);
}
echo "Sign-in and sign-out behind a slow lock passed.\n";
