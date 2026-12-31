<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Link\DeliveryTransport;
use Sowapps\SoHub\Link\TmuxSession;
use Sowapps\SoHub\Protocol\Operation;
use Symfony\Component\Uid\Uuid;
use Sowapps\SoHub\Link\GuardedPrompt;
use Sowapps\SoHub\Link\TmuxPane;
use Sowapps\SoHub\Link\{NativeTranscript, TmuxCancellation, TmuxPrompt};

if (PHP_SAPI !== 'cli') {
    exit(1);
}
require dirname(__DIR__).'/vendor/autoload.php';

$directory = sys_get_temp_dir().'/sohub-'.bin2hex(random_bytes(12));
if (!mkdir($directory, 0700)) {
    throw new RuntimeException('Cannot initialize a private terminal test.');
}
$socket = $directory.'/socket';
$tmux = static function (string ...$arguments) use ($socket, $directory): string {
    $child = proc_open(['tmux', '-S', $socket, '-f', '/dev/null', ...$arguments], [
        0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w'],
    ], $pipes, $directory);
    $output = stream_get_contents($pipes[1]);
    $error = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    if (proc_close($child) !== 0) {
        throw new RuntimeException('Test server rejected '.($arguments[0] ?? '').' '.$error);
    }
    return trim($output);
};
$check = static function (bool $ok, string $message) {
    if (!$ok) {
        throw new RuntimeException($message);
    }
};
$start = static fn () => $tmux('new-session', '-d', '-P', '-F', '#{pane_id}', '-s', 'sample', 'exec cat');
$running = false;
try {
    $target = $start();
    $running = true;
    $neighbor = $tmux('new-window', '-P', '-F', '#{pane_id}', '-n', 'selected', 'exec cat');
    usleep(100000);
    $bound = TmuxPane::pin($socket, $target);
    $check($bound !== null && !$bound instanceof GuardedPrompt, 'Observation cannot authorize a write');
    $check(TmuxPane::pin($socket, 'sample') === null, 'A name is not a pane identity');
    $check(TmuxPane::pin($socket, '%999999') === null, 'Missing target');
    $check($target !== $neighbor, 'Different panes');
    $host = new class implements DeliveryTransport {
        public array $calls = [];
        public ?array $lost = null;
        public function exchange(Operation $operation, array $parameters): string
        {
            if ($operation === Operation::End) {
                if ($this->lost === null) {
                    $this->lost = $parameters;
                    throw new RuntimeException('Lost close receipt');
                }
                if ($this->lost !== $parameters) {
                    throw new LogicException('A close retry must reuse the entire request');
                }
            }
            $this->calls[] = $parameters['input'];
            $result = $operation === Operation::Register
                ? ['id' => (string) Uuid::v7(), 'contact_point_id' => (string) Uuid::v7(),
                    'valid_until' => $parameters['input']['valid_until'], 'credential' => 'sample']
                : ['id' => $parameters['input']['contact_point_id']];
            return json_encode(['request_id' => $parameters['request_id'], 'result' => $result], JSON_THROW_ON_ERROR);
        }
    };
    $session = TmuxSession::register($host, $bound, 'Reader', gmdate('Y-m-d\TH:i:s\Z', time() + 60),
        static function ($secret) use ($check) { $check($secret === 'sample', 'Session credential handed off'); });
    $check($session->observe() && count($host->calls) === 1, 'Observe the registered reader');
    // Only disposable fixtures on this private socket receive test text.
    $tmux('send-keys', '-t', $target, '-l', '--', 'Local draft 42');
    usleep(100000);
    $check(str_contains($bound->snapshot() ?? '', 'Local draft 42'), 'Observe the pinned pane');
    $check(trim($tmux('capture-pane', '-p', '-t', $neighbor)) === '', 'Leave selected neighbor untouched');
    // A real editor may have unpublished input. Hold the display constant
    // while two synthetic producers target a private, non-evaluating reader.
    $reader = <<<'BASH'
        printf 'Ready'
        while IFS= read -rs line; do printf '\nLine: %s\n' "$line"; done
        BASH;
    $hidden = $tmux('new-window', '-d', '-P', '-F', '#{pane_id}', 'bash', '--noprofile', '--norc', '-c', $reader);
    $waitFor = static function (string $text) use ($tmux, $hidden): bool {
        $limit = hrtime(true) + 2_000_000_000;
        do {
            if (str_contains($tmux('capture-pane', '-p', '-t', $hidden), $text)) {
                return true;
            }
            usleep(10000);
        } while (hrtime(true) < $limit);
        return false;
    };
    $check($waitFor('Ready'), 'Private reader initialized');
    $readerPane = TmuxPane::pin($socket, $hidden);
    $before = $readerPane?->snapshot();
    $check($before !== null && trim($before) === 'Ready', 'Private reader pinned');
    $tmux('send-keys', '-t', $hidden, '-l', '--', 'local-');
    $check($readerPane->snapshot() === $before, 'An identical snapshot can conceal a draft');
    $tmux('send-keys', '-t', $hidden, '-l', '--', 'remote');
    $tmux('send-keys', '-t', $hidden, 'Enter');
    $check($waitFor('Line: local-remote'), 'The reader received both inputs as one line');
    $check(trim($tmux('capture-pane', '-p', '-t', $neighbor)) === '', 'No input outside the private target');

    $tmux('set-window-option', '-t', $target, 'synchronize-panes', 'on');
    $check($session->observe() && $bound->snapshot() === null, 'Synchronized input must not be used');
    $tmux('set-window-option', '-t', $target, 'synchronize-panes', 'off');
    $tmux('copy-mode', '-t', $target);
    $check($session->observe() && $bound->snapshot() === null, 'Copy mode is not a prompt');

    // A disposable interpreter named like the client stands for its foreground process.
    $agent = $directory.'/codex';
    $check(copy(PHP_BINARY, $agent) && chmod($agent, 0700), 'Private client fixture');
    $logPath = $directory.'/rollout-test-'.Uuid::v7().'.jsonl';
    touch($logPath);
    $live = $tmux('new-window', '-d', '-P', '-F', '#{pane_id}',
        'exec '.escapeshellarg($agent).' -n -r '.escapeshellarg('$log = fopen($argv[1], "r"); echo "Ready"; sleep(60);')
        .' -- '.escapeshellarg($logPath));
    usleep(300000);
    $open = TmuxPane::pin($socket, $live);
    $check($open !== null, 'Client fixture pinned');
    $active = TmuxSession::register(clone $host, $open, 'History test', gmdate('Y-m-d\TH:i:s\Z', time() + 60),
        static function () {});
    $process = $open->editor(Sowapps\SoHub\Link\AgentClient::Codex, $agent);
    // Both the live reader and its replacement must cross the same compaction
    // without treating the embedded history as a new user receipt or answer.
    $thread = substr($logPath,-42,36);
    $turnId = (string) Uuid::v7();
    $pin = ['offset'=>0, 'message'=>(string) Uuid::v7(), 'line'=>'hello', 'literal'=>hash('sha256','hello')];
    $event = static fn(string $type, array $fields=[]) => ['type'=>'event_msg','payload'=>$fields+[
        'type'=>$type,'turn_id'=>$turnId,'root_turn_id'=>$turnId,'thread_id'=>$thread]];
    $receive = $event('item_completed',['item'=>['type'=>'UserMessage','content'=>[['type'=>'text','text'=>'hello']]]]);
    $compact = static fn(string $text) => json_encode(['type'=>'compacted','payload'=>['message'=>$text,
        'replacement_history'=>[$receive,$event('task_complete',['last_agent_message'=>'old'])]]], JSON_THROW_ON_ERROR)."\n";
    $large = $compact(str_repeat('x',2102439-strlen($compact(''))));
    $direct = new NativeTranscript($process, $logPath);
    $turn = new Sowapps\SoHub\Link\ClientTurn($pin['message'], Sowapps\SoHub\Link\AgentClient::Codex,$thread,'hello');
    file_put_contents($logPath,json_encode($event('task_started'))."\n".rtrim($large));
    $direct->read($turn);
    $offset = $direct->position();
    $check(!$turn->received() && $offset === strlen(json_encode($event('task_started')))+1, 'Wait for complete compaction');
    $probe = require __DIR__.'/binding.php';
    $probe($directory, $socket, $tmux, $check, $direct);
    $check(!$turn->received() && $direct->position() === $offset, 'A probe cannot acknowledge or advance a pending turn');
    file_put_contents($logPath,"\n",FILE_APPEND);
    $direct->read($turn);
    $check(!$turn->received() && $direct->position()===$offset+2102439, 'No receipt from history');
    file_put_contents($logPath,json_encode($receive)."\n".json_encode($event('task_complete',['last_agent_message'=>'new']))."\n",FILE_APPEND);
    $direct->read($turn);
    $replayed = (new NativeTranscript($process,$logPath))->recover($pin);
    $check($turn->answer()==='new' && $replayed->answer()==='new', 'Recover only the actual answer after compaction');
    unset($direct, $large);
    $log = new NativeTranscript($process, $logPath);
    $tmux('copy-mode', '-t', $live);
    $history = static fn (): string => $tmux('display-message', '-p', '-t', $live,
        '#{pane_in_mode}|#{scroll_position}|#{copy_cursor_x}|#{copy_cursor_y}');
    $place = $history();
    $check(str_starts_with($place, '1|'), 'History opened');
    // The operator stops the relay after its first check, before the final tmux command.
    $probes = 0;
    $stopping = static function () use (&$probes): bool { return ++$probes >= 2; };
    $manual = new TmuxCancellation($active, $log, $stopping);
    $check(!$manual->resumeHistory(hrtime(true) + 2_000_000_000) && $history() === $place,
        'A stop during manual recovery preserves history');
    $probes = 0;
    $prompt = new TmuxPrompt($active, $log, stopping: $stopping);
    $age = new ReflectionProperty($prompt, 'place');
    $age->setValue($prompt, [hash('sha256', $process->scrolled()), time()-60, time()]);
    $draft = new ReflectionProperty($prompt, 'draft');
    $still = new ReflectionProperty($prompt, 'still');
    $draft->setValue($prompt, [hash('sha256', 'Draft'), time()-12, time()]);
    $still->setValue($prompt, [0, time()-180]);
    $check($prompt->readingHistory() && $probes >= 2 && $history() === $place,
        'A stop during automatic recovery preserves history');
    $check($draft->getValue($prompt) === null && $still->getValue($prompt) === null,
        'Reading history interrupts both observations of a local draft');
    $events = new ReflectionProperty($prompt, 'historyEvents');
    $check(count($events->getValue($prompt)) === 2, 'Detached and automatic refusal recorded');
    $prompt->readingHistory();
    $prompt->readingHistory();
    $check(count($events->getValue($prompt)) === 3, 'No repeated observations in the trace');
    $events->setValue($prompt, array_fill(0, 12, hrtime(true)));
    $tmux('send-keys', '-t', $live, '-X', 'begin-selection');
    $prompt->readingHistory();
    $check(count($events->getValue($prompt)) === 12, 'Trace bounded even when the state changes');
    $events->setValue($prompt, array_fill(0, 12, hrtime(true)-61_000_000_000));
    $prompt->readingHistory();
    $check(count($events->getValue($prompt)) === 1, 'Trace resumes with the current state');
    $tmux('send-keys', '-t', $live, '-X', 'clear-selection');
    unset($manual, $prompt, $log, $process);
    $check(TmuxPane::pin($socket, $live) === null, 'A new link cannot start in history');
    $paused = TmuxPane::pin($socket, $live, true);
    $check($paused !== null && $paused->attached() && $paused->snapshot() === null && !$paused->canRegister(),
        'A resumed link attaches without reading or registering');
    unset($open);
    $editor = $paused->editor(Sowapps\SoHub\Link\AgentClient::Codex, $agent);
    $check($editor->publisherProcess()[0] > 0, 'The verified client stays identified');
    $check(!$editor->current() && $editor->frame() === null && $editor->draft() === null
        && !$editor->matches() && $editor->cancel(null, hrtime(true) + 1_000_000_000) === false,
        'No input frame and no key while reading history');
    $check($history() === $place, 'History left exactly where it was');
    $check(str_contains($editor->liveFrame()[0] ?? '', 'Ready') && $history() === $place, 'Live grid leaves the reader alone');
    $mode = $editor->scrolled();
    $check($editor::abandoned($mode), 'Detached history with no selection: '.$mode);
    $check(!$editor::abandoned(substr($mode, 0, -3).'1|0') && !$editor::abandoned(substr($mode, 0, -1).'1'),
        'A client attached to the session or viewing a linked window protects history');
    // Reattach between the last driver probe and the atomic tmux guard, in another window of the same session.
    $viewer = null;
    $join = static function () use (&$viewer, &$pipes, $socket, $directory, $live, $tmux): bool {
        $viewer = proc_open(['tmux', '-S', $socket, '-C', 'attach-session', '-f', 'ignore-size,read-only', '-t', 'sample'], [
            0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w'],
        ], $pipes, $directory);
        $limit = hrtime(true) + 1_000_000_000;
        do {
            if ($tmux('display-message', '-p', '-t', $live, '#{session_attached}') === '1') return true;
            usleep(10000);
        } while (hrtime(true) < $limit);
        throw new RuntimeException('Private viewer did not attach');
    };
    try {
        $check(!$editor->resumeHistory(hrtime(true)+2_000_000_000, $mode, $join)
            && is_resource($viewer) && $history() === $place, 'A last-minute reader prevents automatic return');
    } finally {
        if (is_resource($viewer)) {
            fclose($pipes[0]);
            proc_close($viewer);
        }
    }
    $until = hrtime(true) + 2_000_000_000;
    $check(!$editor->resumeHistory($until, $mode.'0') && !$editor->resumeHistory(0), 'Moved or expired');
    $tmux('send-keys', '-t', $live, '-X', 'begin-selection');
    $check(!$editor::abandoned($editor->scrolled()), 'Selection anchor is protected');
    $tmux('send-keys', '-t', $live, '-X', 'cursor-left');
    $selection = $editor->scrolled();
    $check(!$editor->resumeHistory($until) && !$editor::abandoned($editor->scrolled()), 'Selection preserved: '.$selection);
    $tmux('send-keys', '-t', $live, '-X', 'clear-selection');
    $tmux('set-window-option', '-t', $live, 'synchronize-panes', 'on');
    $check(!$editor->resumeHistory($until) && $editor->liveFrame() !== null, 'A synchronized window stays readable only');
    $tmux('set-window-option', '-t', $live, 'synchronize-panes', 'off');
    $check($editor->resumeHistory($until) && !$editor->resumeHistory($until), 'Exactly one return');
    $check($editor->current() && str_contains($editor->frame()[0] ?? '', 'Ready'),
        'The same client resumes by itself');
    $tmux('copy-mode', '-t', $live);
    $tmux('respawn-pane', '-k', '-t', $live, 'exec '.escapeshellarg($agent)." -n -r 'sleep(60);'");
    usleep(300000);
    $check(!$paused->attached() && !$editor->current() && $editor->frame() === null && $editor->liveFrame() === null, 'A replacement never resumes');
    try {
        $editor->publisherProcess();
        throw new LogicException('A replaced client was identified');
    } catch (InvalidArgumentException) {
    }
    unset($editor);
    $tmux('kill-server');
    $running = false;
    usleep(150000);
    $check($bound->snapshot() === null, 'Stopped server');
    $replacement = $start();
    $running = true;
    $check($replacement === $target && $bound->snapshot() === null, 'Reused coordinates are not continuity');
    try {
        $session->observe();
        throw new LogicException('Expected simulated close failure');
    } catch (RuntimeException $error) {
        $check($error->getMessage() === 'Lost close receipt', 'Close receipt lost');
    }
    $check(!$session->observe() && !$session->observe() && count($host->calls) === 2
        && $host->calls[1] === ['instance' => $host->calls[0]['instance'], 'contact_point_id' => $session->contact],
        'Retire exactly the registered instance without following a reused pane');
    echo "Isolated tmux checks passed.\n";
} finally {
    if ($running) {
        $tmux('kill-server');
    }
    if (file_exists($socket)) {
        unlink($socket);
    }
    if (file_exists($directory.'/codex')) {
        unlink($directory.'/codex');
    }
    if (isset($logPath) && file_exists($logPath)) unlink($logPath);
    rmdir($directory);
}

