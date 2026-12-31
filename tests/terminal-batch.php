<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Link\{AgentClient, BatchPrompt, DeliveryTransport, LocalDelivery, MachineLink, Submission, SubmissionRequest, TmuxEditor};
use Sowapps\SoHub\Link\{CancelChannel, Cancellation, CancelTarget, ResumeTarget};
use Sowapps\SoHub\Protocol\{Contract, Json, Operation};
use Symfony\Component\Uid\Uuid;

require_once dirname(__DIR__).'/vendor/autoload.php';

function terminalBatch(string $contact, string $instance): array
{
    $deadline = gmdate('Y-m-d\TH:i:s\Z', time()+25);
    $parts = [];
    foreach (range(1,5) as $index) {
        $parts[] = [
            'id'=>(string) Uuid::v7(), 'revision'=>2, 'attempt_id'=>(string) Uuid::v7(),
            'contact_point_id'=>$contact, 'instance'=>$instance, 'message_id'=>(string) Uuid::v7(),
            'channel'=>'web', 'operation'=>'messages.send', 'version'=>1, 'submit_before'=>$deadline,
            'content'=>['type'=>'text', 'version'=>1, 'text'=>'Part '.$index]
                + ($index === 3 ? ['images'=>[(string) Uuid::v7()]] : []),
        ];
    }
    return ['request_id'=>(string) Uuid::v4(), 'result'=>$parts[0]+['following'=>array_slice($parts,1)]];
}

final class TerminalTransport implements DeliveryTransport
{
    public array $dispatch;
    public bool $advertised = true;
    public bool $quotes = false;
    public bool $documents = false;
    public array $order = [];
    public array $input = [];
    public ?int $attemptAt = null;
    public bool $empty = false;
    public function exchange(Operation $operation, array $parameters): string
    {
        Contract::input($operation, Json::object(json_encode((object)$parameters, JSON_THROW_ON_ERROR)));
        $this->order[] = $operation;
        $first = $this->dispatch;
        $response = $operation === Operation::Poll ? [] : ['request_id'=>$parameters['request_id']];
        if ($operation === Operation::Poll && $this->empty) {
            $result = ['items'=>[]];
        } elseif ($operation === Operation::Poll) {
            $result = ['items'=>[[
                'id'=>$first['id'], 'revision'=>1, 'instance'=>$first['instance'], 'contact_point_id'=>$first['contact_point_id'],
                'expires_at'=>$first['submit_before'],
            ] + ($this->advertised ? ['batch_limit'=>5] : []) + ($this->quotes ? ['batch_replies'=>true] : [])
                + ($this->documents ? ['documents'=>true] : [])
                + (isset($first['content']['timing'])
                ? ['guide_at'=>gmdate('Y-m-d\TH:i:s\Z'), 'steer_message'=>$first['message_id']] : [])]];
        } elseif ($operation === Operation::Dispatch) {
            $this->attemptAt = hrtime(true);
            $this->input = $parameters['input'];
            if (!isset($this->input['batch_limit'])) unset($first['following']);
            $result = $first;
        } else {
            if ($parameters['input'] !== ['delivery_id'=>$first['id'],'attempt_id'=>$first['attempt_id'],'evidence'=>'transmitted']) {
                throw new LogicException('Expected one receipt for the exact first attempt');
            }
            $result = ['id'=>$first['id'], 'revision'=>3, 'attempt_id'=>$first['attempt_id'], 'state'=>'transmitted'];
        }
        if (isset($parameters['reception'])) {
            $result['reception'] = ['contact_point_id'=>$parameters['reception'], 'instance'=>$first['instance'],
                'settings'=>Sowapps\SoHub\Protocol\ReceptionPolicy::defaults()];
        }
        $response['result'] = $result;
        Contract::output($operation, $response);
        return json_encode($response, JSON_THROW_ON_ERROR);
    }
}

if (realpath($_SERVER['SCRIPT_FILENAME']) !== __FILE__) return;

$check = static function (bool $ok, string $what): void {
    if (!$ok) throw new LogicException($what);
};
$contact = (string) Uuid::v7();
$instance = (string) Uuid::v7();
$fixture = fn () => terminalBatch($contact,$instance);
$parse = static fn ($wire, bool $enabled=true, bool $quotes=false) =>
    SubmissionRequest::fromDispatch($wire, $wire['request_id'], batch: $enabled, batchReplies: $quotes);
