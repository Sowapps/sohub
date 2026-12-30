<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Link\{AgentClient, DeliveryEvidence, ImageTransport, MachineLink, ReceptionTarget,
    SubmissionRequest, TerminalEnvelope, TerminalReception};
use Symfony\Component\Uid\Uuid;

require_once __DIR__.'/terminal-batch.php';

function expectReception(bool $result, string $reason): void
{
    if (!$result) throw new LogicException($reason);
}

$contact = (string) Uuid::v7();
$instance = (string) Uuid::v7();
$batch = terminalBatch($contact, $instance);
$code = "```php\necho 12;\n```";
$batch['result']['following'][0]['content']['text'] = $code;
$one = $batch;
unset($one['result']['following']);
$image = new class implements ImageTransport {
    public function image(string $id, string $attempt): array { return ['png', 'fixture']; }
};
$stored = [];
$broken = new class implements ImageTransport {
    public function image(string $id, string $attempt): array { throw new JsonException('Interrupted ticket'); }
};
$interrupted = new TerminalEnvelope(new TerminalReception([],true,true,true),$broken,AgentClient::Codex->literal(...),
    static fn () => throw new LogicException('Incomplete bytes reached storage.'));
try {
    $interrupted->prepare(SubmissionRequest::fromDispatch($batch, $batch['request_id'], batch: true));
    throw new LogicException('A broken image was submitted.');
} catch (Sowapps\SoHub\Link\LinkUnavailable $error) {
    expectReception($error->getPrevious() instanceof JsonException, 'Expected a deferrable staging failure.');
}
$render = static function (array $payload, array $settings, bool $paired=true) use (&$stored, $image): ?array {
    $stored = [];
    $receiver = new TerminalReception($settings, $paired, true, true);
    $envelope = new TerminalEnvelope($receiver, $image, AgentClient::Codex->literal(...),
        static function (string $extension, string $bytes) use (&$stored): string {
            $stored[$extension] = $bytes;
            return '/private/example.'.$extension;
        });
    $request = SubmissionRequest::fromDispatch($payload, $payload['request_id'], batch: true);
    return $envelope->prepare($request);
};
[$input, $pointer] = $render($batch, ['text'=>'inline','code'=>'file','image'=>'file']);
expectReception(str_contains($input->text, 'Part 1') && !str_contains($input->text, 'echo 12')
    && $stored === ['txt'=>$code, 'png'=>'fixture'] && !$pointer['read']
    && count($pointer['photos']) === 1, 'File contents leaked into mixed input or acquired a read receipt.');
expectReception(!$render($batch, ['code'=>'refuse']) && !$stored, 'Refusal split the native effect.');
expectReception(!$render($batch, ['image'=>'refuse']) && !$stored, 'Refused image persisted.');
[$input] = $render($batch, ['image'=>'inline']);
expectReception(str_contains($input->text, 'sohub_photo') && !$stored, 'Inline MCP photo created a file.');
expectReception(!$render($batch, ['image'=>'inline'], false), 'Unavailable tool was offered.');
[$input] = $render($one, ['text'=>'reference']);
expectReception(str_contains($input->text, 'sohub_message') && !$stored, 'Explicit reference leaked content.');
$one['result']['content']['text'] = '/cannot inject';
expectReception(!$render($one, ['text'=>'inline']), 'Command-like direct input accepted.');
[$input, $pointer] = $render($one, [], false);
expectReception($stored['txt'] === '/cannot inject' && !$pointer['read'], 'Legacy file behavior lost.');
$one['result']['content']['text'] = str_repeat('x', 980);
expectReception(!$render($one, ['text'=>'inline']), 'Forced direct input exceeded the native limit.');
[$input, $pointer] = $render($one, []);
expectReception(!$pointer['read'] && str_contains($input->text, 'sohub_message') && !$stored, 'Lost auto reference.');
$policy = new TerminalReception(['form_file'=>'inline'], true, false, false);
expectReception($policy->open('form_file', 65536) === 'inline' && $policy->open('form_file', 65537) === 'refuse',
    'Oversize direct attachment silently changed modes.');

// The common discovery path needs only a substituted capability, no tmux or delivery.
$target = new class implements DeliveryEvidence, ReceptionTarget {
    public ?array $selection = [];
    public function acknowledgement(): ?array { return null; }
    public function evidence(?array $ack, ?int $revision=null): void { throw new LogicException(); }
    public function configureReception(?array $selection): void { $this->selection = $selection; }
    public function reception(): TerminalReception { throw new LogicException(); }
};
$transport = new TerminalTransport();
$transport->dispatch = $batch['result'];
$transport->empty = true;
$machine = new MachineLink($transport, [$contact=>null], $target);
expectReception($target->selection === null, 'Unverified selection during startup.');
$machine->poll();
expectReception($target->selection['contact_point_id'] === $contact && $target->selection['instance'] === $instance,
    'Missing policy or wrong contact.');
echo "Terminal reception, mixed group, refusal, legacy delivery and discovery passed.\n";
