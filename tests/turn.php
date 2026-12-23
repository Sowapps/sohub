<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Link\{AgentClient, ClientTurn};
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
