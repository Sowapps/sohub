<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

$listener = stream_socket_server('tcp://127.0.0.1:0');
$address = stream_socket_get_name($listener, false);
fclose($listener);
$key = bin2hex(random_bytes(32));
$env = [
    'SOHUB_FIXTURE_KEY' => $key, 'SOHUB_FIXTURE_SCHEMA' => $schema,
    'SOHUB_FIXTURE_IDS' => json_encode($f->ids, JSON_THROW_ON_ERROR),
];
foreach (['SOHUB_TEST_DSN', 'PGUSER', 'PGPASSWORD', 'PHPRC', 'PHP_INI_SCAN_DIR', 'LD_LIBRARY_PATH', 'PATH'] as $name) {
    if (getenv($name) !== false) {
        $env[$name] = getenv($name);
    }
}
if ($accountBrowser ?? false) {
    $env['TEST_PEM'] = $pem;
}
$errors = tmpfile();
// This single server only serves one immutable fixture. Compile application
// classes once while retaining the real router and authentication for every asset.
$policy = json_decode(file_get_contents(__DIR__.'/../access/browser-policy.json'), true, flags: JSON_THROW_ON_ERROR);
$serverStarted = hrtime(true);
$serverDeadline = $serverStarted + $policy['serverStartMs'] * 1_000_000;
$server = proc_open([PHP_BINARY, '-d', 'display_errors=0', '-d', 'opcache.enable_cli=1',
    '-d', 'opcache.file_update_protection=0', '-d', 'opcache.validate_timestamps=0',
    '-S', $address, __DIR__.'/router.php'],
    [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => $errors],
    $pipes, __DIR__, $env);
try {
    // Loading extensions on a cold host can outlast a fixed number of
    // connection attempts. Count setup separately from page navigation.
    $probe = false;
    $pause = 20000;
    while (hrtime(true) < $serverDeadline) {
        if (!proc_get_status($server)['running']) {
            throw new RuntimeException('Fixture HTTP server could not start.');
        }
        $probe = @stream_socket_client('tcp://'.$address, timeout: 0.1);
        if ($probe) {
            fclose($probe);
            break;
        }
        usleep(min($pause, max(0, intdiv($serverDeadline - hrtime(true), 1000))));
        $pause = min(200000, 2 * $pause);
    }
    printf("Fixture server start: %.3f s\n", (hrtime(true) - $serverStarted) / 1e9);
    if (!$probe) {
        throw new RuntimeException('Fixture HTTP listener never became ready.');
    }
    $clientEnv = ['PATH' => getenv('PATH'), 'SOHUB_FIXTURE_KEY' => $key];
    $script = __DIR__.'/client.ts';
    if (($accessBrowser ?? false) || ($mobileBrowser ?? false) || ($accountBrowser ?? false)) {
        $script = __DIR__.'/../access/'.(($mobileBrowser ?? false) ? 'mobile' : 'browser').'.cjs';
        if ($accountBrowser ?? false) {
            $script = __DIR__.'/../account/site.cjs';
            $clientEnv['TEST_PHONE'] = $phoneCookie->getValue();
            $clientEnv['TEST_VIEW'] = $phone;
            $clientEnv['TEST_CONTACT'] = $registered['contact_point_id'];
            $clientEnv['TEST_PASSWORD'] = $password;
            $clientEnv['TEST_DEVICE'] = $finish->headers->getCookies()[2]->getValue();
        }
        foreach (['PW', 'HOME', 'TMPDIR', 'SOHUB_SPOKEN_FIXTURE', 'SOHUB_BROWSER_PART', 'SOHUB_BROWSER_ONLY', 'SOHUB_SPEECH_SOUND', 'SOHUB_SPEECH_REAL', 'SOHUB_SPEECH_LIVE', 'SOHUB_REMOTE_CYCLES', 'PLAYWRIGHT_BROWSERS_PATH', 'SOHUB_TEST_SHOTS'] as $name) {
            if (getenv($name) !== false) $clientEnv[$name] = getenv($name);
        }
    }
    $client = proc_open(['node', $script, 'http://'.$address], [1 => STDOUT, 2 => STDERR], $clientPipes,
        __DIR__, $clientEnv);
    $f->check(proc_close($client) === 0, 'Independent HTTP checks failed.');
} finally {
    proc_terminate($server);
    if (isset($client) && is_resource($client)) {
        proc_terminate($client);
        proc_close($client);
    }
    proc_close($server);
    rewind($errors);
    $log = stream_get_contents($errors);
    fclose($errors);
    if (str_contains($log, 'PHP Fatal') || str_contains($log, 'PHP Warning')) {
        throw new RuntimeException($log);
    }
}
