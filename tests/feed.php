<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Link\{AgentClient, DeliveryTransport, LinkUnavailable, SessionFeed, VisibleEvents};
use Sowapps\SoHub\Protocol\{Operation, Contract, Json};
use Symfony\Component\Uid\Uuid;

require dirname(__DIR__).'/vendor/autoload.php';
$uuid = static fn () => (string) Uuid::v7();
$thread = $uuid();
$contact = $uuid();
$check = static function ($condition, string $test) {
    if (!$condition) {
        throw new RuntimeException($test);
    }
};
$turn = static function ($text, $answer) use ($thread, $uuid) {
    $id = $uuid();
    $wrap = static fn ($type, $p = []) => ['type'=>'event_msg',
        'payload' => $p + ['type'=>$type, 'turn_id'=>$id, 'thread_id'=>$thread, 'root_turn_id'=>$id]];
    return [$wrap('task_started'), $wrap('item_completed', ['item'=>['type'=>'UserMessage',
        'content'=>[['type'=>'text', 'text'=>$text]]]]), $wrap('agent_reasoning', ['message'=>'hidden']),
        $wrap('agent_message', ['message'=>'working', 'phase'=>'commentary']),
        $wrap('task_complete', ['last_agent_message'=>$answer])];
};
$host = new class implements DeliveryTransport {
    public array $policy;
    public array $sent = [];
    public bool $drop = false;
    public function exchange(Operation $op, array $parameters): string
    {
        Contract::input($op, Json::object(json_encode($parameters)));
        $response = ['result'=>$this->policy];
        if ($op === Operation::Publish) {
            $this->sent[] = $parameters;
            if ($this->drop) {
                $this->drop = false;
                throw new LinkUnavailable();
            }
            $response['request_id'] = $parameters['request_id'];
            $this->policy['checked_at'] = gmdate('Y-m-d\TH:i:s\Z');
        }
        return json_encode($response);
    }
};
$host->policy = ['id'=>$contact, 'mode'=>'explicit', 'detail'=>'dialogue', 'revision'=>1, 'incomplete'=>false];
$stream = fopen('php://temp', 'w+b');
$append = static function ($rows) use ($stream) {
    fseek($stream, 0, SEEK_END);
    foreach ($rows as $row) {
        fwrite($stream, json_encode($row)."\n");
    }
};
foreach (["[SoHub peer notice] Agent test", ": '[SoHub peer notice] Agent test'"] as $signal) {
    $hidden = new VisibleEvents(AgentClient::Codex, $thread);
    $shared = [];
    foreach ([...$turn('[SoHub '.$uuid().'] Phone', 'Phone reply'), ...$turn($signal, 'Private answer'),
        ...$turn('Local next', 'Local reply')] as $i => $entry) {
        if ($row = $hidden->append($entry, $i, 'progress')) $shared[] = $row['text'];
    }
    $check($shared === ['working', 'Local next', 'working', 'Local reply'],
        'A private successor hides both progress and final, and preserves both adjacent audiences');
}
$private = new VisibleEvents(AgentClient::Codex,$thread);
$events = $turn(": '[SoHub ".$uuid()."] \"Mobile\"'",'Private final');
$second = $events[1];
$second['payload']['item']['content'][0]['text']='Private follow-up';
array_splice($events,2,0,[$second,$second]);
foreach ($events as $position=>$entry) {
    $check($private->append($entry,$position,'progress')===null, 'A mixed turn must not reappear via sharing');
}
$reverse = [$events[0],$second,$events[1],...array_slice($events,3)];
foreach ($reverse as $position=>$entry) {
    $shared = $private->append($entry,$position,'progress');
    $check($position===1 ? $shared['category']==='local' : $shared===null, 'Local-first mixed progress or final escaped');
}
$locals = [];
foreach ([$events[0],$second,$second] as $position=>$entry) {
    if ($row = $private->append($entry,$position,'dialogue')) $locals[] = $row['id'];
}
$check(count(array_unique($locals)) === 2, 'Local edits in one turn require separate identities');
$feed = new SessionFeed($host, $contact, $uuid(), AgentClient::Codex, $thread, $stream, static fn () => true);
$tick = static function () use ($feed) {
    (new ReflectionProperty($feed, 'next'))->setValue($feed, 0);
    $feed->tick();
};
$append($turn('Earlier question', 'Earlier answer'));
$tick();
$check(!$host->sent, 'Explicit mode must not share');
$host->policy['mode'] = 'continuous';
$tick();
$check(array_column($host->sent[0]['input']['events'], 'text') === ['Earlier answer'], 'Only the last item');
$append($turn('Here', 'There'));
$host->drop = true;
try {
    $tick();
    throw new RuntimeException('Outage expected');
} catch (LinkUnavailable) {
    $tick();
}
$check($host->sent[1] === $host->sent[2] &&
    array_column($host->sent[2]['input']['events'], 'text') === ['Here','There'], 'Stable retry, no internal events');
