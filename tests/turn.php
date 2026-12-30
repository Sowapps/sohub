<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Link\{AgentClient, ClientTurn, CodexQueue, Submission};
use Symfony\Component\Uid\Uuid;

require dirname(__DIR__).'/vendor/autoload.php';

$thread = (string) Uuid::v7();
$id = (string) Uuid::v7();
$turn = new ClientTurn((string) Uuid::v7(), AgentClient::Codex, $thread, 'fixture');
$event = static fn (string $type, array $fields) => ['type' => 'event_msg',
    'payload' => $fields + ['type' => $type, 'turn_id' => $id, 'root_turn_id' => $id]];
$start = $event('task_started', []);
$input = $event('item_completed', ['thread_id' => $thread, 'item' => [
    'type' => 'UserMessage', 'content' => [['type' => 'text', 'text' => 'fixture']]]]);
$end = $event('task_complete', ['last_agent_message' => 'final']);
$idleTail = new ReflectionMethod(\Sowapps\SoHub\Link\NativeTranscript::class, 'idleTail');
$interrupted = $event('turn_aborted', ['reason'=>'interrupted']);
$idleAfter = static function (...$events) use ($idleTail, $thread) {
    $stream = fopen('php://temp','w+b');
    $text = implode("\n", array_map(json_encode(...), $events))."\n";
    fwrite($stream,$text);
    $offset = max(0,strlen($text)-2097152);
    return $idleTail->invoke(null,substr($text,$offset),$offset,$thread,$stream);
};
$newer = (string) Uuid::v7();
$nextRoot = $event('task_started', ['turn_id'=>$newer,'root_turn_id'=>$newer]);
if ($idleAfter($start, $input, $nextRoot, $interrupted) || $idleAfter($interrupted)
    || $idleAfter($start, $end, $interrupted)) throw new RuntimeException('Stale interruption');
$large = ['type'=>'response_item','payload'=>str_repeat('a',1100000)];
if (!$idleAfter($start, $large, $large, $interrupted)) throw new RuntimeException('Long interruption');
if (!$idleAfter($start, $input, $interrupted) || !$idleAfter($end)) throw new RuntimeException('Ended root still busy');
foreach ([$start, $input, $event('turn_aborted', []), $event('task_aborted', ['reason'=>'interrupted']),
    $event('turn_aborted', ['reason'=>'interrupted', 'root_turn_id'=>(string) Uuid::v7()]),
    $event('turn_aborted', ['reason'=>'interrupted', 'thread_id'=>(string) Uuid::v7()]),
    $event('turn_aborted', ['reason'=>'replaced'])] as $unsafe) {
    if ($idleAfter($interrupted, $unsafe)) throw new RuntimeException('Unproven idle state');
}
$other = $input;
$other['payload']['thread_id'] = (string) Uuid::v7();
$draft = $input;
$draft['payload']['item']['content'][0]['text'] .= 'local';
$wrong = $end;
$wrong['payload']['turn_id'] = (string) Uuid::v7();
$foreignEnd = $end;
$foreignEnd['payload']['thread_id'] = (string) Uuid::v7();
$foreignInput = $input;
$foreignInput['payload']['root_turn_id'] = (string) Uuid::v7();
// An abort settles an input only when it names exactly the received root.
$abortConflicts = [];
foreach (['turn_aborted', 'task_aborted'] as $type) {
    $abort = $event($type, []);
    $unnamed = $rootless = $foreignAbort = $abort;
    unset($unnamed['payload']['turn_id'], $rootless['payload']['root_turn_id']);
    $foreignAbort['payload']['thread_id'] = (string) Uuid::v7();
    foreach ([$unnamed, $rootless, $foreignAbort, $event($type, ['turn_id' => (string) Uuid::v7()]),
        $event($type, ['root_turn_id' => (string) Uuid::v7()])] as $conflict) {
        $abortConflicts[] = [$start, $input, $conflict];
        $abortConflicts[] = [$start, $input, $draft, $conflict];
    }
    // Without a receipt, even an exact root proves nothing about this input.
    $abortConflicts[] = [$abort];
    $abortConflicts[] = [$start, $abort];
}
foreach ([[$start, $input, $foreignEnd], [$start, $foreignInput], [$end], [$start, $other], [$start, $draft], [$start, $input, $input],
    [$start, $input, $start], [$start, $input, $wrong], ...$abortConflicts] as $events) {
    $reader = clone $turn;
    try {
        foreach ($events as $entry) {
            $reader->append($entry);
        }
        throw new LogicException('Ambiguous turn accepted');
    } catch (UnexpectedValueException) {
        if ($reader->answer() !== null) {
            throw new LogicException('Conflicting output leaked');
        }
    }
}
foreach (['', " \t", "answer\r\n", str_repeat('x', 16385), []] as $invalid) {
    $missing = clone $turn;
    foreach ([$start, $input, $event('task_complete', ['last_agent_message'=>$invalid]), $end] as $entry) {
        $missing->append($entry);
    }
    if (!$missing->complete() || !$missing->superseded() || $missing->answer() !== null) {
        throw new LogicException('An invalid answer cannot stall or borrow the next answer.');
    }
}
$local = $draft;
$local['payload']['item']['content'][] = ['type'=>'image'];
// The exact abort ends the wait without an answer, also after local input. A later record changes nothing.
foreach (['turn_aborted', 'task_aborted'] as $type) {
    foreach ([[$start, $input], [$start, $input, $local]] as $events) {
        $reader = clone $turn;
        foreach ([...$events, $event($type, []), $end] as $entry) {
            $reader->append($entry);
        }
        if (!$reader->complete() || !$reader->superseded() || $reader->answer() !== null || $reader->acceptsGuidance($id)
            || $reader->waitingAfter($id) || $reader->requiresFollowUp()) {
            throw new LogicException('Matched abort did not settle its input silently');
        }
    }
}
// The queued successor reads its own receipt and answer on the next root.
$aborted = clone $turn;
foreach ([$start, $input, $event('turn_aborted', [])] as $entry) {
    $aborted->append($entry);
}
$successor = new ClientTurn((string) Uuid::v7(), AgentClient::Codex, $thread, 'queued');
$nextRoot = (string) Uuid::v7();
$ids = ['turn_id' => $nextRoot, 'root_turn_id' => $nextRoot];
$successor->append($event('task_started', $ids));
$successor->append($event('item_completed', $ids + ['thread_id' => $thread, 'item' => [
    'type' => 'UserMessage', 'content' => [['type' => 'text', 'text' => 'queued']]]]));
