<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Infrastructure\Database;
use Sowapps\SoHub\Infrastructure\PushSender;
use Sowapps\SoHub\Infrastructure\WebPush;
use Sowapps\SoHub\Protocol\Fault;
use Sowapps\SoHub\Protocol\Operation;
use Symfony\Component\Uid\Uuid;

$private = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
openssl_pkey_export($private, $pem);
$sender = new PushSender($pem, 'mailto:admin@example.org');
$push = new WebPush(new Database($db), $sender, random_bytes(32));
$endpoint = 'https://fcm.googleapis.com/fcm/send/not-a-subscription';
$ctx = $f->id('phone');
foreach (['http://127.0.0.1/', 'https://fcm.googleapis.com.example.org/a', 'https://fcm.googleapis.com@localhost/a'] as $bad) {
    try {
        $push->change($ctx, 'enable', $bad);
        $f->check(false, 'Untrusted destination');
    } catch (Fault $error) {
        $f->check($error->status === 400, 'Untrusted push destination refused');
    }
}
$push->change($ctx, 'enable', $endpoint);
$f->check($push->change($ctx, 'status', $endpoint)['enabled'], 'Opt-in recorded');
$f->check(!str_contains($f->sql('SELECT sealed_endpoint FROM web_push')->fetchColumn(), $endpoint), 'Endpoint sealed');
$f->check($push->change($ctx, 'wake', $endpoint) === [], 'No old alert');
$send = static function (string $destination) use ($f, $endpoint, $sender): int {
    $f->check($destination === $endpoint, 'Subscription round trip');
    $f->check((bool) preg_match('/^vapid t=[\w-]+\.[\w-]+\.[\w-]{86}, k=[\w-]{87}$/D',
        $sender->authorization($destination)), 'Signed wakeup');
    return 201;
};
foreach ([Operation::Receive, Operation::Contacts, Operation::Inbox, Operation::History] as $required) {
    $f->sql('DELETE FROM allowed_operation WHERE context_id = ? AND operation = ?', [$ctx, $required->operation()]);
    $f->check(!$push->tick(static fn () => throw new LogicException('Wake after permission withdrawal')),
        'Skip a subscription with incomplete permissions');
    try {
        $push->change($ctx, 'wake', $endpoint);
        throw new LogicException('Wake without access');
    } catch (Fault $error) {
        $f->check($error->status === 403, 'Recheck permissions on wake');
    }
    $grant('phone', $required);
    $f->sql('UPDATE web_push SET next_check = now()');
}
$f->check(!$push->change($ctx, 'visible', $endpoint.'-other')['enabled'], 'Unknown subscription cannot borrow visibility');
$f->check($push->change($ctx, 'visible', $endpoint)['enabled']
    && !$push->tick($send), 'A visible window gets first chance at ordinary receipt');
$f->check($push->change($ctx, 'hidden', $endpoint)['enabled']
    && $f->sql('SELECT foreground_until IS NULL FROM web_push')->fetchColumn(), 'Hide releases without waiting');
$push->change($ctx, 'visible', $endpoint);
$f->sql("UPDATE web_push SET foreground_until=now()-interval '1 second'");
// An abruptly closed tab cannot consume or permanently block the next wake.
foreach ([0, 429, 503] as $status) {
    $f->check($push->tick(static fn () => $status) && !$push->change($ctx, 'wake', $endpoint),
        'A transient push failure cannot expose a notification');
    $f->check(!$push->tick(static fn () => throw new LogicException('Immediate retry')),
        'A failed send backs off');
    $f->sql('UPDATE web_push SET next_check = now()');
}
$f->check($push->tick($send), 'Worker sent wakeup to test transport');
$requestId = (string) Uuid::v4();
$alert = $push->wake($ctx, $endpoint, $requestId);
$alertTarget = ['view'=>$ctx, 'contact'=>$active['contact_point_id'],
    'name'=>$f->sql('SELECT name FROM contact_point WHERE id=?', [$active['contact_point_id']])->fetchColumn()];