$append($turn(": '[SoHub ".$uuid()."] \"Phone\"'", 'Already relayed'));
$tick();
$check(count($host->sent) === 3, 'No duplicate phone exchange');
$host->policy['mode'] = 'demand';
$append($turn('Check', 'On request'));
$tick();
$check(count($host->sent) === 3, 'No demand');
unset($host->policy['checked_at']);
$tick();
$check(array_column($host->sent[3]['input']['events'], 'text') === ['On request'], 'Demand returns latest');
$reader = new VisibleEvents(AgentClient::Codex, $thread);
$rows = $turn('Question', 'Final');
$rows[2]['payload']['type'] = 'tool_output';
$rows[2]['payload']['text'] = 'hidden';
$seen = [];
foreach ($rows as $i => $line) {
    if ($entry = $reader->append($line, $i, 'progress')) {
        $seen[] = $entry['text'];
    }
}
$check($seen === ['Question','working','Final'], 'Visible progress only');
$reader = new VisibleEvents(AgentClient::Claude, $thread);
$base = ['sessionId'=>$thread,'isSidechain'=>false];
$one = ['type'=>'user','uuid'=>$uuid(),'message'=>['role'=>'user','content'=>'Local']] + $base;
$two = ['type'=>'assistant','uuid'=>$uuid(),'parentUuid'=>$one['uuid'],'message'=>['role'=>'assistant',
    'stop_reason'=>'end_turn','content'=>[['type'=>'thinking','thinking'=>'hidden'],['type'=>'text','text'=>'Reply']]]] + $base;
$check(!$reader->append($one, 0, 'final') && !$reader->append(['isSidechain'=>true]+$two, 1, 'final')
    && $reader->append($two, 2, 'final')['text'] === 'Reply', 'Only visible Claude reply');
$hidden = new VisibleEvents(AgentClient::Claude, $thread);
$peerStart = ['message'=>['role'=>'user','content'=>'[SoHub peer notice] Agent test']] + $one;
$peerUpdate = ['message'=>['stop_reason'=>'tool_use'] + $two['message']] + $two;
foreach ([$peerStart, $peerUpdate, $two] as $i => $entry) {
    $check(!$hidden->append($entry, $i, 'progress'), 'Claude peer prompt, commentary and final stay private');
}
// Reading an image adds a client note inside the turn. The final reply still belongs to the same audience.
$note = ['type'=>'user','uuid'=>$uuid(),'isMeta'=>true,'turnCompanion'=>true,'message'=>['role'=>'user','content'=>'[Image: original 780x5292]']] + $base;
$read = static function (array $between) use ($thread, $one, $two): ?string {
    $reader = new VisibleEvents(AgentClient::Claude, $thread);
    $reader->append($one, 0, 'final');
    $check = $reader->append($between + ['parentUuid'=>$one['uuid']], 1, 'final');
    return $check ? 'published' : $reader->append(['parentUuid'=>$between['uuid']] + $two, 2, 'final')['text'] ?? null;
};
$check($read($note) === 'Reply', 'A note about an image never loses the reply');
$check($read(['turnCompanion'=>false] + $note) === null, 'Input from another agent opens a private turn');
$check($read(['parentUuid'=>$uuid()] + $note) === null, 'A note from another branch proves nothing');
// Tools run together, a compaction inside the turn, then an answer to the client's own background work.
$play = static function (array $rows) use ($thread): array {
    $reader = new VisibleEvents(AgentClient::Claude, $thread);
    $texts = [];
    foreach ($rows as $i => $line) if ($entry = $reader->append($line, $i, 'final')) $texts[] = $entry['text'];
    return $texts;
};
$tool = static fn (string $parent) => ['type'=>'assistant','uuid'=>$uuid(),'parentUuid'=>$parent,'message'=>['role'=>'assistant',
    'stop_reason'=>'tool_use','content'=>[['type'=>'tool_use']]]] + $base;
