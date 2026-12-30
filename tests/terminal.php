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
    public bool $revoked = false;
    public bool $loseOriginal = false;
    public array $binding;
    public array $originals = [];
    public string $recipient;
    public function exchange(Operation $operation, array $parameters): string
    {
        if ($operation === Operation::Original) {
            if ($this->loseOriginal) {
                $this->loseOriginal = false;
                throw new Sowapps\SoHub\Link\LinkUnavailable('Lost original.');
            }
            $id = $parameters['message_id'];
            if ($this->revoked || $parameters !== $this->binding + ['message_id'=>$id] || !isset($this->originals[$id])) {
                throw new RuntimeException('Revoked or foreign original.');
            }
            return json_encode(['result'=>$this->binding + [
                'recipient_id'=>$this->recipient,'messages'=>$this->originals[$id],
            ]], JSON_THROW_ON_ERROR);
        }
        if ($operation === Operation::Observe && $parameters === $this->binding) {
            if ($this->revoked) throw new RuntimeException('Revoked fixture.');
            return json_encode(['result'=>['id'=>$parameters['contact_point_id'], 'mode'=>'explicit', 'detail'=>'dialogue',
                'revision'=>1, 'incomplete'=>false]], JSON_THROW_ON_ERROR);
        }
        if ($operation !== Operation::Register) {
            throw new LogicException('Unexpected host operation');
        }
        return json_encode(['request_id' => $parameters['request_id'], 'result' => [
            'id' => (string) Uuid::v7(), 'contact_point_id' => (string) Uuid::v7(),
            'recipient_id' => $this->recipient = (string) Uuid::v7(),
            'valid_until' => $parameters['input']['valid_until'], 'credential' => 'sample',
        ]], JSON_THROW_ON_ERROR);
    }
};
$sessionDeadline = gmdate('Y-m-d\TH:i:s\Z', time() + 600);
$session = TmuxSession::register($host, $pane, 'Temporary agent', $sessionDeadline,
    static function () {});