if (!$successor->received() || $successor->complete() || !$successor->acceptsGuidance($nextRoot)
    || CodexQueue::remaining([$aborted, $successor], $id) !== null) {
    throw new LogicException('Queued successor not followed after an interruption');
}
$successor->append($event('task_complete', $ids + ['last_agent_message' => 'next']));
if ($successor->answer() !== 'next' || $aborted->answer() !== null) {
    throw new LogicException('Answer misdirected after an interruption');
}
$mixed = clone $turn;
$private = clone $turn;
foreach ([$start,$input,$local] as $entry) $private->append($entry);
$next = new ClientTurn((string) Uuid::v7(), AgentClient::Codex, $thread, 'queued');
$photos = new ClientTurn((string) Uuid::v7(), AgentClient::Codex, $thread, 'photos');
if (!$private->requiresFollowUp() || $private->acceptsGuidance($id) || $next->requiresFollowUp()
    || CodexQueue::remaining([$private,$next],$id) !== ['queued']
    || CodexQueue::remaining([$private,$next,$photos],$id) !== ['queued','photos']
    || CodexQueue::remaining([$private,$next,$photos],(string) Uuid::v7()) !== null) {
    throw new LogicException('Private root cannot accept guidance or block its independent queue');
}
foreach ([$start,$input,$local,$end] as $entry) {
    $mixed->append($entry);
}
if (!$mixed->superseded() || $mixed->answer() !== null || $mixed->acceptsGuidance($id) || $mixed->requiresFollowUp()) {
    throw new LogicException('Local input changed the audience of a phone reply');
}
foreach ([$start, $input, $event('agent_message', ['message' => 'intermediate'])] as $entry) {
    $turn->append($entry);
}
if (!$turn->received() || $turn->answer() !== null || $turn->requiresFollowUp()) {
    throw new LogicException('Incorrect receipt');
}
$turn->append($end);
$turn->append($wrong);
if ($turn->answer() !== 'final') {
    throw new LogicException('Incorrect final reply');
}
echo "Turn correlation passed.\n";