$back = static fn (string $parent) => ['type'=>'user','uuid'=>$uuid(),'parentUuid'=>$parent,'message'=>['role'=>'user',
    'content'=>[['type'=>'tool_result']]]] + $base;
$a = $tool($one['uuid']);
$b = $tool($a['uuid']);
$first = $back($a['uuid']);
$second = $back($b['uuid']);
$cut = ['type'=>'system','subtype'=>'compact_boundary','uuid'=>$uuid(),'parentUuid'=>null,'logicalParentUuid'=>$second['uuid']] + $base;
$summary = ['type'=>'user','uuid'=>$uuid(),'parentUuid'=>$cut['uuid'],'isCompactSummary'=>true,
    'message'=>['role'=>'user','content'=>'Private summary']] + $base;
$check($play([$one,$a,$b,$first,$second,['parentUuid'=>$second['uuid']]+$two]) === ['Reply'], 'Parallel tools keep the reply');
$check($play([$one,$a,$b,$first,$second,$cut,$summary,['parentUuid'=>$summary['uuid']]+$two]) === ['Reply'],
    'A compaction keeps the reply and never publishes its summary');
$check($play([$one,$a,['logicalParentUuid'=>$uuid()]+$cut,$summary,['parentUuid'=>$summary['uuid']]+$two]) === [], 'Another conversation proves nothing');
$notice = ['message'=>['role'=>'user','content'=>"<task-notification>\nprivate"],'origin'=>['kind'=>'task-notification'],'promptSource'=>'system'] + $one;
$check($play([$peerStart,$two,$notice,$two]) === [], 'Background completion after a peer turn stays private');
$folded = ['type'=>'attachment','uuid'=>$uuid(),'parentUuid'=>$one['uuid'],
    'attachment'=>['type'=>'queued_command','commandMode'=>'prompt','origin'=>['kind'=>'human'],
        'prompt'=>$peerStart['message']['content']]] + $base;
$check($play([$one,$folded,['parentUuid'=>$folded['uuid']]+$two]) === [], 'A folded notice suppresses the final');
$check($play([$peerStart,$two,$one,$two]) === ['Reply'], 'A later human turn remains visible');
$check($play([$notice,$two]) === ['Reply'], 'The answer to background work is shown, its notice is not');
$check($play([['origin'=>['kind'=>'peer'],'isMeta'=>true]+$notice,$two]) === [] && $play([array_diff_key($notice,['origin'=>1]),$two]) === [],
    'Input from another agent stays private');
echo "Session sharing, catch-up, retry, origin and filters passed.\n";

$host->policy['mode'] = 'demand';
$host->policy['catch_up'] = 5;
$request = static function () use ($host, $tick) {
    $host->policy['revision']++;
    unset($host->policy['checked_at']);
    $tick();
    return end($host->sent)['input'];
};
foreach (range(1,4) as $n) $append($turn("Ask $n","Reply $n"));
$recent = $request();
$check(array_column($recent['events'],'text')===['Reply 2','Ask 3','Reply 3','Ask 4','Reply 4'], 'Newest five in source order');
$check($recent===$request(), 'Stable IDs after rescan');
$host->policy['detail']='final';
$check(array_column($request()['events'],'text')===['On request','Reply 1','Reply 2','Reply 3','Reply 4'], 'Filter before limiting, stop at phone exchange');
$host->policy['catch_up']=2;
$check(array_column($request()['events'],'text')===['Reply 3','Reply 4'], 'Updated depth');
$host->policy['catch_up']=10;
foreach (range(1,10) as $n) $append($turn("Large $n",str_repeat('é',8100).$n));
$large=$request();
$check($large['incomplete'] && count($large['events'])===2 && str_ends_with($large['events'][1]['text'],'10'),
    'Bounded JSON snapshot preserves newest suffix');
echo "Contact history depth, source order, privacy and size limits passed.\n";

$host->policy['mode']='continuous';
$host->policy['detail']='dialogue';
$host->policy['catch_up']=5;
$append($turn('Fresh','Start'));
$request();
foreach (range(1,3) as $i) $append($turn("Next $i","Done $i"));
$tick();
$first=end($host->sent)['input'];
$tick();
$rest=end($host->sent)['input'];
$check(!$first['snapshot'] && count($first['events'])===4 && count($rest['events'])===2,
    'Continuous batches retain four-event limit');
$append($turn('Pending','Later'));
$host->drop=true;
try { $tick(); } catch (LinkUnavailable) {}
$host->policy['detail']='final';
$host->policy['catch_up']=1;
$check(array_column($request()['events'],'text')===['Later'],'A policy change discards pending local input');
echo "Continuous batch and policy revision checks passed.\n";