$f->check($alert === $alertTarget, 'Authorized contact name, no message preview');
$f->check($push->wake($ctx, $endpoint, $requestId) === $alert && !$push->change($ctx,'wake',$endpoint),
    'A lost response can be replayed without consuming another alert');
$f->sql('DELETE FROM allowed_contact WHERE context_id=? AND contact_id=?', [$ctx,$alert['contact']]);
$f->check(!$push->wake($ctx, $endpoint, $requestId), 'Losing access prevents replay');
$f->sql('INSERT INTO allowed_contact VALUES (?,?,?)', [$f->id('home'),$ctx,$alert['contact']]);
$f->sql('UPDATE push_wake_receipt SET expires_at=now() WHERE request_id=?', [$requestId]);
$f->check(!$push->wake($ctx, $endpoint, $requestId), 'An expired receipt reveals nothing');
try {
    $push->wake($ctx, $endpoint, 'invalid');
    $f->check(false, 'Malformed request ID');
} catch (Fault $error) {
    $f->check($error->status === 400, 'A request ID must be a random UUID');
}
$f->sql("UPDATE web_push SET next_check = now()");
$f->check(!$push->tick($send), 'No duplicate wakeup');
$push->change($ctx, 'disable', $endpoint);
$f->check(!$push->change($ctx, 'status', $endpoint)['enabled'] && !$push->change($ctx, 'wake', $endpoint), 'Opt-out honored');
foreach ([404, 410] as $status) {
    $push->change($ctx, 'enable', $endpoint);
    $f->check($push->tick(static fn () => $status) && !$push->change($ctx, 'status', $endpoint)['enabled'],
        'A missing subscription is removed');
    $f->check(!$push->tick($send) && !$push->change($ctx, 'wake', $endpoint),
        'An expired endpoint cannot receive another alert');
    $f->check($push->recover($ctx,$endpoint) === ['enabled'=>false,'replaceable'=>true]
        && !$push->change($ctx,'status',$endpoint)['enabled'], 'The old proof authorizes a replacement only');
    $push->change($ctx,'disable',$endpoint);
    $f->check($push->recover($ctx,$endpoint) === ['enabled'=>false], 'An explicit opt-out forgets a gone endpoint');
}

// Recovery keeps an existing opt-in of the same identity and never creates one.
$replaced = 'https://fcm.googleapis.com/fcm/send/replaced-subscription';
$rows = static fn (): int => (int) $f->sql('SELECT count(*) FROM web_push')->fetchColumn();
$f->check($push->recover($ctx, $endpoint) === ['enabled' => false] && $rows() === 0, 'Recovery never opts in');
$renewed = $f->id('phone-renewed');
$f->sql('INSERT INTO access_context (id, organization_id, actor_id, represented_id, client_id, session_id,
        delegation_id, source_id, channel, expires_at, budget_id)
    SELECT ?, organization_id, actor_id, represented_id, client_id, ?, delegation_id, source_id, channel,
        expires_at, budget_id FROM access_context WHERE id = ?', [$renewed, $f->id('phone-renewed.session'), $ctx]);
$f->sql('INSERT INTO allowed_operation SELECT ?, operation, major FROM allowed_operation WHERE context_id = ?',
    [$renewed, $ctx]);
$f->sql('INSERT INTO allowed_contact SELECT organization_id, ?, contact_id FROM allowed_contact WHERE context_id = ?',
    [$renewed, $ctx]);
$push->change($ctx,'enable',$endpoint);
$f->check($push->tick(static fn () => 410) && $rows() === 0, 'Rotation after a definitive provider refusal');
$fingerprint = hash('sha256',$endpoint);
$previous = 'sha256:'.$fingerprint;
$proof = $f->sql('SELECT * FROM push_replacement WHERE fingerprint=?',[$fingerprint])->fetch(PDO::FETCH_ASSOC);
$f->check($proof && count($proof) === 3 && !str_contains(json_encode($proof),$endpoint),
    'Gone subscriptions retain only the fingerprint, context and deadline');