$claude = new ClientTurn((string) Uuid::v7(), AgentClient::Claude, $thread, 'fixture');
$previous = null;
$append = static function (string $type, array $data = []) use ($thread, $claude, &$previous) {
    $id = (string) Uuid::v4();
    $claude->append($data + ['sessionId' => $thread, 'type' => $type, 'uuid' => $id,
        'parentUuid' => $previous, 'isSidechain' => false]);
    $previous = $id;
};
$user = ['message' => ['role' => 'user', 'content' => 'fixture']];
$append('user', $user);
$append('attachment');
$append('assistant', ['message' => ['role' => 'assistant', 'content' => [['type' => 'text', 'text' => 'progress']],
    'stop_reason' => 'tool_use']]);
$append('user', ['message' => ['role' => 'user', 'content' => [['type' => 'tool_result', 'content' => 'private']]]]);
$append('assistant', ['message' => ['role' => 'assistant', 'content' => [
    ['type' => 'thinking', 'thinking' => 'private'], ['type' => 'text', 'text' => 'done']], 'stop_reason' => 'end_turn']]);
if ($claude->answer() !== null || !$claude->received()) {
    throw new LogicException('Premature completion');
}
foreach ([$user, ['parentUuid' => null], ['isSidechain' => true], ['sessionId' => $id]] as $conflict) {
    try {
        (clone $claude)->append($conflict + ['type' => 'user', 'sessionId' => $thread, 'uuid' => (string) Uuid::v4(),
            'parentUuid' => $previous]);
        throw new LogicException('Unrelated record accepted');
    } catch (UnexpectedValueException) {
    }
}
$append('system', ['subtype' => 'turn_duration']);
if ($claude->answer() !== 'done') {
    throw new LogicException('Unexpected client output');
}
echo "Claude final text and isolation passed.\n";

// Tools run together: each result follows its own call. A compaction restarts the chain inside the same turn.
$row = static fn (string $type, ?string $parent, array $data = []) => $data + ['sessionId' => $thread, 'type' => $type,
    'uuid' => (string) Uuid::v4(), 'parentUuid' => $parent, 'isSidechain' => false];
$call = static fn (?string $parent) => $row('assistant', $parent, ['message' => ['role' => 'assistant',
    'content' => [['type' => 'tool_use']], 'stop_reason' => 'tool_use']]);
$result = static fn (?string $parent) => $row('user', $parent, ['message' => ['role' => 'user', 'content' => [['type' => 'tool_result']]]]);
$open = $row('user', null, $user);
$one = $call($open['uuid']);
$two = $call($one['uuid']);
$early = $result($one['uuid']);
$late = $result($two['uuid']);
$cut = $row('system', null, ['subtype' => 'compact_boundary', 'logicalParentUuid' => $late['uuid']]);
$summary = $row('user', $cut['uuid'], ['isCompactSummary' => true, 'message' => ['role' => 'user', 'content' => 'private summary']]);
$done = $row('assistant', $summary['uuid'], ['message' => ['role' => 'assistant', 'content' => [['type' => 'text', 'text' => 'both']],
    'stop_reason' => 'end_turn']]);
$parallel = new ClientTurn((string) Uuid::v7(), AgentClient::Claude, $thread, 'fixture');
foreach ([$open, $one, $two, $early, $late] as $entry) $parallel->append($entry);
foreach ([['logicalParentUuid' => (string) Uuid::v4()] + $cut, $result((string) Uuid::v4()), $row('user', $late['uuid'], $user)] as $foreign) {
    try {
        (clone $parallel)->append($foreign);
        throw new LogicException('Foreign record accepted');
    } catch (UnexpectedValueException) {
    }
}
foreach ([$cut, $summary, $done, $row('system', $done['uuid'], ['subtype' => 'turn_duration'])] as $entry) $parallel->append($entry);
if ($parallel->answer() !== 'both') throw new LogicException('Reply lost after parallel tools or compaction');
echo "Parallel tools and compaction inside a turn passed.\n";

