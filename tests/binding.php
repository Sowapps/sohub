<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Link\{AgentClient, BindingUnavailable, NativeTranscript, TmuxPane};
use Symfony\Component\Uid\Uuid;

// Use the isolated server from tmux.php. Only the read-only tmux adapter sees the injected failures.
return static function (string $directory, string $socket, callable $tmux, callable $check, NativeTranscript $codex): void {
    $client = $directory.'/claude';
    $shim = $directory.'/tmux';
    $fault = $directory.'/fault';
    $calls = $directory.'/probes';
    $path = getenv('PATH');
    $thread = (string) Uuid::v7();
    $file = "$directory/projects/studio/$thread.jsonl";
    $created = [$client, $file, $shim, $fault, $calls];
    try {
        mkdir(dirname($file), 0700, true);
        mkdir("$directory/sessions", 0700);
        touch($file);
        $check(copy(PHP_BINARY, $client) && chmod($client, 0700), 'Claude fixture');
        $window = $tmux('new-window', '-d', '-P', '-F', '#{pane_id}',
            'exec '.escapeshellarg($client).' -n -r '.escapeshellarg('sleep(30);'));
        usleep(300000);
        $editor = TmuxPane::pin($socket, $window)->editor(AgentClient::Claude, $client);
        [$pid, $started] = $editor->publisherProcess();
        $created[] = $record = "$directory/sessions/$pid.json";
        $metadata = ['pid'=>$pid, 'procStart'=>$started, 'sessionId'=>$thread];
        file_put_contents($record, json_encode($metadata));
        $claude = new NativeTranscript($editor, $file);

        file_put_contents($shim, <<<'SH'
#!/bin/sh
dir=$(dirname "$0")
printf 'x' >> "$dir/probes"
[ "$3" = display-message ] || exit 91
case "$(cat "$dir/fault")" in
    slow) echo ok > "$dir/fault"; exec sleep 1 ;;
    replaced) echo changed > "$dir/fault"; exit 1 ;;
    lost) exit 1 ;;
    changed) echo ok > "$dir/fault"; echo '1|$2|%88888|1|0|0|0|codex'; exit 0 ;;
esac
PATH=$(printf '%s' "$PATH" | cut -d: -f2-)
exec tmux "$@"
SH);
        chmod($shim, 0700);
        file_put_contents($fault, 'ok');
        putenv("PATH=$directory:$path");
        $exercise = static function (NativeTranscript $log, string $mode, int $expected, ?string $error = null)
            use ($check, $fault, $calls): void {
            file_put_contents($fault, $mode);
            file_put_contents($calls, '');
            $caught = null;
            try {
                $log->verify();
            } catch (RuntimeException $exception) {
                $caught = $exception::class;
            }
            $check($caught === $error && strlen(file_get_contents($calls)) === $expected, "Binding checks for $mode");
        };
        foreach ([$codex, $claude] as $log) {
            $key = $log->threadKey();
            file_put_contents($fault, 'lost');
            foreach ([fn () => $log->verify(beforeWrite: true), fn () => $log->size(beforeWrite: true),
                fn () => $log->running(time(), beforeWrite: true)] as $guard) {
                file_put_contents($calls, '');
                try {
                    $guard();
                    throw new LogicException('A write needs the first sample');
                } catch (BindingUnavailable) {
                    $check(file_get_contents($calls) === 'x', 'Never wait across a sampled draft or permission');
                }
            }
            $exercise($log, 'slow', 3); // Timeout, then full pane and foreground probes.
            $exercise($log, 'lost', 3, BindingUnavailable::class);
            $exercise($log, 'changed', 1, RuntimeException::class);
            $exercise($log, 'replaced', 2, RuntimeException::class);
            $check($log->threadKey() === $key, 'Same verified thread');
        }
        file_put_contents($fault, 'slow');
        $check($editor->publisherProcess() === [$pid, $started], 'Only the same publisher process may return');
        file_put_contents($record, '');
        $exercise($claude, 'ok', 6, BindingUnavailable::class);
        file_put_contents($record, json_encode(['sessionId'=>(string) Uuid::v7()] + $metadata));
        $exercise($claude, 'ok', 2, RuntimeException::class);
    } finally {
        putenv("PATH=$path");
        foreach ($created as $name) if (is_file($name)) unlink($name);
        foreach (['projects/studio', 'projects', 'sessions'] as $name) {
            if (is_dir("$directory/$name")) rmdir("$directory/$name");
        }
    }
};