$original = $fixture();
$check(!$parse($original,false), 'The host must explicitly request a group');
$check(count($parse($original)->following) === 4, 'Five messages fit');
$full = $original;
$full['result']['content']['text'] = str_repeat('€',1365);
foreach (range(0,3) as $index) {
    $full['result']['following'][$index]['content']['text'] = $index === 3 ? '🔔' : str_repeat('€',1365);
}
$pages = $parse($full)->incomingPages();
$check(count($pages) === 5 && array_column(array_column($pages, 0), 'text') === [...array_fill(0,4,str_repeat('€',1365)), '🔔'],
    'A 16,384-byte group may need a fifth page without splitting any UTF-8 character');
$spoken = $original;
$spoken['result']['following'][0]['content']['dictation'] = 'mixed';
unset($spoken['result']['following'][1]['content']['images']);
$voice = $parse($spoken);
$combined = $voice->combined([$voice,...$voice->following]);
$check(substr_count($combined->text,'"dictation":"mixed"')===1 && $combined->dictation===null,
    'Only the marked part of the batch carries the dictation hint');
$check(str_contains($voice->withMessageCue([])->text,$voice->following[0]->message),
    'A multi-page cue identifies the exact dictated message');
$quoted = $original;
$firstQuote = ['id'=>(string) Uuid::v7(), 'excerpt'=>"It's quoted"];
$thirdQuote = ['id'=>(string) Uuid::v7()];
$quoted['result']['reply_context'] = $firstQuote;
$quoted['result']['following'][1]['reply_context'] = $thirdQuote;
$check(!$parse($quoted), 'A host must opt in to grouped replies');
$request = $parse($quoted, quotes:true);
$resolved = [$request, ...$request->following];
$resolved[2] = $resolved[2]->withPaths(['/tmp/example.png']);
$combined = $request->combined($resolved);
$items = json_decode(explode(': ', $combined->text, 2)[1], true, flags: JSON_THROW_ON_ERROR);
$check(!$combined->parent && $items[0]['reply_context']===$firstQuote && !isset($items[1]['reply_context'])
    && $items[2]['reply_context']===$thirdQuote && str_contains($items[2]['text'],'/tmp/example.png')
    && array_column($items, 'id')===array_column($resolved,'message'), 'Only the actual members carry quotes');
$check(substr_count(TmuxEditor::bashLine($request->message,$combined->text), "'")===2,
    'Quoted data stays inside a single shell argument');
$malformed = $quoted;
$malformed['result']['following'][1]['reply_context']['excerpt'] = "text\ncommand";
$check(!$parse($malformed, quotes:true), 'A follower cannot carry a multiline excerpt');
$malformed['result']['following'][1]['reply_context'] = ['id'=>$resolved[2]->message];
$check(!$parse($malformed, quotes:true), 'A follower cannot quote itself');
$dense = $quoted;
$parents = [];
$head = &$dense['result'];
foreach ([$head['message_id'], ...array_column($head['following'],'message_id')] as $i=>$id) {
    if (!$i) $part = &$head;
    else $part = &$head['following'][$i-1];
    $part['content']['dictation'] = 'dictated';
    $part['reply_context'] = ['id'=>$parents[$id]=(string) Uuid::v7()];
    unset($part);
}
unset($head);
$cue = $parse($dense, quotes:true)->withMessageCue(null);
$check(!$cue->parent && str_contains($cue->text,json_encode($parents, JSON_THROW_ON_ERROR))
    && AgentClient::Codex->literal($cue)!==null && strlen(TmuxEditor::bashLine($cue->message,$cue->text))<=1024,
    'A paged cue fits all five independent quotes and dictations even with photo fallback');
