<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Link\{DocumentReader, HostSession, LocalDelivery, LocalPublisher, NativeTranscript, SavedCaptureReader, SessionPublisher, Submission, SubmissionRequest, TmuxPrompt, TurnBuffer};

require_once __DIR__.'/terminal-batch.php';

switch (trim($line)) {
    case 'incoming-single':
    case 'incoming-interrupted':
    case 'incoming-group':
    case 'incoming-answer':
    case 'incoming-native':
        unset($publisher);
        $host->binding = ['contact_point_id'=>$session->contact, 'instance'=>$session->instance];
        $payload = terminalBatch($session->contact, $session->instance);
        $group = trim($line) === 'incoming-group';
        $formAnswer = trim($line) === 'incoming-answer';
        $native = trim($line) === 'incoming-native';
        if (!$group) unset($payload['result']['following']);
        if ($native) {
            $payload['result']['content']['images'] = array_map(
                static fn () => (string) Symfony\Component\Uid\Uuid::v7(), range(1,4));
            $long = $directory.'/'.str_repeat('folder', 32);
            mkdir($long, 0700);
            $setting = $directory.'/ledger.'.$session->contact.'.transfer';
            file_put_contents($setting, $long);
            chmod($setting, 0600);
        }
        // Distinct pages make a wrong cursor or a replay of the current turn observable.
        $payload['result']['content']['text'] = ($native || trim($line) === 'incoming-interrupted')
            ? implode(array_map(static fn ($letter) => str_repeat($letter, 4096), ['w','x','y','z'])) : str_repeat('x', 16384);
        if ($group) {
            $payload['result']['content']['text'] = "/private\n".str_repeat("é\t", 1362).'!';
            $payload['result']['following'][0]['content']['text'] = str_repeat('b', 4095).'🔔';
            $payload['result']['following'][0]['content']['documents'] = [[
                'id'=>(string) Symfony\Component\Uid\Uuid::v7(), 'name'=>'Étude.js', 'size'=>8,
            ]];
            $payload['result']['following'][0]['reply_context'] = [
                'id'=>(string) Symfony\Component\Uid\Uuid::v7(), 'excerpt'=>'Earlier question'];
        }
        if ($formAnswer) {
            $payload['result']['content'] = ['type'=>'text', 'version'=>1, 'text'=>'Priority: "High"',
                'answers'=>[['id'=>'priority','values'=>['High']]], 'timing'=>'steer'];
            $payload['result']['reply_context'] = ['id'=>(string) Symfony\Component\Uid\Uuid::v7(),
                'excerpt'=>'Pick a priority'];
        }
        $last = SubmissionRequest::fromDispatch($payload, $payload['request_id'], batch: true, batchReplies: true);
        $checkpoint = new TurnBuffer(fopen('php://temp','w+b'), [$session->instance]);
        $open = static fn (HostSession $session) => new TmuxPrompt($session, new NativeTranscript($editor, $argv[6]), $images,
            incomingMcp: true, transferLedger: $directory.'/ledger');
        $prompt = $open($session);
        $prompt->attach($checkpoint);
        $driver = new LocalDelivery($directory.'/ledger', $session->contact, $session->instance, $prompt);
        $submission = $driver->submit($last);
        if ($submission !== Submission::Transmitted) {
            throw new LogicException(trim($line).' cue submission was '.$submission->value);
        }
        if (!$formAnswer && isset($prompt->milestones()['started_message'])) {
            throw new LogicException(trim($line).' produced premature start evidence.');
        }
        $prompt->evidence(null);
        foreach ([$payload['result'], ...($payload['result']['following'] ?? [])] as $part) {
            $host->originals[$last->message][] = array_intersect_key($part,
                array_flip(['message_id','channel','content','attempt_id','reply_context']));
            foreach ($part['content']['images'] ?? [] as $image) {
                $images->originals[$image] = [$part['attempt_id'], $part['message_id']];
            }
        }
        if ($native && count(glob($long.'/sohub-*.png')) !== 4) throw new LogicException('Expected four private images.');
        // The anonymous checkpoint must survive a driver replacement before the tool call.
        $prompt->preserve();
        $pin = ['deadline'=>$sessionDeadline, 'contact'=>$session->contact, 'instance'=>$session->instance,
            'recipient'=>$session->recipient];
        $session = HostSession::resume($host, $pane, $pin, $sessionDeadline);
        $session->supervised();
        $host->revoked = true;
        try {
            $session->verifyContact();
            throw new LogicException('A revoked pairing resumed.');
        } catch (RuntimeException $error) {
            if ($error->getMessage() !== 'Revoked fixture.') throw $error;
        }
        $host->revoked = false;
        $session->verifyContact();
        $prompt = $open($session);
        $prompt->attach($checkpoint);
        $driver = new LocalDelivery($directory.'/ledger', $session->contact, $session->instance, $prompt);
        $prompt->relay(static fn () => throw new LogicException('Early reply.'));
        $catalogue = new class($last->following[0] ?? null) implements SessionPublisher, SavedCaptureReader, DocumentReader {
            public function __construct(private ?SubmissionRequest $member) {}
            public function document(string $id, string $message): array
            {
                if ($this->member?->message !== $message || $this->member->documents[0]->id !== $id) throw new LogicException();
                $bytes = "data\0raw";
                return ['name'=>'Étude.js', 'media'=>'application/octet-stream',
                    'digest'=>hash('sha256', $bytes), 'bytes'=>$bytes];
            }
            public array $pending = [];
            public function publish(string $id, string $expires, string $text, ?array $form=null, ?string $reply=null,
                ?bool $caption=null, array $images=[], ?stdClass $actions=null, ?stdClass $operation=null): never
            { throw new LogicException(); }
            public function resolve(stdClass $args): never { throw new LogicException(); }
            public function peers(stdClass $args, bool $write): never { throw new LogicException(); }
            public function savedCapture(string $request, ?string $image): array
            {
                if (!isset($this->pending[$request])) {
                    $this->pending[$request] = true;
                    return ['status'=>'pending'];
                }
                if (!$image) return ['status'=>'ready','items'=>[['id'=>'909ab3a4-20a0-4b56-a583-7783e8842048','at'=>1787000000000]]];
                if ($image !== '909ab3a4-20a0-4b56-a583-7783e8842048') throw new LogicException();
                return ['status'=>'ready','data'=>base64_encode(file_get_contents(dirname(__DIR__).'/web/icon-192.png'))];
            }
        };
        $journal = new Sowapps\SoHub\Link\LocalPermissionJournal($directory.'/ledger', $session->contact,
            $session->instance, $editor->client, (new NativeTranscript($editor,$argv[6]))->threadKey());
        if ($native || trim($line)==='incoming-interrupted') {
            $audit = new Sowapps\SoHub\Link\PermissionTrace((string) Symfony\Component\Uid\Uuid::v4(), $journal->record(...));
            $audit->claim(2,(string) Symfony\Component\Uid\Uuid::v4());
            $audit->note(Sowapps\SoHub\Link\PermissionEvent::SignalAttempt,2);
            $audit->note(Sowapps\SoHub\Link\PermissionEvent::SignalAccepted,2);
            $audit->note(Sowapps\SoHub\Link\PermissionEvent::Unconfirmed);
            $audit->note(Sowapps\SoHub\Link\PermissionEvent::ReportLost);
        }
        $publisher = new LocalPublisher($directory.'/ledger', $session, $catalogue, $prompt,
            $native ? Sowapps\SoHub\Link\LocalPeer::messageReader(...) :
                static fn (int $pid, bool $same) => $same && $pid === posix_getppid(), $journal->latest(...));
        if ($native) $publisher->bindClient($editor->publisherProcess(), $name, $argv[6], false);
        $waiting[] = [$last->message, $formAnswer ? 'Priority confirmed' : 'Fixture metadata'];
        $references = $formAnswer ? [$last->parent] : $last->images;
        echo json_encode([$session->contact, $editor->publisherProcess(), $last->message, ...$references], JSON_THROW_ON_ERROR)."\n";
        break;
    case 'incoming-file':
    case 'incoming-inline':
    case 'incoming-refuse':
    case 'incoming-auto':
    case 'incoming-foreign':
        $mode = substr(trim($line), strlen('incoming-'));
        $prompt->configureReception(['contact_point_id'=>$session->contact,
            'instance'=>$mode === 'foreign' ? $session->contact : $session->instance,
            'settings'=>['text'=>$mode === 'foreign' ? 'auto' : $mode, 'text_limit'=>16384,
                'image'=>$mode === 'foreign' ? 'auto' : $mode] + Sowapps\SoHub\Protocol\ReceptionPolicy::defaults()]);
        break;
    case 'incoming-revoked':
    case 'incoming-outage':
    case 'incoming-listen':
        $host->revoked = trim($line) === 'incoming-revoked';
        $host->loseOriginal = trim($line) === 'incoming-outage';
        do {
            $publisher->tick();
            $read = [STDIN];
            $write = $except = null;
        } while (stream_select($read, $write, $except, 0, 10000) === 0);
        break;
    case 'incoming-status':
        $started = $prompt->milestones()['started_message'] ?? null;
        echo ($started === $last->message ? 'started' : 'absent')."\n";
        break;
    case 'incoming-receipts':
        $events = $prompt->milestones();
        $prompt->reported(['retrieved_message'=>(string) Symfony\Component\Uid\Uuid::v7()]);
        if ($events !== $prompt->milestones()) throw new LogicException('Unrelated receipt cleared.');
        $prompt->reported($events);
        echo json_encode($events, JSON_THROW_ON_ERROR)."\n";
        break;
    default:
        throw new LogicException('Unknown incoming fixture command.');
}