$prior = (string) Uuid::v7();
$waiting = new ClientTurn((string) Uuid::v7(), AgentClient::Codex, $thread, 'fixture', after: $prior);
$priorEnd = $event('task_complete', ['turn_id' => $prior, 'root_turn_id' => $prior, 'last_agent_message' => 'private']);
$priorAbort = $event('turn_aborted', ['turn_id' => $prior, 'root_turn_id' => $prior]);
$interrupted = clone $waiting;
foreach ([$priorAbort, $start, $input, $end] as $entry) $interrupted->append($entry);
if ($interrupted->answer() !== 'final') throw new LogicException('Queued input lost after a local abort.');
foreach ([[$end], [$start], [$event('turn_aborted', [])], [$priorEnd, $start, $draft]] as $events) {
    $reader = clone $waiting;
    try {
        foreach ($events as $entry) {
            $reader->append($entry);
        }
        throw new LogicException('Conflicting queued turn accepted');
    } catch (UnexpectedValueException) {
        if ($reader->answer() !== null) {
            throw new LogicException('Private completion exposed to queued sender');
        }
    }
}
$waiting->append($priorEnd);
if ($waiting->received() || $waiting->complete() || $waiting->answer() !== null) {
    throw new LogicException('Prior root completed a queued input');
}
foreach ([$start, $input, $end] as $entry) {
    $waiting->append($entry);
}
if ($waiting->answer() !== 'final' || !$mixed->complete()) {
    throw new LogicException('Queued completion failed');
}
$queue = ['• Queued follow-up inputs', '  ↳ first /tmp/sohub-', '    abc.png', '  ↳ second',
    '    shift+← edit last queued message'];
$boundary = static fn ($expected) => Sowapps\SoHub\Link\CodexQueue::boundary($queue, count($queue), $expected);
if ($boundary(['first /tmp/sohub-abc.png', 'second']) !== 0 || $boundary([]) !== null
    || $boundary(['first /tmp/sohub-abc.png']) !== null || $boundary(['second', 'first /tmp/sohub-abc.png']) !== null
    || $boundary(['first /tmp/sohub-abc.png', 'other']) !== null) {
    throw new LogicException('Foreign or reordered follow-up accepted');
}
echo "Codex native queue and private turn boundary passed.\n";

// A is running, B is queued and C is submitted while A finishes.
// Only a matching receipt of B on the new root may shorten the expected list.
$a = new ClientTurn((string) Uuid::v7(), AgentClient::Codex, $thread, 'fixture');
$a->append($start);
$a->append($input);
$b = new ClientTurn((string) Uuid::v7(), AgentClient::Codex, $thread, 'second');
$c = new ClientTurn((string) Uuid::v7(), AgentClient::Codex, $thread, 'third');
$batch = [$a,$b,$c];
if (CodexQueue::remaining($batch, $id) !== ['second','third']) throw new LogicException('Missing queue head');
$a->append($end);
if (CodexQueue::remaining($batch, $id) !== null) throw new LogicException('Unproven transition');
$new = (string) Uuid::v7();
$next = ['turn_id'=>$new, 'root_turn_id'=>$new];
$b->append($event('task_started',$next));
if (CodexQueue::remaining($batch, $new) !== null) throw new LogicException('Missing receipt');
$b->append($event('item_completed',$next+['thread_id'=>$thread, 'item'=>[
    'type'=>'UserMessage', 'content'=>[['type'=>'text','text'=>'second']]]]));
if (CodexQueue::remaining($batch, $new) !== ['third'] || CodexQueue::remaining($batch, $id) !== null
    || CodexQueue::remaining($batch, $prior) !== null || $a->answer() !== 'final') {
    throw new LogicException('Advanced queue did not require the exact root and prior completion');
}
echo "Codex queue transition during transmission passed.\n";

$samples = 0;
$reports = [];
$dialog = null;
$failure = null;
$activity = new Sowapps\SoHub\Link\ActivityReporter(
    static function (&$value) use (&$samples, &$dialog): string {
        ++$samples;
        $value = $dialog;
        return $dialog === null ? 'working' : 'permission';
    },
    static function ($state, $incident) use (&$reports, &$failure): void {
        $reports[] = [$state, $incident];
        if ($failure) throw $failure;
    }
);
for ($n = 0; $n < 20; ++$n) $activity->tick(100, 2);
if ($samples !== 1 || count($reports) !== 1) throw new LogicException('Burst oversampled');
$activity->tick(106, 2);
$activity->tick(107, 2);
if (count($reports) !== 2) throw new LogicException('Two-host cadence');
$dialog = 'first';
$failure = new Sowapps\SoHub\Link\LinkThrottled(9);
$activity->tick(108, 2);
$activity->tick(116, 2);
$failure = null;
$activity->tick(117, 2);
if (count($reports) !== 4 || !$reports[2][1] || $reports[2] !== $reports[3]) throw new LogicException('Lost incident');
$dialog = 'second';
$failure = new RuntimeException();
$activity->tick(118, 1);
$activity->tick(119, 1);
$failure = $dialog = null;
$activity->tick(120, 1);
$activity->tick(124, 1);
$activity->tick(125, 1);
if (count($reports) !== 7 || $reports[4][1] === $reports[3][1] || $reports[5] !== ['working',null]
    || $reports[6] !== $reports[5]) throw new LogicException('Stale or repeated incident');