foreach ([
    ['message_id'=>$original['result']['message_id']],
    ['attempt_id'=>$original['result']['attempt_id']],
    ['id'=>$original['result']['id']],
    ['instance'=>(string) Uuid::v7()],
    ['contact_point_id'=>(string) Uuid::v7()],
    ['submit_before'=>gmdate('Y-m-d\TH:i:s\Z',time()+1)],
    ['channel'=>'phone'],
    ['content'=>['text'=>"next\nGo!"]],
    ['content'=>['text'=>str_repeat('é',8192)]],
    ['content'=>['images'=>array_map(fn ()=>(string) Uuid::v7(),range(1,4))]],
    ['content'=>['timing'=>'steer']],
    ['content'=>['answers'=>[['id'=>'a','values'=>['Yes']]]]],
    ['content'=>['form'=>[['id'=>'a','kind'=>'text','label'=>'Name','required'=>true]]]],
    ['reply_context'=>['id'=>(string) Uuid::v7()]],
    ['following'=>[$original['result']['following'][0]]],
] as $patch) {
    $changed = $original;
    $changed['result']['following'][0] = array_replace_recursive($changed['result']['following'][0],$patch);
    $check(!$parse($changed), 'Incompatible member accepted');
}
$changed = $original;
$changed['result']['content']['text'] = 'GO';
$check(!$parse($changed), 'Approval at the start of a group');
$changed = $original;
$changed['result']['content']['timing'] = 'steer';
foreach ($changed['result']['following'] as &$item) $item['content']['timing'] = 'steer';
unset($item);
$check($parse($changed)?->guideAt !== null, 'Consistent guidance');