if ($sample === 'isolated-mcp') {
    require __DIR__.'/permission-scope.php';
    exit;
}
$images = new class implements Sowapps\SoHub\Link\OriginalImageTransport {
    public array $downloads = [];
    public array $originals = [];
    public function originalImage(string $image, string $attempt, string $message): array
    {
        if (($this->originals[$image] ?? null) !== [$attempt, $message]) throw new RuntimeException('Photo mismatch.');
        return $this->image($image, $attempt);
    }
    public function image(string $id, string $attempt): array
    {
        $this->downloads[] = [$id, $attempt];
        return ['png', file_get_contents(dirname(__DIR__).'/web/icon-192.png')];
    }
};
$prompt = new TmuxPrompt($session, new Sowapps\SoHub\Link\NativeTranscript($editor, $argv[6]), $images, steering: true);
mkdir($directory.'/ledger', 0700);
$driver = new LocalDelivery($directory.'/ledger', $session->contact, $session->instance, $prompt);
$make = static function (string $text, ?int $guideAt = null, int $count = 0) use ($session): SubmissionRequest {
    $id = (string) Uuid::v4();
    $photos = [];
    while ($count-- > 0) {
        $photos[] = (string) Uuid::v7();
    }
    return SubmissionRequest::fromDispatch(['request_id' => $id, 'result' => [
        'id' => (string) Uuid::v7(), 'revision' => 2, 'attempt_id' => (string) Uuid::v7(),
        'contact_point_id' => $session->contact, 'instance' => $session->instance,
        'message_id' => (string) Uuid::v7(), 'channel' => 'web', 'operation' => 'messages.send', 'version' => 1,
        'submit_before' => gmdate('Y-m-d\TH:i:s\Z', time() + 25),
        'content' => ['type' => 'text', 'version' => 1, 'text' => $text] + ($guideAt ? ['timing' => 'steer'] : [])
            + ($photos ? ['images' => $photos] : []),
    ]], $id, $guideAt);
};
$pending = null;
$waiting = [];
while ($line = fgets(STDIN)) {
    if (str_starts_with($line, 'incoming-')) {
        require __DIR__.'/terminal-incoming.php';
        continue;
    }
    if (in_array(trim($line), ['hub-queue', 'native-queue'], true)) {
        $checkpoint = new Sowapps\SoHub\Link\TurnBuffer(fopen('php://temp','w+b'), [$session->instance]);
        $prompt->attach($checkpoint);
        $prompt->preserve();
        $prompt = new TmuxPrompt($session, new Sowapps\SoHub\Link\NativeTranscript($editor, $argv[6]), $images,
            steering:true, hubQueue:trim($line) === 'hub-queue');
        $prompt->attach($checkpoint);
        $driver = new LocalDelivery($directory.'/ledger', $session->contact, $session->instance, $prompt);
        echo "resumed\n";
        continue;
    }
    if (in_array(trim($line), ['hold-text','hold-photos','hold-guide','baseline','discovery'], true)) {
        require_once __DIR__.'/terminal-batch.php';
        $kind = trim($line);
        $transport = new TerminalTransport();
        $offer = terminalBatch($session->contact, $session->instance)['result'];
        unset($offer['following']);
        $offer['content']['text'] = match ($kind) {
            'hold-photos' => 'Three images', 'hold-guide' => 'Please review', default => $sample,
        };
        if ($kind === 'hold-photos') $offer['content']['images'] = array_map(fn () => (string) Uuid::v7(), range(1,3));
        if ($kind === 'hold-guide') $offer['content']['timing'] = 'steer';
        $transport->dispatch = $offer;
        $machine = new Sowapps\SoHub\Link\MachineLink($transport, [$session->contact=>$driver], $prompt);
        $wake = null;
        $images->downloads = [];
        $first = in_array($kind, ['baseline','discovery'], true);
        $transport->empty = $first;
        $machine->poll(null, null, $advanced, $wake);
        $next = hrtime(true) + 6_000_000_000;
        if ($first) {
            if ($advanced || $wake || $transport->order !== [Operation::Poll]) throw new LogicException('Not idle');
            $signal = new Sowapps\SoHub\Link\DiscoverySignal(STDIN);
            echo "idle\n";
            while (!$signal->ready() && hrtime(true) < $next) {
                if (!$session->observe()) throw new LogicException('Lost session');
                $signal->wait(max(50000, min(500000, intdiv($next - hrtime(true), 1000))));
            }
            stream_set_blocking(STDIN, true);
            $transport->empty = !is_file($directory.'/arrived');
            $machine->poll(null, null, $advanced, $wake);
            if (!$advanced || !$transport->attemptAt || $transport->order !== [
                Operation::Poll, Operation::Poll, Operation::Dispatch, Operation::Acknowledge,
            ]) throw new LogicException('A signal did not lead to one fresh dispatch');
            $waiting[] = [$offer['message_id'], 'Echo local 42'];
            echo $transport->attemptAt, "\n";
            continue;
        }
        if ($advanced || !$wake || $wake() || $transport->order !== [Operation::Poll] || $images->downloads) {
            throw new LogicException('A held input caused an early dispatch');
        }
        echo "held\n";
        continue;
    }
    if (trim($line) === 'release') {
        while (hrtime(true) < $next && !($wake && $wake())) usleep(500_000);
        $machine->poll(null, null, $advanced, $wake);
        if (!$advanced || $wake || $transport->order !== [Operation::Poll,Operation::Poll,Operation::Dispatch,Operation::Acknowledge]
            || count($images->downloads) !== count($offer['content']['images'] ?? [])) {
            throw new LogicException('Expected fresh discovery, one submission and one receipt');
        }
        $waiting[] = [$offer['message_id'], match ($kind) {
            'hold-photos' => 'Photos received', 'hold-guide' => 'Guided result', default => 'Echo local 42',
        }];
        echo "transmitted\n";
        continue;
    }
    if (trim($line) === 'review-queue') {
        $message = $prompt->milestones()['queued_messages'][0] ?? throw new LogicException('Expected client queue');
        $prompt->reviewQueue($message);
        $status = $prompt->milestones();
        if ($status['steer_blocked_message'] !== $message) throw new LogicException('Unrelated queue refusal');
        echo $status['steer_reason'], "\n";
        continue;
    }
    if (trim($line) === 'blocked') {
        $request = $make('Please review', time());
        $prompt->reviewQueue(null);
        $prompt->blocked($request->message, $session->contact, (string) Uuid::v7());
        if (isset($prompt->milestones()['steer_reason'])) throw new LogicException('Unrelated instance');
        if ($driver->supports($session->contact, $session->instance, $request->delivery, $request->guideAt)) {
            throw new LogicException('Unprotected editor');
        }
        $prompt->blocked($request->message, $session->contact, $session->instance);
        $milestones = $prompt->milestones();
        if ($milestones['steer_blocked_message'] !== $request->message) throw new LogicException('Unrelated blockage');
        $prompt->reviewQueue(null);
        if (isset($prompt->milestones()['steer_reason'])) throw new LogicException('Outdated blockage');
        echo $milestones['steer_reason'], "\n";
        continue;
    }
    if (in_array(trim($line), ['cancel','widget'], true)) {
        $targetControl = new Sowapps\SoHub\Link\TmuxCancellation($session,
            new Sowapps\SoHub\Link\NativeTranscript($editor, $argv[6]), static fn () => false);
        echo (trim($line) === 'cancel' ? $targetControl->cancel(null, hrtime(true)+2_000_000_000)
            : ($targetControl->widget() === null ? 'none' : 'dismissible'))."\n";
        continue;
    }
    if (trim($line) === 'peer-submit') {
        $notice = SubmissionRequest::peerNotice($session->contact, $session->instance,
            (string) Uuid::v7(), (string) Uuid::v7(), (string) Uuid::v7());
        $peerBuffer = new Sowapps\SoHub\Link\TurnBuffer(fopen('php://temp','w+b'), [$session->instance]);
        $prompt->attach($peerBuffer);
        $eligible = $driver->supportsPeer($session->contact, $session->instance);
        $result = $driver->submit($notice);
        if (!$eligible && $result->value !== 'deferred') throw new LogicException('Unready peer submitted');
        $receipt = $result->value === 'transmitted' ? $peerBuffer->read()['peer']['receipt'] ?? null : null;
        echo $receipt ?? $result->value, "\n";
        continue;
    }
    if (trim($line) === 'peer-resume') {
        if (($peerBuffer->read()['peer']['receipt'] ?? null) !== 'queued') throw new LogicException('Missing queue proof');
        $wrong = $peerBuffer->read();
        if ($wrong['pending']) {
            $wrong['peer']['predecessor'] = (string) Uuid::v7();
            $unrelated = new Sowapps\SoHub\Link\TurnBuffer(fopen('php://temp','w+b'), [$session->instance]);
            $unrelated->save($wrong);
            try {
                (new TmuxPrompt($session, new Sowapps\SoHub\Link\NativeTranscript($editor,$argv[6])))->attach($unrelated);
                throw new LogicException('Restored a private turn behind a different phone input');
            } catch (RuntimeException $error) {
                if ($error->getMessage() !== 'Mixed audiences.') throw $error;
            }
        }
        $hub = $prompt->hubQueue();
        $prompt->preserve();
        $prompt = new TmuxPrompt($session, new Sowapps\SoHub\Link\NativeTranscript($editor,$argv[6]), $images,
            steering:true, hubQueue:$hub);
        $prompt->attach($peerBuffer);
        $driver = new LocalDelivery($directory.'/ledger', $session->contact, $session->instance, $prompt);
        $duplicate = SubmissionRequest::peerNotice($session->contact, $session->instance,
            $notice->peer, $notice->dialogue, $notice->message);
        if ($driver->submit($duplicate)->value !== 'unknown') throw new LogicException('Replayed notice');
        echo "resumed\n";
        continue;
    }
    if (trim($line) === 'peer-blocked') {
        $guide = $make('Private collision', time());
        if ($driver->supportsPeer($session->contact, $session->instance)
            || $prompt->ready($guide->delivery, time()) || $prompt->submitIfIdle($guide)->value !== 'deferred'
            || str_contains(json_encode($prompt->milestones()), $notice->message) || $prompt->acknowledgement()) {
            throw new LogicException('Private audience not isolated');
        }
        echo "blocked\n";
        continue;
    }
    if (trim($line) === 'peer-drain') {
        $until = hrtime(true) + 10_000_000_000;
        do {
            $prompt->relay(static fn()=>throw new LogicException('Private answer escaped'));
            if (empty($peerBuffer->read()['peer']) && $prompt->ready()) break;
            usleep(50000);
        } while (hrtime(true) < $until);
        if (!empty($peerBuffer->read()['peer']) || !$prompt->ready() || $prompt->acknowledgement()
            || str_contains(json_encode($prompt->milestones()), $notice->message)) {
            throw new LogicException('Private turn not consumed');
        }
        echo "idle\n";
        continue;
    }
    if (trim($line) === 'peer-interrupted') {
        $log = new Sowapps\SoHub\Link\NativeTranscript($editor,$argv[6]);
        $literal = '[SoHub peer notice] Agent '.str_repeat('x',72);
        $buffer = new Sowapps\SoHub\Link\TurnBuffer(fopen('php://temp','w+b'),[$session->instance]);
        $buffer->save(['ack'=>null,'files'=>[],'intent'=>null,'late'=>null,'pending'=>[],
            'peer'=>['message'=>(string)Uuid::v7(), 'offset'=>$log->size(), 'running'=>null, 'after'=>null,
                'staged'=>$literal,'literal'=>$literal.' More text', 'at'=>time()]]);
        $replacement = new TmuxPrompt($session,$log,steering:true);
        $replacement->attach($buffer);
        $guide = $make('Private collision', time());
        if ($replacement->ready($guide->delivery, time()) || $replacement->submitIfIdle($guide)
            !== Sowapps\SoHub\Link\Submission::Deferred) throw new LogicException('Guidance crossed audiences');
        $peerPoll = static function () use ($replacement, $buffer): bool {
            $replacement->relay(static fn()=>throw new LogicException('Unexpected answer'));
            return isset($buffer->read()['peer']['staged']);
        };
        echo $peerPoll() ? "retained\n" : "cleared\n";
        continue;
    }
    if (trim($line) === 'peer-restored') {
        // Keep the same interrupted paste and permission across polls. A
        // changing terminal frame must defer cleanup until a stable read.
        $deadline = hrtime(true) + 2_500_000_000;
        while (($staged = $peerPoll()) && hrtime(true) < $deadline) usleep(100000);
        unset($peerPoll);
        echo $staged ? "retained\n" : "cleared\n";
        continue;
    }
    if (trim($line) === 'recheck') {
        $log = new Sowapps\SoHub\Link\NativeTranscript($editor,$argv[6]);
        $literal = '[SoHub e65be464-0072-4f4a-9f48-1189c99c8b32] '.str_repeat('x',72);
        $changed = false;
        $cleared = $editor->retract($literal,$log,static function() use ($directory,$target,&$changed) {
            Sowapps\SoHub\Link\TmuxCommand::run($directory.'/socket',['send-keys','-t',$target,'-l','--','!']);
            usleep(300000);
            $changed=true;
        });
        echo $changed && !$cleared ? "preserved\n" : "unsafe\n";
        continue;
    }
    if (in_array(trim($line), ['interrupted', 'interrupted-space'], true)) {
        $log = new Sowapps\SoHub\Link\NativeTranscript($editor,$argv[6]);
        $id = 'e65be464-0072-4f4a-9f48-1189c99c8b32';
        // The second case is a part of a long message that ends with a space, on several rows.
        $literal = '[SoHub '.$id.'] '.(trim($line) === 'interrupted' ? str_repeat('x',72) : str_repeat('Des mots ', 30));
        $memory = fopen('php://temp','w+b');
        $buffer = new Sowapps\SoHub\Link\TurnBuffer($memory,[$session->instance]);
        $buffer->save(['ack'=>null,'files'=>[],'intent'=>null,
            'late'=>['proof'=>['input'=>['evidence'=>'transmitted'],'expected_revision'=>2],'staged'=>$literal,'staged_at'=>time(),'until'=>time()+30,'message'=>$id],
            'pending'=>[['message'=>$id,'offset'=>filesize($argv[6]),'running'=>null,'after'=>null,
                'files'=>0,'queued'=>true,'literal'=>$literal]]]);
        $replacement = new TmuxPrompt($session,$log);
        $replacement->attach($buffer);
        if ($replacement->milestones()) throw new LogicException('Unconfirmed queue receipt');
        $replacement->relay(static fn()=>throw new LogicException('Unexpected answer'));
        // The relay waits a few seconds for an Enter pressed at the very moment of the withdrawal.
        for ($i = 0; $i < 30 && !$replacement->acknowledgement() && !$replacement->ready(); $i++) {
            usleep(200000);
            $replacement->relay(static fn()=>throw new LogicException('Unexpected answer'));
            if (!isset($buffer->read()['late']['retired_at']) && !$replacement->acknowledgement()) break;
        }
        if ($ack = $replacement->acknowledgement()) {
            if ($ack['input']['evidence'] !== 'deferred' || $ack['expected_revision'] !== 2) throw new LogicException('Wrong evidence');
            $replacement->evidence(null,3);
        } elseif ($replacement->ready()) throw new LogicException('Missing failure report');
        echo ($replacement->ready() ? 'cleared' : 'retained')."\n";
        continue;
    }
    if (in_array(trim($line), ['preview','erase'], true)) {
        $targetDraft ??= new Sowapps\SoHub\Link\TmuxDraft($session,
            new Sowapps\SoHub\Link\NativeTranscript($editor,$argv[6]), static fn()=>false);
        $ticket = (string) Uuid::v4();
        $result = $targetDraft->handleDraft($ticket, trim($line)==='erase' ? $preview : null, hrtime(true)+2_000_000_000);
        if (trim($line)==='preview') $preview=$ticket;
        echo ($result['text'] ?? $result['state'])."\n";
        continue;
    }
    if (trim($line) === 'watch-history') {
        echo ($prompt->readingHistory() ? 'reading' : 'live')."\n";
        continue;
    }
    if (trim($line) === 'live-grid') {
        $png = Sowapps\SoHub\Link\PaneImage::snapshot(new Sowapps\SoHub\Link\NativeTranscript($editor,$argv[6]));
        echo (str_starts_with($png ?? '', "\x89PNG") ? 'rendered' : 'missing')."\n";
        continue;
    }
    if (trim($line) === 'state') {
        echo Sowapps\SoHub\Link\Activity::sample(new Sowapps\SoHub\Link\NativeTranscript($editor,$argv[6]))."\n";
        continue;
    }
    if (trim($line) === 'combined' && $name === 'claude') {
        require __DIR__.'/combined.php';
        echo "combined\n";
        continue;
    }
    if (trim($line) === 'mixed' && $name === 'codex') {
        // Replay a completed fixture through the live pin without writing to the client's log.
        $thread = (string) Uuid::v7();
        $root = (string) Uuid::v7();
        $mixed = new Sowapps\SoHub\Link\ClientTurn((string) Uuid::v7(), $client, $thread, 'mobile');
        foreach (['task_started'=>null,'first'=>'mobile','second'=>'local','task_complete'=>null] as $event=>$input) {
            $mixed->append(['type'=>'event_msg','payload'=>[
                'type'=>$input ? 'item_completed' : $event, 'thread_id'=>$thread,
                'turn_id'=>$root,'root_turn_id'=>$root, 'last_agent_message'=>'private',
                'item'=>['type'=>'UserMessage','content'=>[['type'=>'text','text'=>$input]]],
            ]]);
        }
        $test = new TmuxPrompt($session,new Sowapps\SoHub\Link\NativeTranscript($editor,$argv[6]),recovered:$mixed);
        $fail = static function () { throw new LogicException('Mixed content escaped'); };
        $notice = ['withheld_message'=>$mixed->message];
        if ($test->relay($fail) || $test->milestones() !== $notice) throw new LogicException('Missing local signal');
        $test->reported(['withheld_message'=>(string) Uuid::v7()]);
        if ($test->milestones() !== $notice) throw new LogicException('Wrong acknowledgement');
        $test->reported($notice);
        if ($test->milestones() || $test->relay($fail)) throw new LogicException('Duplicate signal');
        echo "withheld\n";
        continue;
    }
    if (trim($line) === 'punctuation') {
        foreach (['?', '??', '! ', ' ?!', '!!!'] as $allowed) {
            if (!$editor->literal($make($allowed))) throw new LogicException('Chat punctuation refused');
        }
        // A question stays visible in the terminal, quoted behind its reference.
        foreach (['?help', ' ? /exit', '??? Is it broken'] as $quoted) {
            if (!str_contains((string) $editor->literal($make($quoted)), '] '.json_encode($quoted, JSON_UNESCAPED_SLASHES))) {
                throw new LogicException('Question refused');
            }
        }
        foreach (['!exit', '/exit', '@file', '#cmd'] as $blocked) {
            if ($editor->literal($make($blocked)) !== null) throw new LogicException('Command accepted');
        }
        echo "checked\n";
        continue;
    }
    if (trim($line) === 'send') {
        clearstatcache();
        $offset = filesize($argv[6]);
    }
    if (trim($line) === 'recover-mixed') {
        // Simulate a process restart after Enter with the immediate proof lost.
        $memory = fopen('php://temp','w+b');
        $buffer = new Sowapps\SoHub\Link\TurnBuffer($memory,[$session->instance]);
        $prompt->attach($buffer);
        $checkpoint = $buffer->read();
        if (count($checkpoint['pending']) !== 1 || !$checkpoint['pending'][0]['private']
            || count($checkpoint['withheld']) !== 1) throw new LogicException('Missing private audience');
        $original = array_key_first($checkpoint['withheld']);
        $checkpoint['withheld'] = [];
        $checkpoint['late'] = ['message'=>$last->message, 'replaced'=>$original, 'until'=>time()+60,
            'proof'=>['input'=>['delivery_id'=>$last->delivery, 'evidence'=>'transmitted']]];
        $buffer->save($checkpoint);
        $prompt->preserve();
        $prompt = new TmuxPrompt($session,new Sowapps\SoHub\Link\NativeTranscript($editor,$argv[6]),$images,steering:true);
        $prompt->attach($buffer);
        $driver = new LocalDelivery($directory.'/ledger',$session->contact,$session->instance,$prompt);
        echo "resumed\n";
        continue;
    }
    if (trim($line) === 'confirm-mixed') {
        $fail = static function () { throw new LogicException('Private answer escaped after restart'); };
        $prompt->relay($fail);
        $notice = ['withheld_message'=>$original];
        if (($prompt->acknowledgement()['input']['delivery_id'] ?? null) !== $last->delivery
            || ($prompt->milestones()['withheld_message'] ?? null) !== $original) {
            throw new LogicException('Lost the previous audience or late receipt');
        }
        $prompt->reported($notice);
        $prompt->evidence(null);
        $prompt->relay($fail);
        if (($prompt->milestones()['withheld_message'] ?? null) !== $last->message) {
            throw new LogicException('Lost the private guide status');
        }
        if (array_column($waiting, 0) !== [$original, $last->message]) throw new LogicException('Unexpected mixed audience');
        $waiting = [];
        echo "confirmed\n";
        continue;
    }
    if (trim($line) === 'recover-queue') {
        $log = new Sowapps\SoHub\Link\NativeTranscript($editor,$argv[6]);
        $literal = $editor->literal($last);
        clearstatcache();
        $pin = ['offset'=>filesize($argv[6]), 'message'=>$last->message, 'line'=>$literal,
            'literal'=>hash('sha256',$literal), 'queued_after'=>$log->running(time()+1), 'queued_thread'=>$log->threadKey()];
        if (!$pin['queued_after'] || !$editor->matches(null,true,[$literal])) throw new LogicException('Unverified queue');
        try {
            $log->recover(['queued_thread'=>'wrong']+$pin);
            throw new LogicException('Wrong thread accepted');
        } catch (RuntimeException) {}
        $prompt = new TmuxPrompt($session,$log,$images,steering:true,recovered:$log->recover($pin));
        $driver = new LocalDelivery($directory.'/ledger',$session->contact,$session->instance,$prompt);
        echo "resumed\n";
        continue;
    }
    if (trim($line) === 'recover') {
        $log = new Sowapps\SoHub\Link\NativeTranscript($editor, $argv[6]);
        $literal = $editor->literal($last);
        $pin = ['offset'=>$offset, 'message'=>$last->message, 'line'=>$literal, 'literal'=>hash('sha256', $literal)];
        $turn = $log->recover($pin);
        $prompt = new TmuxPrompt($session, $log, $images, steering:true, recovered:$turn);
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
    if (preg_match('/^queue [0-9]$/D', trim($line))) {
        $last = $make(trim($line));
        $result = $driver->submit($last);
        if ($result->value === 'transmitted') {
            $waiting[] = [$last->message, 'Reply to '.trim($line)];
        }
        echo $result->value, "\n";
        continue;
    }
    if (trim($line) === 'older-relay') {
        // The server accepts guidance while a relay started earlier does not know the option. An idle session takes it.
        $prompt = new TmuxPrompt($session, new Sowapps\SoHub\Link\NativeTranscript($editor, $argv[6]), $images);
        $driver = new LocalDelivery($directory.'/ledger', $session->contact, $session->instance, $prompt);
        echo "started\n";
        continue;
    }
    if (trim($line) === 'settle') {
        // Whatever Claude did with the interrupted input, this conversation must become usable again.
        $sent = 0;
        for ($i = 0; $i < 110 && !$driver->supports($session->contact, $session->instance); ++$i) {
            $prompt->relay(static function () use (&$sent): void { ++$sent; });
            usleep(250_000);
        }
        echo $sent <= 1 && $driver->supports($session->contact, $session->instance) ? "settled\n" : "blocked\n";
        continue;
    }
    if (in_array(trim($line), ['batch','force-batch'], true)) {
        require_once __DIR__.'/terminal-batch.php';
        $payload = terminalBatch($session->contact, $session->instance);
        $force = trim($line) === 'force-batch';
        if ($force) {
            array_pop($payload['result']['following']);
            $payload['result']['content']['timing'] = 'steer';
            foreach ($payload['result']['following'] as &$item) $item['content']['timing'] = 'steer';
            unset($item);
        }
        $payload['result']['reply_context'] = ['id'=>'10000000-0000-4000-8000-000000000001','excerpt'=>'First source'];
        $payload['result']['following'][1]['reply_context'] = ['id'=>'10000000-0000-4000-8000-000000000003'];
        $third = $payload['result']['following'][1];
        $images->downloads = [];
        $last = SubmissionRequest::fromDispatch($payload, $payload['request_id'], batch:true, batchReplies:true);
        $result = $driver->submit($last);
        if ($images->downloads !== [[$third['content']['images'][0],$third['attempt_id']]]) {
            throw new LogicException('An image was fetched with the wrong attempt.');
        }
        if ($result->value === 'transmitted') {
            $waiting[] = [$last->message, $force ? 'Four messages received' : 'Five messages received'];
        }
        echo $result->value, "\n";
        continue;
    }
    $result = match (trim($line)) {
        'answer' => $prompt->relay(static function (array $intent) use (&$waiting, &$pending) {
            [$original, $expected] = array_shift($waiting);
            if ($intent['input']['in_reply_to'] !== $original || $intent['input']['content']['text'] !== $expected
                || ($pending !== null && $pending !== $intent)) {
                throw new LogicException('Wrong turn or reply');
            }
            $pending = null;
        }) ? 'sent' : 'waiting',
        'current' => $editor->current() ? 'yes' : 'no',
        'observe' => $session->observe() ? 'active' : 'retired',
        'offer' => $driver->supports($session->contact, $session->instance, (string) Uuid::v7()) ? 'yes' : 'no',
        'retry-ready' => $driver->supports($session->contact, $session->instance, $last->delivery) ? 'yes' : 'no',
        'ready' => $driver->supports($session->contact, $session->instance) ? 'yes' : 'no',
        'command' => $driver->submit($last = $make('/exit'))->value,
        'oversize' => $driver->submit($last = $make(str_repeat('a', 1024)))->value,
        'long' => $driver->submit($last = $make($argv[7]))->value,
        'race' => $driver->submit($last = $make('Racing draft '.str_repeat('more words ', 56).'end'))->value,
        'stale' => $driver->submit($make('Earlier work', time()-60))->value,
        'guide' => $driver->submit($last = $make('Please review', time()))->value,
        // Its answer never comes: the exercise takes it back or stops the turn.
        'guide-lost' => $driver->submit($make('Please review', time()))->value,
        'milestone' => isset($prompt->milestones()['withheld_message']) ? 'withheld' : 'none',
        'queue-count' => (string) count($prompt->milestones()['queued_messages'] ?? []),
        'guide-photos' => $driver->submit($last = $make('Three images', time(), 3))->value,
        'photos' => $driver->submit($last = $make('Three images', null, 3))->value,
        'left' => $driver->submit($last = $make($sample, time()))->value,
        'left-ready' => $driver->supports($session->contact, $session->instance, (string) Uuid::v7(), time()) ? 'yes' : 'no',
        'left-later' => $driver->supports($session->contact, $session->instance, (string) Uuid::v7()) ? 'yes' : 'no',
        // Many short words: a cut every 160 characters falls on a space for at least one of these.
        'spaced' => $driver->submit($last = $make(str_repeat('a b ', 120).'fin'))->value,
        'spaced-next' => $driver->submit($last = $make('c'.str_repeat('a b ', 120).'fin'))->value,
        'question' => $driver->submit($last = $make('??? Is it broken', time()))->value,
        'send' => $driver->submit($last = $make($sample))->value,
        'replay' => $driver->submit($last)->value,
    };
    if ($result === 'transmitted' && !in_array(trim($line), ['replay', 'guide-lost'], true)) {
        // Codex merges guidance into the current answer. Claude answers both when no tool boundary occurs.
        if (trim($line) === 'guide' && $name === 'codex') {
            array_pop($waiting);
        }
        $expected = match (trim($line)) {
            'photos', 'guide-photos' => 'Photos received', 'oversize', 'command' => 'Whole text received',
            'question', 'spaced', 'spaced-next' => 'Fixture metadata',
            'long' => "Second answer\nWith another line.", 'guide' => 'Guided result', default => 'Echo local 42',
        };
        $waiting[] = [$last->message, $expected];
    }
    echo $result, "\n";
}