echo "Advisory sampling, throttling and incident recovery passed.\n";

// Long turns: find a root older than the 32 MiB tail by bounded backward windows.
$filler = '{"type":"response_item","payload":"'.str_repeat('a', 1048000)."\"}\n";
$row = static fn (array $entry): string => json_encode($entry)."\n";
$begin = static fn (string $root, string $trigger = 'user') => $row(['type' => 'event_msg', 'payload' => [
    'type' => 'task_started', 'turn_id' => $root, 'root_turn_id' => $root,
    'turn_attribution' => ['turn_trigger' => $trigger], 'started_at' => 1000]]);
$receipt = static fn (string $root) => $row(['type' => 'event_msg', 'payload' => [
    'type' => 'item_completed', 'turn_id' => $root, 'root_turn_id' => $root, 'thread_id' => $thread,
    'item' => ['type' => 'UserMessage', 'content' => [['type' => 'text', 'text' => 'local']]]]]);
$scan = static function (string $content, int $fillerMiB, ?string $suffix = null) use ($filler, $thread) {
    $file = tempnam(sys_get_temp_dir(), 'sohub-tail');
    $stream = fopen($file, 'w+b');
    fwrite($stream, $content);
    for ($i = 0; $i < $fillerMiB; ++$i) {
        fwrite($stream, $filler);
    }
    fwrite($stream, $suffix ?? '');
    fflush($stream);
    $bound = Closure::bind(static function ($stream) use ($thread) {
        $log = (new ReflectionClass(Sowapps\SoHub\Link\NativeTranscript::class))->newInstanceWithoutConstructor();
        $log->stream = $stream;
        $log->thread = $thread;
        $first = $log->scanRoot();
        $probe = $log->probe;
        $again = $log->scanRoot();
        return [$first, $log->root, $log->seen, $log->started, $again && $probe === $log->probe];
    }, null, Sowapps\SoHub\Link\NativeTranscript::class);
    try {
        return $bound($stream);
    } finally {
        fclose($stream);
        unlink($file);
    }
};
$long = (string) Uuid::v7();
$head = $begin($long).$receipt($long);
// A compaction crosses the old 2 MiB limit. It must not impersonate a receipt
// or end the root, in either a forward read or a backwards recovery scan.
$compact = $row(['type'=>'compacted','payload'=>['message'=>str_repeat('a',2102439),
    'replacement_history'=>[$event('task_complete', [])]]]);
foreach ([0,40] as $padding) {
    if ($scan($begin($long).$compact.$receipt($long), $padding) !== [true,$long,true,1000,true]) {
        throw new LogicException('Compaction hid an active Codex turn');
    }
}
if ($scan($head, 0, rtrim($compact))[0] || $scan($head, 0, str_replace('compacted','response_item',$compact))[0]) {
    throw new LogicException('Incomplete compaction or oversized non-compaction accepted');
}
foreach ([[str_repeat('x', 2102439)], ['message'=>str_repeat('x',2102439),'replacement_history'=>'invalid'],
          ['message'=>str_repeat('x',4194304)]] as $invalid) {
    if ($scan($head, 0, $row(['type'=>'compacted','payload'=>$invalid]))[0]) {
        throw new LogicException('Invalid or over-limit compaction accepted');
    }
}
unset($compact);
// Root 40 MiB behind EOF is recovered and verified forward, without rescanning on the next poll.
if (($found = $scan($head, 40)) !== [true, $long, true, 1000, true]) {
    throw new LogicException('Long root not recovered: '.json_encode($found));
}
// The same distance after a completion or an abort is never a running turn.
foreach (['task_complete', 'turn_aborted'] as $type) {
    $closed = $row(['type' => 'event_msg', 'payload' => ['type' => $type, 'turn_id' => $long, 'root_turn_id' => $long]]);
    if (($found = $scan($head.$closed, 40))[0] !== true || $found[1] !== null) {
        throw new LogicException('Closed long root accepted');
    }
}
// Another thread or a non-user root resets the state. Malformed or unterminated history is refused.
$foreign = $row(['type' => 'event_msg', 'payload' => ['type' => 'agent_message', 'thread_id' => (string) Uuid::v7()]]);
if (($found = $scan($head, 40, $foreign))[0] !== true || $found[1] !== null) {
    throw new LogicException('Foreign thread accepted');
}
if (($found = $scan($begin($long, 'automation').$receipt($long), 40))[1] !== null) {
    throw new LogicException('Non-user root accepted');
}
if ($scan($head, 40, '{"type":"event_msg","payload":{"type":"task_complete"')[0] !== false
    || $scan($head, 40, $row(['type' => 'event_msg', 'payload' => ['type' => 'task_complete']])."{broken task_started")[0] !== false) {
    throw new LogicException('Unterminated or malformed tail accepted');
}
if ($scan($head."{not json \"task_started\"}\n", 40)[0] !== false) {
    throw new LogicException('Malformed lifecycle line accepted');
}
// Beyond 256 MiB there is no proof, so there is no guess.
if (($found = $scan($head, 260))[0] !== false || $found[1] !== null) {
    throw new LogicException('Root beyond the reach accepted');
}
// A single oversized line in the search range is refused.
if ($scan($head.str_repeat('x', 3000000)."\n", 40)[0] !== false) {
    throw new LogicException('Oversized line accepted');
}
echo "Bounded long-turn observation passed.\n";

