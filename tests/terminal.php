<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Link\{AgentClient, DeliveryTransport, LocalDelivery, SubmissionRequest, TmuxPane, TmuxPrompt, TmuxSession};
use Sowapps\SoHub\Protocol\Operation;
use Symfony\Component\Uid\Uuid;

require dirname(__DIR__).'/vendor/autoload.php';

[, $directory, $target, $name, $binary, $sample] = $argv;
$client = AgentClient::from($name);
$pane = TmuxPane::pin($directory.'/socket', $target);
$editor = $pane->editor($client, $binary, getenv('SOHUB_CODEX_BASH_CHILD') === '1');
try {
    $pane->editor($client, $binary, getenv('SOHUB_CODEX_BASH_CHILD') === '1');
    throw new LogicException('A second writer claimed the same agent');
} catch (InvalidArgumentException $expected) {
    if ($expected->getMessage() !== 'Cannot claim the agent process.') {
        throw $expected;
    }
}
$host = new class implements DeliveryTransport {
    public function exchange(Operation $operation, array $parameters): string
    {
        if ($operation !== Operation::Register) {
            throw new LogicException('Unexpected host operation');
        }
        return json_encode(['request_id' => $parameters['request_id'], 'result' => [
            'id' => (string) Uuid::v7(), 'contact_point_id' => (string) Uuid::v7(),
            'valid_until' => $parameters['input']['valid_until'], 'credential' => 'sample',
        ]], JSON_THROW_ON_ERROR);
    }
};
$session = TmuxSession::register($host, $pane, 'Temporary agent', gmdate('Y-m-d\TH:i:s\Z', time() + 120),
    static function () {});
$prompt = new TmuxPrompt($session, new Sowapps\SoHub\Link\NativeTranscript($editor, $argv[6]), steering: $name === 'codex');
mkdir($directory.'/ledger', 0700);
$driver = new LocalDelivery($directory.'/ledger', $session->contact, $session->instance, $prompt);
$make = static function (string $text, ?int $guideAt = null) use ($session): SubmissionRequest {
    $id = (string) Uuid::v4();
    return SubmissionRequest::fromDispatch(['request_id' => $id, 'result' => [
        'id' => (string) Uuid::v7(), 'revision' => 2, 'attempt_id' => (string) Uuid::v7(),
        'contact_point_id' => $session->contact, 'instance' => $session->instance,
        'message_id' => (string) Uuid::v7(), 'channel' => 'web', 'operation' => 'messages.send', 'version' => 1,
        'submit_before' => gmdate('Y-m-d\TH:i:s\Z', time() + 25),
        'content' => ['type' => 'text', 'version' => 1, 'text' => $text] + ($guideAt ? ['timing' => 'steer'] : []),
    ]], $id, $guideAt);
};
$pending = null;
while ($line = fgets(STDIN)) {
    if (trim($line) === 'state') {
        echo Sowapps\SoHub\Link\Activity::sample(new Sowapps\SoHub\Link\NativeTranscript($editor,$argv[6]))."\n";
        continue;
    }
    if (trim($line) === 'send') {
        clearstatcache();
        $offset = filesize($argv[6]);
    }
    if (trim($line) === 'recover') {
        $log = new Sowapps\SoHub\Link\NativeTranscript($editor, $argv[6]);
        $literal = $editor->literal($last);
        $pin = ['offset'=>$offset, 'message'=>$last->message, 'line'=>$literal, 'literal'=>hash('sha256', $literal)];
        $turn = $log->recover($pin);
        $prompt = new TmuxPrompt($session, $log, steering:true, recovered:$turn);
        $driver = new LocalDelivery($directory.'/ledger', $session->contact, $session->instance, $prompt);
        echo "resumed\n";
        continue;
    }
    if (trim($line) === 'drop') {
        try {
            $prompt->relay(static function (array $intent) use (&$pending) {
                $pending = $intent;
                throw new Sowapps\SoHub\Link\LinkUnavailable();
            });
            throw new LogicException('Expected a reply');
        } catch (Sowapps\SoHub\Link\LinkUnavailable) {
            echo "lost\n";
            continue;
        }
    }
    $result = match (trim($line)) {
        'answer' => $prompt->relay(static function (array $intent) use (&$original, &$expected, &$pending) {
            if ($intent['input']['in_reply_to'] !== $original || $intent['input']['content']['text'] !== $expected
                || ($pending !== null && $pending !== $intent)) {
                throw new LogicException('Wrong turn or reply');
            }
            $pending = null;
        }) ? 'sent' : 'waiting',
        'current' => $editor->current() ? 'yes' : 'no',
        'observe' => $session->observe() ? 'active' : 'retired',
        'ready' => $driver->supports($session->contact, $session->instance) ? 'yes' : 'no',
        'command' => $driver->submit($command = $make('/exit'))->value,
        'repeat-command' => $driver->supports($session->contact, $session->instance, $command->delivery) ? 'yes' : 'no',
        'oversize' => $driver->submit($make(str_repeat('a', 1024)))->value,
        'long' => $driver->submit($last = $make($argv[7]))->value,
        'race' => $driver->submit($last = $make('Racing draft '.str_repeat('more words ', 56).'end'))->value,
        'stale' => $driver->submit($make('Earlier work', time()-60))->value,
        'guide' => $driver->submit($last = $make('Please review', time()))->value,
        'send' => $driver->submit($last = $make($sample))->value,
        'replay' => $driver->submit($last)->value,
    };
    if ($result === 'transmitted' && trim($line) !== 'replay') {
        $expected = match (trim($line)) {
            'long' => "Second answer\nWith another line.", 'guide' => 'Guided result', default => 'Echo local 42',
        };
        $original = $last->message;
    }
    echo $result, "\n";
}
