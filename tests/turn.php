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
foreach ([[$end], [$start, $other], [$start, $draft], [$start, $input, $input],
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