$editor = Sowapps\SoHub\Link\TmuxEditor::class;
$literal = $editor::bashLine($id, "what's next?");
$intro = $editor::introduce($literal,true,'/test/docs/agent.md');
if (substr_count($intro,"'") !== 2 || !str_ends_with($intro,"/test/docs/agent.md]'")
    || $literal !== $editor::introduce($literal,true,"/bad'/docs/agent.md")
    || strlen($editor::introduce(str_repeat('a',1000),false,'/test/docs/agent.md')) !== 1000) {
    throw new LogicException('Unsafe agent introduction');
}
echo "Onboarding envelope and long message fallback passed.\n";

$memory = fopen('php://temp', 'w+b');
$binding = ['contact','instance','recipient','thread',1,2];
$buffer = new Sowapps\SoHub\Link\TurnBuffer($memory,$binding);
$buffer->save(['position'=>1]);
$buffer->save(['position'=>2]);
$read = static fn () => (new Sowapps\SoHub\Link\TurnBuffer($memory,$binding))->read();
if ($read() !== ['position'=>2]) throw new RuntimeException('Missing latest position.');
fseek($memory,73);
fwrite($memory,'?');
if ($read() !== ['position'=>1]) throw new RuntimeException('Accepted a torn record.');
try {
    new Sowapps\SoHub\Link\TurnBuffer($memory,['other']);
    throw new LogicException('Wrong owner read another stream.');
} catch (RuntimeException) {}
fclose($memory);
echo "Turn buffer interrupted update and changed owner passed.\n";

// A withheld notice survives a driver replacement until the hub has received it.
$memory = fopen('php://temp', 'w+b');
$buffer = new Sowapps\SoHub\Link\TurnBuffer($memory, $binding);
$state = ['ack'=>null, 'late'=>null, 'pending'=>[], 'files'=>[], 'intent'=>null, 'kept'=>[]];
$replace = static function () use ($buffer): Sowapps\SoHub\Link\TmuxPrompt {
    $prompt = (new ReflectionClass(Sowapps\SoHub\Link\TmuxPrompt::class))->newInstanceWithoutConstructor();
    $prompt->attach($buffer);
    return $prompt;
};
// A checkpoint of the previous version has no notice.
$buffer->save($state);
$prompt = $replace();
if ($prompt->milestones() !== []) throw new LogicException('Invented withheld notice');
$held = (string) Uuid::v7();
(function (string $held): void {
    $this->withheld = [$held => time() + 60];
})->bindTo($prompt, $prompt::class)($held);
$prompt->evidence(null);
$notice = ['withheld_message' => $held];
$prompt = $replace();
if ($prompt->milestones() !== $notice) throw new LogicException('Unsent withheld notice lost');
$prompt->reported([]);
$prompt->reported(['withheld_message' => (string) Uuid::v7()]);
if ($replace()->milestones() !== $notice) throw new LogicException('Unacknowledged withheld notice cleared');
$prompt->reported($notice);
if ($prompt->milestones() !== [] || $replace()->milestones() !== []) {
    throw new LogicException('Acknowledged withheld notice replayed');
}
$buffer->save(['withheld' => [$held => time() - 1]] + $state);
if ($replace()->milestones() !== []) throw new LogicException('Expired withheld notice restored');
fclose($memory);
echo "Withheld notice recovery and acknowledgement passed.\n";