$f->sql('UPDATE push_replacement SET context_id=? WHERE fingerprint=?', [$f->id('other'),$fingerprint]);
$f->check(!$push->recover($renewed,$replaced,$endpoint)['enabled']
    && !$push->recover($renewed,$replaced,$previous)['enabled'] && $rows() === 0,
    'Another identity cannot claim a gone endpoint');
$f->sql('UPDATE push_replacement SET context_id=? WHERE fingerprint=?', [$ctx,$fingerprint]);
$f->check(!$push->recover($renewed,$replaced)['enabled']
    && !$push->recover($renewed,$replaced,$endpoint.'-wrong')['enabled'] && $rows() === 0,
    'The exact former destination must be presented');
$f->check($push->recover($renewed,$replaced,$previous)['enabled'] && $rows() === 1
    && $push->change($renewed,'status',$replaced)['enabled']
    && !$push->change($renewed,'status',$endpoint)['enabled']
    && !$push->recover($renewed,$replaced.'-again',$endpoint)['enabled'],
    'A new sign-in can replace the gone endpoint exactly once');
$push->change($renewed,'disable',$replaced);
$push->change($ctx,'enable',$endpoint);
$push->quota($f->id('person'),static fn () => 410);
$f->check($push->recover($renewed,$endpoint) === ['enabled'=>false,'replaceable'=>true],
    'The quota sender also preserves replacement eligibility');
$f->sql('UPDATE push_replacement SET expires_at=now() WHERE fingerprint=?', [$fingerprint]);
$f->check(!$push->recover($renewed,$replaced,$endpoint)['enabled'] && $rows() === 0,
    'A day-old proof cannot restore an opt-in');
$push->change($ctx, 'enable', $endpoint);
$f->check($push->tick($send), 'Announced before the new sign-in');
$f->check($push->recover($renewed, $endpoint) === ['enabled' => true] && $rows() === 1
    && $push->change($renewed, 'status', $endpoint)['enabled'], 'A new sign-in keeps the opt-in');
$f->sql('UPDATE web_push SET next_check = now()');
$f->check(!$push->tick($send), 'Recovery repeats no notification');
$f->check($push->recover($renewed, $replaced, $endpoint) === ['enabled' => true] && $rows() === 1
    && $push->change($renewed, 'status', $replaced)['enabled'], 'A replaced endpoint keeps one opt-in');
$f->check($push->recover($renewed, $replaced, $endpoint) === ['enabled' => true] && $rows() === 1,
    'Recovery can be repeated');
$f->check($push->recover($renewed,$endpoint,'sha256:'.hash('sha256',$replaced))['enabled']
    && $push->recover($renewed,$replaced,$previous)['enabled'] && $rows() === 1,
    'An active registration may also be rotated by the browser-held fingerprint');
foreach ([[$previous,''],[$replaced,'sha256:'.str_repeat('A',64)],[$replaced,$previous.'x']] as [$next,$prior]) {
    try {
        $push->recover($renewed,$next,$prior);
        $f->check(false,'Invalid fingerprint accepted');
    } catch (Fault $error) {
        $f->check($error->status === 400, 'Only the previous destination can use a canonical fingerprint');
    }
}
$f->sql('UPDATE web_push SET context_id = ?', [$f->id('other')]);
$f->check($push->recover($ctx, $replaced) === ['enabled' => false]
    && $push->recover($ctx, $endpoint, $replaced) === ['enabled' => false]
    && $f->sql('SELECT context_id FROM web_push')->fetchColumn() === $f->id('other'),
    'Another identity cannot take over a subscription');
