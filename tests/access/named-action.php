<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Protocol\Operation;

// The real session MCP, original phone and storage. No deployment endpoint exists.
$button = static fn (int $version) => [
    'id'=>'action', 'label'=>'Studio v1.2.'.$version, 'kind'=>'single', 'required'=>true,
    'options'=>['Mettre en production'], 'action'=>['key'=>'studio-main', 'version'=>$version],
];
$press = static fn ($item, $version) => $reply($item['id'], [['id'=>'action','values'=>['Mettre en production']]],
    'Studio v1.2.'.$version.': "Mettre en production"');
foreach ([
    'empty' => ['options'=>[]],
    'plan-only' => ['options'=>[' go ']],
    'two' => ['options'=>['Send','Cancel']],
    'long' => ['options'=>[str_repeat('X',81)]],
    'optional' => ['required'=>false],
    'extra' => ['action'=>['key'=>'studio','version'=>2,'command'=>'deploy']],
    'key' => ['action'=>['key'=>'Not a key','version'=>2]],
    'zero' => ['action'=>['key'=>'studio','version'=>0]],
    'plan' => ['plan'=>['key'=>'test','version'=>1,'title'=>'Test','duration'=>'5 min','progress'=>'0%',
        'lots'=>[['name'=>'Check','result'=>'Proof','duration'=>'5 min']]]],
    'id' => ['id'=>'decision'],
    'text' => ['kind'=>'text'],
] as $case=>$badButton) {
    $refused($case, $asked('button.bad.'.$case, $question([$badButton + $button(1)])));
}
$refused('not first', $asked('button.late', $question([$questions[0],$button(1)])));
$oldAction = $ask('button.old', [$button(1)]);
$deliver();
$liveAction = $ask('button.live', [$button(2)]);
$f->check($ask('button.live', [$button(2)]) === $liveAction, 'Identical publication retries return one action');
// An old view is still open, before the newer publication reaches the phone.
$call(Operation::Send, $press($oldAction,1), 409, request:$f->id('button.beforeRefresh'));
$f->check(!$f->sql('SELECT 1 FROM message WHERE in_reply_to=?', [$oldAction['id']])->fetchColumn(),
    'A stale view cannot submit an action even before receipt of its replacement');
$deliver();
$refused('old revision', $asked('button.back', $question([$button(1)])));
$refused('duplicate revision', $asked('button.same', $question([$button(2)])));
$f->check($find($oldAction['id'])['superseded'] && empty($find($liveAction['id'])['superseded']), 'Only the current revision is active');
$call(Operation::Send, $press($oldAction,1), 409, request:$f->id('button.oldPress'));
$call(Operation::Send, $press($liveAction,1), 400, request:$f->id('button.wrongSubject'));
$call(Operation::Send, $press($liveAction,2), 404, 'other', request:$f->id('button.other'));
$call(Operation::Send, $reply($liveAction['id'], [['id'=>'action','values'=>['GO']]], 'Studio v1.2.2: "GO"'), 400, request:$f->id('button.go'));
$accepted = $call(Operation::Send, $press($liveAction,2), 202, request:$f->id('button.press'));
$same = $call(Operation::Send, $press($liveAction,2), 200, request:$f->id('button.press'));
$f->check($same['id'] === $accepted['id'] && $find($liveAction['id'])['answered_by'] === $accepted['id'], 'Same parent, same receipt');
$call(Operation::Send, $press($liveAction,2), 409, request:$f->id('button.twice'));
$receipt = $accepted['deliveries'][0];
$returned = $effect(Operation::Dispatch, ['delivery_id'=>$receipt['id'],'instance'=>$f->id('outbound.run')],
    $receipt['revision'], $key);
$f->check($returned['message_id'] === $accepted['id'] && $returned['content']['text'] === 'Studio v1.2.2: "Mettre en production"'
    && $returned['content']['answers'] == [['id'=>'action','values'=>['Mettre en production']]], 'Original session receives the one named decision');
$effect(Operation::Acknowledge, ['delivery_id'=>$receipt['id'],'attempt_id'=>$returned['attempt_id'],
    'evidence'=>'transmitted'], $returned['revision'], $key);
$withFields = $ask('button.fields', [$button(3),$questions[0]]);
$deliver();
$call(Operation::Send, $press($withFields,3), 400, request:$f->id('button.missing'));
$filled = $press($withFields,3);
$filled['content']['answers'][] = ['id'=>'name','values'=>['Ada']];
$filled['content']['text'] .= "\nYour name: \"Ada\"";
$call(Operation::Send, $filled, 202, request:$f->id('button.filled'));
$expiredAction = $ask('button.expired', [$button(4)]);
$deliver();
$f->sql("UPDATE message SET expires_at=clock_timestamp()-interval '1 second' WHERE id=?", [$expiredAction['id']]);
$call(Operation::Send, $press($expiredAction,4), 410, request:$f->id('button.delay'));
echo "Named action, single response, revision, owner, required field and expiry passed.\n";