// Guidance during a running turn. Record shapes come from Claude Code 2.1.358.
$guided = '[SoHub '.Uuid::v7().'] Check the version too';
$root = (string) Uuid::v4();
$record = static fn (string $type, array $data = []) => $data + ['sessionId' => $thread, 'type' => $type, 'uuid' => (string) Uuid::v4(), 'isSidechain' => false];
$note = static fn (string $text, string $mode = 'prompt') => $record('attachment', ['attachment' => ['type' => 'queued_command', 'prompt' => $text, 'commandMode' => $mode]]);
$say = static fn (string $text, string $stop) => $record('assistant', ['message' => ['role' => 'assistant', 'content' => [['type' => 'text', 'text' => $text]], 'stop_reason' => $stop]]);
$tool = $record('user', ['message' => ['role' => 'user', 'content' => [['type' => 'tool_result', 'content' => 'private']]]]);
$prompt = static fn (string $text) => $record('user', ['message' => ['role' => 'user', 'content' => $text]]);
$end = $record('system', ['subtype' => 'turn_duration']);
$play = static function (array $records, string $literal, ?string $running) use ($thread): ClientTurn {
    $turn = new ClientTurn((string) Uuid::v7(), AgentClient::Claude, $thread, $literal, $running);
    foreach ($records as $entry) {
        if ($turn->yields($entry)) break;
        if (!$turn->complete()) $turn->append($entry);
    }
    return $turn;
};
$must = static function (bool $ok, string $case): void {
    if (!$ok) throw new LogicException($case);
};
$joined = $play([$say('before', 'tool_use'), $tool, $note($guided), $say('working', 'tool_use'), $tool, $say('both done', 'end_turn'), $end], $guided, $root);
$must($joined->answer() === 'both done' && !$joined->superseded(), 'Guidance receives the final answer of the turn it joined');
$must($play([$say('early', 'end_turn'), $end], $guided, $root)->answer() === null, 'An answer given before the guidance is not attributed to it');
$must($play([$note('done', 'task-notification'), $note($guided), $note('result', 'task-notification'), $say('fine', 'end_turn'), $end], $guided, $root)->answer() === 'fine',
    'A background notice is not another person');
$private = $play([$note($guided), $note('typed on the computer'), $say('mixed', 'end_turn'), $end], $guided, $root);
$must($private->superseded() && $private->complete() && $private->answer() === null, 'Later local input keeps the mixed answer private');
$must($play([$say('first answer', 'end_turn'), $end, $prompt('something else')], $guided, $root)->superseded(), 'Guidance taken back on the computer gets no answer');
$op = static fn (string $kind, string $text) => ['sessionId' => $thread, 'type' => 'queue-operation', 'operation' => $kind, 'content' => $text];
$must($play([$op('enqueue', $guided), $op('popAll', $guided."\nlocal")], $guided, $root)->superseded(), 'Guidance taken back into the editor is settled at once');
$stop = $record('user', ['message' => ['role' => 'user', 'content' => [['type' => 'text', 'text' => '[Request interrupted by user for tool use]']]]]);
$broken = $play([$note($guided), $say('half', 'tool_use'), $stop], $guided, $root);
$must($broken->complete() && $broken->superseded() && $broken->answer() === null, 'An interrupted turn answers nobody and ends the wait');
$must($broken->worked() && !$play([$note($guided)], $guided, $root)->worked() && $play([$note($guided), $say('step', 'tool_use')], $guided, $root)->worked(),
    'Only an input without any activity can be settled by the screen');
$must($play([$note($guided), ['isCompactSummary' => true] + $prompt('Summary'), $say('kept', 'end_turn'), $end], $guided, $root)->answer() === 'kept',
    'A compaction summary is not another person');
$foreign = ['sessionId' => (string) Uuid::v4()];
$must(!$play([$foreign + $note($guided), ['isSidechain' => true] + $note($guided)], $guided, $root)->received(), 'Another conversation or a subagent proves nothing');

