<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

// Separate PHP processes and PostgreSQL sessions. Each contender connects
// before the parent releases the barrier, so all retry the same intent.
function compete(Fixture $f, string $schema, array $writes, string $operation = 'messages.send'): array
{
    $workers = [];
    try {
        foreach ($writes as $write) {
            $process = proc_open([PHP_BINARY, __DIR__.'/submit.php'], [
                0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w'],
            ], $pipes);
            if (!is_resource($process)) {
                throw new RuntimeException('Cannot start test process.');
            }
            $workers[] = [$process, $pipes];
            fwrite($pipes[0], json_encode([$schema, $f->ids, $write, $operation], JSON_THROW_ON_ERROR)."\n");
        }
        foreach ($workers as [$process, $pipes]) {
            stream_set_timeout($pipes[1], 10);
            if (fgets($pipes[1]) !== "ready\n") {
                throw new RuntimeException('Process did not reach the barrier.');
            }
        }
        foreach ($workers as [$process, $pipes]) {
            fwrite($pipes[0], "go\n");
            fclose($pipes[0]);
        }
        $outcomes = [];
        foreach ($workers as [$process, $pipes]) {
            $line = fgets($pipes[1]);
            if ($line === false) {
                throw new RuntimeException('Submission failed. '.stream_get_contents($pipes[2]));
            }
            $outcomes[] = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
        }
        return $outcomes;
    } finally {
        foreach ($workers as [$process, $pipes]) {
            foreach ($pipes as $pipe) {
                if (is_resource($pipe)) {
                    fclose($pipe);
                }
            }
            proc_close($process);
        }
    }
}

$race = $f->write('race');
$outcomes = compete($f, $schema, array_fill(0, 6, $race));
$statuses = array_column($outcomes, 0);
sort($statuses);
$f->check($statuses === [200, 200, 200, 200, 200, 202], 'Exactly one concurrent acceptance');
$f->check(count(array_unique(array_column($outcomes, 1))) === 1, 'Same persisted response under concurrency');
$one = $f->write('conflict', 'First');
$two = $one;
$two['input']['content']['text'] = 'Second';
$statuses = array_column(compete($f, $schema, [$one, $two]), 0);
sort($statuses);
$f->check($statuses === [202, 409], 'Conflicting writers cannot overwrite each other');
foreach (['message', 'delivery', 'conversation', 'message_audit', 'delivery_work'] as $table) {
    $f->check($f->sql("SELECT count(*) FROM $table")->fetchColumn() === 2, 'Atomic writes to '.$table);
}

$f->sql("UPDATE access_context SET budget_id = ? WHERE id = ?", [$f->id('budget'), $f->id('phone')]);
$f->sql("UPDATE request_budget SET resets_at = now() - interval '1 second'");
$requests = [];
for ($i = 0; $i < 6; ++$i) {
    $requests[] = $f->write('limit-'.$i);
}
$statuses = array_column(compete($f, $schema, $requests), 0);
sort($statuses);
$f->check($statuses === [202, 202, 429, 429, 429, 429], 'No burst beyond the configured budget');
$f->sql('UPDATE access_context SET budget_id = NULL WHERE id = ?', [$f->id('phone')]);