// Four legal finals can exceed the wire budget together. Only snapshots may drop a prefix.
$bulky = static fn (int $i) => str_repeat('é', 8100).$i;
$expected = array_map($bulky, range(1,4));
foreach ($expected as $i => $text) $append($turn("Next $i", $text));
$host->drop = true;
try {
    $tick();
    throw new RuntimeException('Outage expected for the first continuous batch');
} catch (LinkUnavailable) {
    $attempt = end($host->sent);
}
$tick();
$check(end($host->sent) === $attempt, 'The same leading batch is retried verbatim');
$append($turn('After the retry', 'Last'));
$received = [];
$index = count($host->sent) - 1;
$tick();
$tick();
$batches = array_slice($host->sent, $index);
$check(count($batches) === 3 && count(array_unique(array_column($batches, 'request_id'))) === 3,
    'Two batches and a later read use separate request IDs');
foreach ($batches as $batch) {
    $check(!$batch['input']['snapshot'] && !$batch['input']['incomplete']
        && strlen(json_encode($batch, JSON_THROW_ON_ERROR)) <= Json::MAX_BYTES, 'Lossless bounded continuous batch');
    array_push($received, ...$batch['input']['events']);
}
$check(array_column($received, 'text') === [...$expected, 'Last'] && count(array_unique(array_column($received, 'id'))) === 5,
    'After retry, deliver all continuous events once in source order before newer replies');
foreach ($expected as $i => $text) $append($turn("Changed $i", $text));
$tick();
$host->policy['mode'] = 'explicit';
$tick();
$host->policy['mode'] = 'continuous';
$append($turn('New policy', 'Visible'));
$check(array_column($request()['events'], 'text') === ['Visible'], 'A policy change discards the queued suffix');
$before = count($host->sent);
$tick();
$check(count($host->sent) === $before, 'No old batch after re-enabling sharing');
foreach ($expected as $i => $text) $append($turn("Refresh $i", $text));
$tick();
$append($turn('Same policy', 'Refreshed'));
$check(array_column($request()['events'], 'text') === ['Refreshed'], 'A new revision alone invalidates queued batches');
echo "Continuous size limits, retry, ordering and policy cancellation passed.\n";

// A new reader after a window cut cannot infer the audience of a background task.
foreach (['window', 'invalid'] as $kind) {
    $stream = tmpfile();
    if ($kind === 'window') fwrite($stream, json_encode($peerStart)."\n");
    if ($kind === 'window') fseek($stream, 33555000);
    fwrite($stream, ($kind === 'window' ? "\n" : "?\n").json_encode($notice)."\n".json_encode($two)."\n");
    $host->policy = ['id'=>$contact,'mode'=>'continuous','detail'=>'progress','revision'=>1,'incomplete'=>false];
    $feed = new SessionFeed($host, $contact, $uuid(), AgentClient::Claude, $thread, $stream, static fn () => true);
    $feed->tick();
    $check(end($host->sent)['input']['events'] === [], 'Background completion with unknown audience: '.$kind);
    fclose($stream);
}

// A long file alone does not turn a verified human conversation into a private peer exchange.
foreach (['ordinary'=>null, 'private'=>$peerStart, 'queued'=>$folded, 'invalid'=>false] as $kind=>$prefix) {
    $stream = tmpfile();
    if ($prefix !== null) fwrite($stream, ($prefix ? json_encode($prefix) : '?')."\n");
    fwrite($stream,json_encode(['type'=>'system','data'=>str_repeat('x',9*1024*1024)])."\n");
    $padding = json_encode(['type'=>'system','data'=>str_repeat('x', 1024*1024)])."\n";
    for ($i=0; $i<33; ++$i) fwrite($stream, $padding);
    fwrite($stream, json_encode($notice)."\n".json_encode($two)."\n");
    $host->policy = ['id'=>$contact,'mode'=>'continuous','detail'=>'progress','revision'=>1,'incomplete'=>false];
    $feed = new SessionFeed($host, $contact, $uuid(), AgentClient::Claude, $thread, $stream, static fn () => true);
    $feed->tick();
    $check(array_column(end($host->sent)['input']['events'],'text') === ($kind==='ordinary' ? ['Reply'] : []),
        'History window with '.$kind.' prefix');
    fclose($stream);
}
echo "Long Claude snapshots preserve ordinary background replies and protect unknown or private origins.\n";