// The first phone message hands its turn over to the second, which reads its own receipt.
$firstInput = $prompt('[SoHub '.Uuid::v7().'] Start the task');
$chain = static fn (array $entry, array $parent) => ['parentUuid' => $parent['uuid']] + $entry;
$step = $chain($say('working', 'tool_use'), $firstInput);
$stopped = $play([$firstInput, $step, $chain($stop, $step)], $firstInput['message']['content'], null);
$must($stopped->complete() && $stopped->superseded() && $stopped->worked(), 'An ordinary phone task stopped on the computer is settled');
$first = $play([$firstInput, $step, $chain($tool, $step), $note($guided)], $firstInput['message']['content'], null);
$must($first->merged() && $first->complete() && $first->answer() === null && !$first->superseded(), 'The earlier message is settled without a second answer');
// The second message arrives while the client compacts its context, before any answer: an ordinary input of the same turn.
$must(Submission::Unknown->needsObservation(false, true), 'An uncertain Enter retains the second reader');
$must(Submission::Unknown->needsObservation(true, false), 'A staged input is still observed');
$must(!Submission::Deferred->needsObservation(false, true) && !Submission::Unknown->needsObservation(false, false)
    && !Submission::Transmitted->needsObservation(false, true), 'No invented receipt or second observer');
$late = $chain($prompt($guided), $firstInput);
$bound = $record('system', ['subtype' => 'compact_boundary', 'parentUuid' => null, 'logicalParentUuid' => $late['uuid']]);
$both = $chain($say('both answered', 'end_turn'), $bound);
$start = $play([$firstInput, $late], $firstInput['message']['content'], null);
$must($start->merged() && !$start->superseded(), 'A message that joins at the very start settles the earlier one');
$must($play([$late, $bound, $both, $chain($end, $both)], $guided, null)->answer() === 'both answered', 'The later message receives the single answer');
$must($play([$late, $bound, $both, $chain($end, $both)], $guided, $root)->answer() === 'both answered',
    'A delayed second receipt joins a running turn across compaction');
$whole = $chain($say('first done', 'end_turn'), $firstInput);
$must($play([$firstInput, $whole, $chain($prompt($guided), $whole)], $firstInput['message']['content'], null)->answer() === 'first done',
    'A complete answer without its end of turn stays with its own message');
$typed = $chain($note('typed at the terminal'), $late);
$mixed = $chain($say('mixed', 'end_turn'), $typed);
$own = $play([$late, $typed, $mixed, $chain($end, $mixed)], $guided, $root);
$must($own->superseded() && $own->complete() && $own->answer() === null, 'Local input keeps the mixed answer private there too');
// Without a tool boundary, the guidance starts the next turn and both messages are answered.
$own = $prompt($guided);
$reply = $chain($say('second answer', 'end_turn'), $own);
$next = $play([$own, $reply, $chain($end, $reply)], $guided, $root);
$must($next->answer() === 'second answer', 'Guidance that starts the next turn is answered there');
echo "Guidance during work, handover, local input and foreign records passed.\n";

// One oversized record must not freeze the detection of the running turn.
$path = tempnam(sys_get_temp_dir(), 'sohub-turn-');
$write = static function (array $entry) use ($path): void {
    file_put_contents($path, json_encode($entry, JSON_THROW_ON_ERROR)."\n", FILE_APPEND);
};
$reader = (new ReflectionClass(Sowapps\SoHub\Link\NativeTranscript::class))->newInstanceWithoutConstructor();
(function (string $path, string $thread): void {
    $this->file = $path;
    $this->thread = $thread;
    $this->stream = fopen($path, 'rb');
})->bindTo($reader, $reader::class)($path, $thread);
$working = static fn () => (fn () => $this->claudeTurn(time() + 5))->bindTo($reader, $reader::class)();
$typed = ['timestamp' => gmdate('c')] + $prompt('Long task');
$write($typed);
$must($working() === $typed['uuid'], 'The latest input is the running turn');
$write(['message' => ['role' => 'user', 'content' => [['type' => 'tool_result', 'content' => str_repeat('x', 3_000_000)]]]] + $tool);
$must($working() === $typed['uuid'], 'A huge tool result stays inside its turn');
$write($stop);
$must($working() === null, 'An interrupted turn is not running');
$write($typed);
$write(['message' => ['role' => 'user', 'content' => [['type' => 'image', 'data' => str_repeat('x', 3_000_000)]]]] + $typed);
$must($working() === null, 'An unreadable input leaves no assumed turn');
$write($typed);
$write($end);
$must($working() === null, 'A finished turn is not running');
unlink($path);
echo "Oversized records and interrupted turn detection passed.\n";