$parent = (string) Uuid::v7();
$child = (string) Uuid::v7();
$base = sys_get_temp_dir().'/rollout-test-';
$root = $base.$parent.'.jsonl';
$other = $base.$child.'.jsonl';
$write = static function (string $id) use ($child, $other): void {
    file_put_contents($other, json_encode(['type'=>'session_meta','payload'=>['id'=>$child,
        'source'=>['subagent'=>['thread_spawn'=>['depth'=>1,'parent_thread_id'=>$id]]]]])."\n");
};
try {
    touch($root);
    $write($parent);
    $match = Sowapps\SoHub\Link\CodexLogs::matches(...);
    $check($match($root,$parent,[$root,$other]), 'Allow an identified child');
    $check(!$match($root,$parent,[$other]), 'Require the original root');
    $write((string) Uuid::v7());
    $check(!$match($root,$parent,[$root,$other]), 'Reject another root');
    $observe = Sowapps\SoHub\Link\CodexLogs::observe(...);
    $check($observe($root,$parent,[$root,$other]) === false, 'Another root is a definitive refusal');
    file_put_contents($other, 'incomplete');
    $check(!$match($root,$parent,[$root,$other]), 'Reject incomplete child metadata');
    $check($observe($root,$parent,[$root,$other]) === null, 'A partial child header can finish');
    $check($observe($root,$parent,[$other]) === false, 'A partial child cannot excuse a missing parent');
    $write($parent);
    $check($observe($root,$parent,[$root,$other]) === true, 'Require the full matching child header');
} finally {
    unlink($root);
    unlink($other);
}