$prompt = new class implements BatchPrompt {
    public array $writes = [];
    public bool $crash = false;
    public bool $enabled = true;
    public function acceptsBatch(): bool { return $this->enabled; }
    public function submitIfIdle(SubmissionRequest $request): Submission
    {
        $this->writes[] = $request;
        if ($this->crash) throw new RuntimeException('No proof');
        return Submission::Transmitted;
    }
};
$transport = new TerminalTransport();
$dir = __DIR__.'/../local/terminal-batch-'.bin2hex(random_bytes(12));
if (!mkdir($dir,0700,true)) throw new RuntimeException('Cannot initialize a private journal');
try {
    $open = fn () => new LocalDelivery($dir,$contact,$instance,$prompt);
    $controls = new class implements CancelChannel, CancelTarget, ResumeTarget {
        public ?string $action = null;
        public array $presses = [];
        public array $reports = [];
        public function takeCancel(): ?array
        {
            $action = $this->action;
            $this->action = null;
            return $action ? ['action'=>$action, 'ticket'=>$action === 'auto' ? null : $action, 'until'=>hrtime(true)+1_000_000_000] : null;
        }
        public function resumeHistory(int $until): bool { return true; }
        public function reportCancel(string $ticket, string $state): void { $this->reports[$ticket] = $state; }
        public function confirmAutomatic(string $delivery): bool { return Uuid::isValid($delivery); }
        public function widget(): ?string { return 'native'; }
        public function emptyEditor(): bool { return false; }
        public function cancel(?string $widget, int $until): string
        {
            $this->presses[] = $widget;
            return 'sent';
        }
    };
    foreach (['cancel','auto','resume'] as $action) {
        $controls->action = $action;
        $transport->order = [];
        $transport->dispatch = $fixture()['result'];
        $priority = new Cancellation($controls, $controls, $contact, $instance);
        $machine = new MachineLink($transport, [$contact=>$open()], cancel:$priority);
        $machine->poll(advanced:$advanced);
        $check($advanced && !$prompt->writes && $transport->order === [Operation::Poll],
            'Cancellation precedes dispatch and never requests the waiting content');
        $machine->poll(advanced:$advanced);
        $request = array_pop($prompt->writes);
        $check($advanced && $request && !$prompt->writes
            && array_column([$request, ...$request->following], 'text') === ['Part 1','Part 2','Part 3','Part 4','Part 5'],
            'Fresh discovery resumes the same ordered batch exactly once');
    }
    $check($controls->presses === [null, 'native'] && $controls->reports === ['cancel'=>'sent','resume'=>'resumed'],
        'Separate manual, automatic and resume evidence');
    $check(!isset($transport->input['batch_replies']) && !isset($transport->input['documents']),
        'Legacy server never receives a new selector');
    $transport->documents = true;
    $transport->quotes = true;
    $transport->dispatch = $quoted['result'];
    (new MachineLink($transport,[$contact=>$open()]))->poll();
    $request = array_pop($prompt->writes);
    $check($transport->input['documents'] === true, 'Missing chat document negotiation');
    $check($transport->input['batch_replies']===true && $request->parent===$firstQuote['id']
        && $request->following[1]->parent===$thirdQuote['id'], 'Negotiated quotes reach the paired prompt');
    foreach ([[true,true], [false,true], [true,false]] as [$server,$client]) {
        $driver = $open();
        $transport->advertised = $server;
        $prompt->enabled = $client;
        $transport->order = [];
        $transport->dispatch = $fixture()['result'];
        $machine = new MachineLink($transport,[$contact=>$driver]);
        $machine->poll(advanced:$advanced);
        $check($advanced && $transport->order === [Operation::Poll,Operation::Dispatch,Operation::Acknowledge],
            'The first message requires no extra wait or discovery call');
        $check(($transport->input['batch_limit'] ?? 1) === ($server && $client ? 5 : 1), 'Negotiated size');
        $check(isset($transport->input['batch_replies']) === ($server && $client), 'Quotes require a negotiated batch');
        $request = array_pop($prompt->writes);
        $check(count($request->following) === ($server && $client ? 4 : 0), 'Individual fallback');
        $check($open()->submit($request) === Submission::Transmitted && !$prompt->writes, 'Restart cannot replay');
        foreach ($request->following as $part) {
            $check($open()->submit($part) === Submission::Unknown && !$prompt->writes, 'No member replay alone');
            $check(!$open()->withdrawn($part->delivery,$part->attempt), 'No withdrawal by a follower');
        }
    }
    $prompt->enabled = true;
    $prompt->crash = true;
    $lost = $fixture();
    $request = $parse($lost);
    $check($open()->submit($request) === Submission::Unknown && count($prompt->writes)===1, 'Uncertain input');
    $prompt->crash = false;
    $check($open()->submit($request) === Submission::Unknown && count($prompt->writes)===1, 'No duplicate after failure');
    $part = $request->following[3];
    $check(!$open()->withdrawn($part->delivery,$part->attempt), 'A partial proof cannot release an unknown group');
    $journals = static fn () => array_map(static fn ($row) => file_get_contents($dir.'/'.$row->delivery),
        [$request, ...$request->following]);
    $before = $journals();
    $busy = fopen($dir.'/'.$part->delivery, 'r+b');
    try {
        $check(flock($busy, LOCK_EX), 'Hold the final receipt');
        $check(!$open()->withdrawn($request->delivery,$request->attempt), 'The final lock blocks the whole withdrawal');
        $check($journals() === $before, 'No earlier member becomes retryable after a refused withdrawal');
    } finally { fclose($busy); }
    $check($open()->withdrawn($request->delivery,$request->attempt), 'An exact complete withdrawal permits retry');
    $released = $journals();
    $check($open()->withdrawn($request->delivery,$request->attempt) && $journals() === $released,
        'An identical withdrawal after restart does not append another receipt');
    $members = [$lost['result'], ...$lost['result']['following']];
    unset($members[0]['following']);
    foreach ($members as $member) {
        $check(!$open()->acceptsBatch($member['id']), 'Reattempt one by one');
        $member['attempt_id'] = (string) Uuid::v7();
        $member['revision'] += 2;
        $check($open()->submit($parse(['result'=>$member,'request_id'=>(string) Uuid::v7()])) === Submission::Transmitted,
            'No one is stuck after a proven withdrawal');
    }
    $check(count($prompt->writes)===6, 'One group and five separate retries only after withdrawal');
    $locked = $parse($fixture());
    $file = fopen($dir.'/'.$locked->following[3]->delivery, 'xb');
    try {
        flock($file, LOCK_EX);
        $check($open()->submit($locked) === Submission::Unknown && count($prompt->writes)===6, 'Lock all IDs first');
    } finally { fclose($file); }
    foreach (glob($dir.'/*') as $path) $check(!str_contains(file_get_contents($path),'Part '), 'No text in a journal');
    echo "Batch negotiation, compatibility, order, journals, fallback and restart passed.\n";
} finally {
    foreach (glob($dir.'/*') as $path) unlink($path);
    rmdir($dir);
}
