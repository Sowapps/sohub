<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Link\{AgentClient, ClientTurn, CodexQueue};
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
foreach ([[$start, $input, $foreignEnd], [$start, $foreignInput], [$end], [$start, $other], [$start, $draft], [$start, $input, $input],
    [$start, $input, $start], [$start, $input, $wrong], [$start, $input, $event('turn_aborted', [])]] as $events) {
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
$mixed = clone $turn;
$local = $draft;
$local['payload']['item']['content'][] = ['type'=>'image'];
$private = clone $turn;
foreach ([$start,$input,$local] as $entry) $private->append($entry);
$next = new ClientTurn((string) Uuid::v7(), AgentClient::Codex, $thread, 'queued');
if ($private->acceptsGuidance($id) || CodexQueue::remaining([$private,$next],$id) !== ['queued']
    || CodexQueue::remaining([$private,$next],(string) Uuid::v7()) !== null) {
    throw new LogicException('Private root cannot accept guidance or block its independent queue');
}
foreach ([$start,$input,$local,$end] as $entry) {
    $mixed->append($entry);
}
if (!$mixed->superseded() || $mixed->answer() !== null || $mixed->acceptsGuidance($id)) {
    throw new LogicException('Local input changed the audience of a phone reply');
}
foreach ([$start, $input, $event('agent_message', ['message' => 'intermediate'])] as $entry) {
    $turn->append($entry);
}
if (!$turn->received() || $turn->answer() !== null) {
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

$prior = (string) Uuid::v7();
$waiting = new ClientTurn((string) Uuid::v7(), AgentClient::Codex, $thread, 'fixture', after: $prior);
$priorEnd = $event('task_complete', ['turn_id' => $prior, 'root_turn_id' => $prior, 'last_agent_message' => 'private']);
foreach ([[$end], [$start], [$priorEnd, $start, $draft]] as $events) {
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