$f->sql('UPDATE web_push SET quota_wake = true');
$push->change($ctx, 'enable', $replaced);
$f->check(!$push->change($ctx, 'wake', $replaced), 'A newly enabled account inherits neither quota nor pending signals');
try {
    $push->recover($ctx, $endpoint, 'http://127.0.0.1/');
    $f->check(false, 'Untrusted previous destination');
} catch (Fault $error) {
    $f->check($error->status === 400, 'Untrusted previous destination refused');
}
$f->sql('DELETE FROM allowed_operation WHERE context_id = ? AND operation = ?', [$renewed, Operation::Receive->operation()]);
try {
    $push->recover($renewed, $replaced);
    $f->check(false, 'Recovery without access');
} catch (Fault $error) {
    $f->check($error->status === 403, 'Recovery rechecks permissions');
}
$f->sql('DELETE FROM web_push');
foreach (['allowed_operation', 'allowed_contact'] as $table) {
    $f->sql("DELETE FROM $table WHERE context_id = ?", [$renewed]);
}
$f->sql('DELETE FROM access_context WHERE id = ?', [$renewed]);

// A silent note, an ordinary message and a reply request are three different things.
$urgency = [];
$record = static function (string $destination, bool $urgent) use (&$urgency): int {
    $urgency[] = $urgent;
    return 201;
};
$again = fn () => $f->sql('UPDATE web_push SET next_check = now()');
$first = $incoming['message_id'];
$original = $f->sql('SELECT content, in_reply_to FROM message WHERE id = ?', [$first])->fetch(PDO::FETCH_ASSOC);
$push->change($ctx, 'enable', $endpoint);
$shown = [['contact'=>$alertTarget['contact'],'kind'=>'message'],['contact'=>$alertTarget['contact'],'kind'=>'reply']];
$f->sql('UPDATE message SET silent = true WHERE id = ?', [$first]);
$f->check($push->current($ctx,$endpoint,$shown)===[false,false], 'A silent note cannot retain a notification');
$f->check(!$push->tick($record) && !$push->change($ctx, 'wake', $endpoint), 'A silent note wakes nothing');
$f->sql('UPDATE message SET silent = false WHERE id = ?', [$first]);
$again();
$f->check($push->tick($record) && $urgency === [false]
    && $push->change($ctx, 'wake', $endpoint) === $alertTarget,
    'An ordinary message has normal priority');
$f->check($push->current($ctx,$endpoint,$shown)===[true,false]
    && $push->current($ctx,$endpoint.'2',$shown)===[false,false], 'Only the matching subscription keeps a visible message');

$second = $tool($active['credential'], Operation::Send,
    ['request_id' => $f->id('push-second')] + $reply)['structuredContent']['result'];
