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
$editor = $pane->editor($client, $binary);
try {
    $pane->editor($client, $binary);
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
$prompt = new TmuxPrompt($session, new Sowapps\SoHub\Link\NativeTranscript($editor, $argv[6]));
mkdir($directory.'/ledger', 0700);
$driver = new LocalDelivery($directory.'/ledger', $session->contact, $session->instance, $prompt);
$make = static function (string $text) use ($session): SubmissionRequest {
    $id = (string) Uuid::v4();
    return SubmissionRequest::fromDispatch(['request_id' => $id, 'result' => [
        'id' => (string) Uuid::v7(), 'revision' => 2, 'attempt_id' => (string) Uuid::v7(),
        'contact_point_id' => $session->contact, 'instance' => $session->instance,
        'message_id' => (string) Uuid::v7(), 'channel' => 'web', 'operation' => 'messages.send', 'version' => 1,
        'submit_before' => gmdate('Y-m-d\TH:i:s\Z', time() + 25),
        'content' => ['type' => 'text', 'version' => 1, 'text' => $text],
    ]], $id);
};
while ($line = fgets(STDIN)) {
    $result = match (trim($line)) {
        'answer' => $prompt->relay(static function (array $intent) use (&$original) {
            if ($intent['input']['in_reply_to'] !== $original || $intent['input']['content']['text'] !== 'Echo local 42') {
                throw new LogicException('Wrong turn or reply');
            }
        }) ? 'sent' : 'waiting',
        'observe' => $session->observe() ? 'active' : 'retired',
        'ready' => $driver->supports($session->contact, $session->instance) ? 'yes' : 'no',
        'command' => $driver->submit($command = $make('/exit'))->value,
        'repeat-command' => $driver->supports($session->contact, $session->instance, $command->delivery) ? 'yes' : 'no',
        'send' => $driver->submit($last = $make($sample))->value,
        'replay' => $driver->submit($last)->value,
    };
    if (trim($line) === 'send' && $result === 'transmitted') {
        $original = $last->message;
    }
    echo $result, "\n";
}
