<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\ApprovalFixture;

// Independent handles opened after fork. The temporary file contains only a digest and a marker.
final readonly class ConcurrentSlot implements Pending
{
    public function __construct(private string $path, private LocalContext $context, private mixed $barrier) {}

    public function consume(string $digest, callable $eligible): bool
    {
        $file = fopen($this->path, 'r+b');
        check(is_resource($file), 'open temporary record');
        try {
            // Neither process may claim the record until both have verified the assertion.
            stream_set_timeout($this->barrier, 5);
            check(fwrite($this->barrier, 'R') === 1 && fread($this->barrier, 1) === 'R', 'race barrier');
            check(flock($file, LOCK_EX), 'take exclusive lock');
            if (stream_get_contents($file) !== $digest) {
                return false;
            }
            $accepted = $eligible($this->context);
            check(fwrite($file, $accepted ? '+' : '-') === 1 && fflush($file), 'retire record');
            return $accepted;
        } finally {
            fclose($file);
        }
    }
}

function race(Fixture $f, array $response): void
{
    $temporary = tmpfile();
    $digest = hash('sha256', $f->envelope);
    check(fwrite($temporary, $digest) === 64 && fflush($temporary), 'create temporary record');
    $path = stream_get_meta_data($temporary)['uri'];
    $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
    $pid = pcntl_fork();
    check($pid >= 0, 'start contender');
    $index = $pid === 0 ? 1 : 0;
    fclose($pair[1 - $index]);
    $slot = new ConcurrentSlot($path, $f->context, $pair[$index]);
    $accepted = (new Verifier($f->pins, $f->envelope, $slot))->checkOnce($response);
    fclose($pair[$index]);
    if ($pid === 0) {
        exit($accepted ? 10 : 11);
    }
    check(pcntl_waitpid($pid, $status) === $pid && pcntl_wifexited($status), 'contender exit');
    check(pcntl_wexitstatus($status) === ($accepted ? 11 : 10), 'exactly one accepted');
    rewind($temporary);
    check(stream_get_contents($temporary) === $digest.'+', 'exactly one marker');
    fclose($temporary);
    echo "Two processes reached consumption. Exactly one succeeded.\n";
}