$simulated = $f->sql('SELECT 1 FROM delivery WHERE message_id = ?', [$second['id']])->fetchColumn();
$f->check((bool) $simulated, 'A newer ordinary message waits');
// Reuse two pending envelopes to exercise ordering independently of receipt.
(function () use ($f,$push,$call,$ctx,$endpoint,$alertTarget,$first,$second,$original,$incoming): void {
    $later = $second['id'];
    $saved = $f->sql('SELECT content, in_reply_to FROM message WHERE id=?',[$later])->fetch(PDO::FETCH_ASSOC);
    $expect = function (?string $kind) use ($f,$push,$ctx,$endpoint,$alertTarget): ?string {
        $f->sql('UPDATE web_push SET last_delivery=NULL, next_check=now()');
        $send = static function (string $destination, bool $urgent) use ($f,$endpoint,$kind): int {
            $f->check($kind !== null && $destination === $endpoint && $urgent === ($kind === 'reply'),
                'Only a reply request is urgent, routine progress never reaches the provider');
            return 201;
        };
        $f->check($push->tick($send) === ($kind !== null),'Only eligible messages queue a wake');
        $kinds = ['message','reply','start','progress','result'];
        $visible = array_map(fn ($stage)=>['contact'=>$alertTarget['contact'],'kind'=>$stage],$kinds);
        $f->check($push->current($ctx,$endpoint,$visible) === array_map(fn ($stage)=>$stage===$kind,$kinds),
            'Routine reports neither keep an old notice nor replace a valid one');
        if ($kind === null) {
            $f->check($f->sql("SELECT last_delivery IS NULL AND next_check <= clock_timestamp()
                AND pending_wakes='{}'::jsonb FROM web_push")->fetchColumn(),
                'Routine work alone never claims a subscription or advances its cursor');
            return null;
        }
        $receipt = (string) Uuid::v4();
        $expected = $alertTarget + match ($kind) {
            'message'=>[], 'reply'=>['reply'=>true], 'result'=>['phase'=>'result'],
        };
        $f->check($push->wake($ctx,$endpoint,$receipt) === $expected
            && $push->wake($ctx,$endpoint,$receipt) === $expected,'Exact eligible alert on retry: '.$kind);
        return $receipt;
    };
    $update = function (string $id,?string $parent,string $state) use ($f): void {
        $content = ['text'=>'Private report','version'=>1,'type'=>'text',
            'operation'=>['state'=>$state,'title'=>'Private operation','label'=>'Private reason','percent'=>35]];
        $f->sql('UPDATE message SET content=?::jsonb, in_reply_to=? WHERE id=?',
            [json_encode($content,JSON_THROW_ON_ERROR),$parent,$id]);
    };
    // A newer start must not hide an ordinary message, a result or a question.
    $update($later,null,'running');
    $prior = $expect('message');
    $update($first,$original['in_reply_to'],'completed');
    $expect('result');
    $f->sql("UPDATE message SET content=?::jsonb, in_reply_to=NULL WHERE id=?",
        ['{"type":"text","version":1,"text":"Question","form":[{"id":"note","kind":"text","label":"Note"}]}',$first]);
    $expect('reply');
    $batch = $call(Operation::Inbox,['scope'=>'all'])['items'];
    $f->check(array_column($batch,'alert','message_id')===[$first=>'reply'],
        'Only the open decision warrants an exact extra read behind progress');
    // Also reject the presentation at the alert boundary even if silence is absent.
    $f->sql("UPDATE message SET content=jsonb_set(content,'{form,0,plan}',?::jsonb) WHERE id=?",
        ['{"key":"READ","preview":"Read only"}',$first]);
    $expect(null);
    $f->check(!array_column($call(Operation::Inbox,['scope'=>'all'])['items'],'alert'),
        'A read-only plan cannot select a foreground alert');
    $update($first,null,'running');
    $update($later,$first,'running');
    $expect(null);
    // Simulate a queued signal and a lost response from before the policy change.
    $f->sql("UPDATE web_push SET pending_wakes=jsonb_build_object(?::text,'message'::text)",[$incoming['id']]);
    $f->check(!$push->wake($ctx,$endpoint,$prior) && !$push->change($ctx,'wake',$endpoint),
        'An earlier work signal cannot produce an alert on replay or first wake');
    $update($first,$original['in_reply_to'],'running');
    $update($later,$original['in_reply_to'],'waiting');
    $expect(null);
    $items = $call(Operation::Inbox,['contact_point_id'=>$alertTarget['contact']])['items'];
    $f->check(array_column($items,'message_id') === [$first,$later]
        && array_column($items,'text') === ['Private report','Private report'],
        'Both reports remain available for normal synchronization');
    $update($first,null,'running');
    foreach (['completed','failed','cancelled'] as $state) {
        $update($later,$first,$state);
        $receipt = $expect('result');
    }
    $f->sql('UPDATE message SET silent=true WHERE id=?',[$later]);
    $f->check(!$push->wake($ctx,$endpoint,$receipt),'A retry still honors silence');
    foreach ([$first=>$original,$later=>$saved] as $id=>$row) {
        $f->sql('UPDATE message SET content=?::jsonb, in_reply_to=?, silent=false WHERE id=?',
            [$row['content'],$row['in_reply_to'],$id]);
    }
})();
$f->sql('UPDATE message SET in_reply_to = NULL, content = content || ?::jsonb WHERE id = ?',
    ['{"form":[{"id":"choice","kind":"single","label":"Choice","options":["One","Two"]}]}', $first]);
$f->sql('UPDATE web_push SET last_delivery = NULL');
$again();
$urgency = [];
$f->check($push->tick($record) && $urgency === [true]
    && ($push->change($ctx, 'wake', $endpoint)['reply'] ?? false), 'A reply request goes first');
$f->check($push->current($ctx,$endpoint,$shown)===[true,true], 'An unrelated update does not retire the pending action');
$again();
$f->check($push->tick($record) && $urgency === [true, false]
    && !isset($push->change($ctx, 'wake', $endpoint)['reply']), 'The newer ordinary message follows');
$again();
$f->check(!$push->tick($record), 'Neither is announced twice');

// Two sends, a quota threshold and a reconnected browser before the first worker read.
$f->sql('UPDATE web_push SET last_delivery = NULL, next_check = now()');
$urgency = [];
$f->check($push->tick($record), 'Delayed reply signal sent');
$again();
$f->check($push->tick($record) && $urgency === [true,false], 'Ordinary signal followed before a wake');
$f->sql('UPDATE web_push SET quota_wake = true');
$push->recover($ctx, $endpoint);
$lostQuestion = (string) Uuid::v4();
$push->wake($ctx,$endpoint,$lostQuestion);
$f->check($push->wake($ctx,$endpoint,$lostQuestion) === ($alertTarget+['reply'=>true]),
    'A lost wake response retains the outstanding question and session name');
$lostQuota = (string) Uuid::v4();
$push->wake($ctx,$endpoint,$lostQuota);
$f->check($push->wake($ctx,$endpoint,$lostQuota) === ['view'=>$ctx,'quota'=>true], 'Quota still follows on retry');
$f->check($push->change($ctx, 'wake', $endpoint) === $alertTarget
    && !$push->change($ctx, 'wake', $endpoint), 'Ordinary signal is served exactly once');

$f->sql('UPDATE message SET silent = true WHERE id = ?', [$second['id']]);
$f->sql('UPDATE web_push SET last_delivery = NULL, next_check = now()');
$f->check($push->tick($record), 'A question is still open when queued');
$f->sql("INSERT INTO form_resolution (message_id, organization_id, source_id, request_id, expires_at, resolution)
    SELECT id, organization_id, target_id, ?, now() + interval '1 minute', 'handled' FROM message WHERE id = ?",
    [$f->id('push-resolution'), $first]);
$f->check(!$push->wake($ctx,$endpoint,$lostQuestion), 'A resolved question is no longer replayable');
$f->check($push->current($ctx,$endpoint,$shown)===[false,false], 'A resolved question and a silent note leave no badge');
$f->check(!$push->wake($ctx,$endpoint,(string) Uuid::v4()), 'No fallback message when closed in flight');
$f->sql('UPDATE web_push SET last_delivery = NULL');
$again();
$urgency = [];
$f->check(!$push->tick($record) && !$urgency, 'A resolved request produces no new alert');
$f->sql('DELETE FROM form_resolution WHERE message_id = ?', [$first]);
$deadlineBefore = $f->sql('SELECT expires_at FROM message WHERE id=?', [$first])->fetchColumn();
$again();
$f->check($push->tick($record), 'The request is live when sent');
$f->sql("UPDATE message SET expires_at=now()-interval '1 second' WHERE id=?", [$first]);
$f->check(!$push->change($ctx, 'wake', $endpoint), 'A queued request expires before the wake');
$f->sql('UPDATE message SET expires_at=? WHERE id=?', [$deadlineBefore,$first]);
$f->sql('UPDATE web_push SET last_delivery=NULL');
$urgency = [];

// Keep both deliveries pending to isolate the interaction checks from receipt.
$savedSecond = $f->sql('SELECT content, in_reply_to FROM message WHERE id=?', [$second['id']])->fetch(PDO::FETCH_ASSOC);
$f->sql("UPDATE message SET in_reply_to=?, content=content || ?::jsonb WHERE id=?",
    [$first,'{"answers":[{"id":"choice","values":["One"]}]}',$second['id']]);
$again();
$f->check(!$push->tick($record) && !$urgency, 'An answered request cannot alert as an ordinary message');
$f->sql('UPDATE message SET content=?::jsonb, in_reply_to=? WHERE id=?',
    [$savedSecond['content'],$savedSecond['in_reply_to'],$second['id']]);
foreach (['plan','action'] as $card) {
    $setCard = static function (string $id, string $key, int $version) use ($card, $f): void {
        $form = [['id'=>'decision',$card=>['key'=>$key, 'version'=>$version]]];
        $f->sql('UPDATE message SET in_reply_to=NULL, content=content || ?::jsonb WHERE id=?',
            [json_encode(['form'=>$form],JSON_THROW_ON_ERROR), $id]);
    };
    $setCard($first, 'AB', 1);
    $setCard($second['id'], 'CD', 2);
    $f->sql('UPDATE web_push SET last_delivery=NULL, next_check=now()');
    $f->check($push->tick($record), 'An unrelated card leaves the first '.$card.' active');
    $setCard($second['id'], 'AB', 2);
    $f->check(!$push->change($ctx, 'wake', $endpoint), 'A replaced '.$card.' is dropped from the queue');
    $f->sql('UPDATE web_push SET last_delivery=NULL, next_check=now()');
    $f->check(!$push->tick($record), 'A replaced '.$card.' produces no new alert');
    $f->check($f->sql("SELECT count(*) FROM delivery WHERE message_id IN (?,?) AND state='recorded'",
        [$first,$second['id']])->fetchColumn() === 2, 'Both cards remain pending for ordinary receipt');
}
$f->sql('UPDATE message SET content=?::jsonb, in_reply_to=? WHERE id=?',
    [$savedSecond['content'],$savedSecond['in_reply_to'],$second['id']]);
$f->sql('UPDATE message SET content = ?::jsonb, in_reply_to = ? WHERE id = ?',
    [$original['content'], $original['in_reply_to'], $first]);
// More than one page pending. Neither the old page nor a newer ordinary item hides a question.
$extra = [];
for ($n = 0; $n < 22; ++$n) {
    $extra[] = $tool($active['credential'], Operation::Send,
        ['request_id' => $f->id('push-backlog-'.$n)] + $reply)['structuredContent']['result']['id'];
}
$f->sql('UPDATE message SET in_reply_to = NULL, content = content || ?::jsonb WHERE id = ?',
    ['{"form":[{"id":"choice","kind":"single","label":"Choice","options":["One","Two"]}]}', $extra[20]]);
$f->sql('UPDATE web_push SET last_delivery = NULL, next_check = now()');
$urgency = [];
$f->check($push->tick($record) && $urgency === [true]
    && ($push->change($ctx, 'wake', $endpoint)['reply'] ?? false), 'A request after a full ordinary page wins');
$again();
$f->check($push->tick($record) && $urgency === [true,false]
    && $push->change($ctx, 'wake', $endpoint) === $alertTarget,
    'Only newer ordinary messages follow');
$again();
$f->check(!$push->tick($record), 'An older unread page alone causes no repeated notification');
$f->sql("UPDATE delivery SET state='received',unopened=true WHERE message_id=?",[$extra[20]]);
$f->check($push->current($ctx,$endpoint,$shown)===[true,true], 'A deferred receipt keeps an unread action visible');
$f->sql('UPDATE delivery SET unopened=false WHERE message_id=?',[$extra[20]]);
$f->check($push->current($ctx,$endpoint,$shown)===[true,false], 'Actually opening the action retires it independently');
foreach (['message_audit'=>'message_id','delivery'=>'message_id','message'=>'id'] as $table=>$field) {
    $f->sql("DELETE FROM $table WHERE $field = ANY(?::uuid[])", ['{'.implode(',', $extra).'}']);
}
// Keep the surrounding inbox scenario on its original two messages.
$f->sql('DELETE FROM message_audit WHERE message_id = ?', [$second['id']]);
$f->sql('DELETE FROM delivery WHERE message_id = ?', [$second['id']]);
$f->sql('DELETE FROM message WHERE id = ?', [$second['id']]);
$f->sql('DELETE FROM web_push');
