<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

// Runs after forms.php with the same session, phone and helpers.
use Sowapps\SoHub\Protocol\Operation;

$lots = [['name' => '1 · Search', 'result' => 'Find by title', 'duration' => '10 min', 'style' => 'opening']];
$planOf = static fn (string $key, int $version, array $more = []) => $more + ['key' => $key, 'version' => $version,
    'title' => 'Find a document', 'objective' => 'Read it from the phone', 'duration' => '25–40 min', 'progress' => '40 % → 55 %', 'lots' => $lots];
$decision = static fn (array $plan, array $more = []) => [$more + ['id' => 'decision', 'label' => 'Plan '.$plan['key'].' · version '.$plan['version'],
    'kind' => 'single', 'required' => true, 'options' => ['GO'], 'plan' => $plan]];

foreach ([
    'label from another version' => $decision($planOf('AB', 2), ['label'=>'Plan AB · version 1']),
    'plan without a GO option' => $decision($planOf('AB', 1), ['options' => ['Yes', 'No']]),
    'single non-GO option' => $decision($planOf('AB', 1), ['options' => ['Revise']]),
    'ordinary question disguised as plan' => [array_diff_key($decision($planOf('AB', 1))[0], ['plan'=>true])],
    'plan with another identifier' => $decision($planOf('AB', 1), ['id' => 'choice']),
    'optional plan' => $decision($planOf('AB', 1), ['required' => false]),
    'plan beside another question' => [...$decision($planOf('AB', 1)), $questions[0]],
    'unknown lot style' => $decision($planOf('AB', 1, ['lots' => [['name'=>'A','duration'=>'1','result'=>'B','style'=>'fake']]])),
    'plan without lots' => $decision($planOf('AB', 1, ['lots' => []])),
    'plan with a line break' => $decision($planOf('AB', 1, ['title' => "Two\nlines"])),
    'plan with an unknown field' => $decision($planOf('AB', 1, ['command' => 'deploy'])),
    'plan version zero' => $decision($planOf('AB', 0)),
    'missing night choice' => $decision($planOf('AB',1,['night_start'=>'23:00'])),
    'wrong night hour' => $decision($planOf('AB',1,['night_start'=>'22:00']),['options'=>['GO','GON']]),
    'implicit night hour' => $decision($planOf('AB',1,['night_start'=>true]),['options'=>['GO','GON']]),
    'extra night option' => $decision($planOf('AB',1,['night_start'=>'23:00']),['options'=>['GO','GON','Other']]),
    'night on preview' => $decision($planOf('AB',1,['night_start'=>'23:00','preview'=>'Read']),['options'=>['GO','GON']]),
    'empty preview' => $decision($planOf('AB', 1, ['preview'=>''])),
    'disabled schedule on active GO' => $decision($planOf('AB',1,['schedule_unavailable'=>['time'=>'23:00','reason'=>'Unavailable']])),
    'invalid hour' => $decision($planOf('AB',1,['preview'=>'Read','schedule_unavailable'=>['time'=>'24:00','reason'=>'No']])),
    'invalid reason' => $decision($planOf('AB',1,['preview'=>'Read','schedule_unavailable'=>['time'=>'21:30','reason'=>'  ']])),
    'blank preview' => $decision($planOf('AB', 1, ['preview'=>'  '])),
    'multiline preview' => $decision($planOf('AB', 1, ['preview'=>"Two\nlines"])),
    'bidi control in preview' => $decision($planOf('AB', 1, ['preview'=>"Left\u{202e}"])),
    'overlong preview' => $decision($planOf('AB', 1, ['preview'=>str_repeat('é',241)])),
    'boolean preview' => $decision($planOf('AB', 1, ['preview'=>true])),
    'null preview' => $decision($planOf('AB', 1, ['preview'=>null])),
] as $name => $form) {
    $refused($name, $asked('plan.'.$name, $question($form)));
}
$go = static fn (array $message, string $key, int $version) => ['in_reply_to' => $message['id'],
    'content' => $text("Plan $key · version $version: \"GO\"") + ['answers' => [['id' => 'decision', 'values' => ['GO']]]]];
$later = static fn () => usleep(2000);

$firstPlan = $ask('plan.one', $decision($planOf('AB', 1)));
$deliver();
$view = $find($firstPlan['id']);
$f->check($view['content']['form'][0]['plan']['version'] === 1 && $view['content']['form'][0]['plan']['lots'] == $lots, 'The phone receives the described plan');
$later();
$secondPlan = $ask('plan.two', $decision($planOf('AB', 2), ['options'=>['GO', 'Revise']]));
$deliver();
$f->check(!empty($find($firstPlan['id'])['superseded']) && !isset($find($secondPlan['id'])['superseded']),
    'An older card is inactive even if the current version is outside the visible window');
$call(Operation::Send, $go($firstPlan, 'AB', 1), 409, request: $f->id('plan.go.old'));
$call(Operation::Send, $reply($secondPlan['id'], [['id'=>'decision', 'values'=>['Revise']]],
    'Plan AB · version 2: "Revise"'), 400, request: $f->id('plan.legacy.revise'));
$approved = $call(Operation::Send, $go($secondPlan, 'AB', 2), 202, request: $f->id('plan.go'));
$f->check($call(Operation::Send, $go($secondPlan, 'AB', 2), 200, request: $f->id('plan.go')) === $approved, 'A lost confirmation returns the same GO');
$call(Operation::Send, $go($secondPlan, 'AB', 2), 409, request: $f->id('plan.go.twice'));

$later();
$thirdPlan = $ask('plan.three', $decision($planOf('CD', 1)));
$deliver();
$later();
$call(Operation::Send, ['target' => ['kind' => 'contact_point', 'id' => $room], 'content' => $text('Change the first lot')], 202,
    request: $f->id('plan.text'));
$later();
$fourthPlan = $ask('plan.four', $decision($planOf('CD', 2)), ['parts'=>['interaction'], 'caption'=>true]);
$deliver();
$f->check($find($fourthPlan['id'])['content']['form'][0]['options'] === ['GO'], 'One GO on a composite plan');
$call(Operation::Send, $go($thirdPlan, 'CD', 1), 409, request: $f->id('plan.go.aside'));
$later();
$call(Operation::Send, ['target' => ['kind' => 'contact_point', 'id' => $room], 'content' => $text('The button is missing')], 202,
    request: $f->id('plan.text.after'));
$call(Operation::Send, $go($fourthPlan, 'CD', 2), 404, 'other', request: $f->id('plan.go.other'));
$call(Operation::Send, $go($fourthPlan, 'CD', 2), 202, request: $f->id('plan.go.revised'));
// A GO given in time stays valid while the agent finishes its current task.
$waitingGo = $f->sql("SELECT id FROM message WHERE request_id = ?", [$f->id('plan.go.revised')])->fetchColumn();
$f->sql("UPDATE message SET expires_at = clock_timestamp() + interval '2 minutes' WHERE id = ?", [$waitingGo]);
(new \Sowapps\SoHub\Infrastructure\Queue\HeldMessages(new \Sowapps\SoHub\Infrastructure\Database($db)))->tick();
$f->check($f->sql("SELECT expires_at > clock_timestamp() + interval '10 minutes' FROM message WHERE id = ?", [$waitingGo])->fetchColumn(),
    'A waiting GO is renewed');
$f->check((int) $f->sql("SELECT count(*) FROM message WHERE jsonb_exists(content, 'answers') AND content->>'text' LIKE 'Plan %GO\"'")->fetchColumn() === 2,
    'Only the two current versions were approved');

// Several later messages surround the plans. Filter before taking the page.
$recent = $call(Operation::History, ['limit'=>1] + $interactions);
$f->check(array_column($recent['items'], 'id') === [$fourthPlan['id']]
    && $recent['items'][0]['answered_by'] === $waitingGo, 'Last interaction points to the exact answered plan');
$cursor = ['cursor'=>$recent['next_cursor']];
$older = $call(Operation::History, $cursor + $interactions)['items'];
$f->check(array_slice(array_column($older, 'id'), 0, 3) === [$thirdPlan['id'], $secondPlan['id'], $firstPlan['id']]
    && $older[1]['content']['form'][0]['plan']['version'] === 2 && $older[1]['answered_by'] === $approved['id'],
    'Earlier revisions keep their decision and order across pages');
$call(Operation::History, $cursor + ['category'=>'media'] + $interactions, 400);
$call(Operation::History, $cursor + array_diff_key($interactions, ['category'=>true]), 400);
$call(Operation::History, $cursor + ['query'=>'name'] + $interactions, 400);
$f->check(!$call(Operation::History, $interactions, actor:'other')['items'], 'A different browser sees no plan');
$f->check($recent['ongoing'] === ['id'=>$waitingGo,'title'=>'Find a document','state'=>'approved','plan_id'=>$fourthPlan['id'],'pending'=>true]
    && $call(Operation::History, $cursor + $interactions)['ongoing'] === $recent['ongoing'],
    'Only the latest GO is current across history pages');
require __DIR__.'/operations.php';

require __DIR__.'/resolution.php';

// A read-only replacement retires the old decision even before it reaches the phone.
$previous = $ask('preview.previous',$decision($planOf('READ',1)));
$deliver();
$before = $call(Operation::History,$interactions)['ongoing'];
$unread = fn () => array_column($call(Operation::Contacts,['sessions'=>'retained'])['items'],'unread','id')[$room];
$count = $unread();
$readOnly = $planOf('READ',2,['preview'=>str_repeat('é',240),'schedule_unavailable'=>['time'=>'23:00','reason'=>'Unavailable']]);
$previewCard = $ask('preview.card',$decision($readOnly));
$f->check($ask('preview.card',$decision($readOnly)) === $previewCard, 'Retry retains the same read-only card');
$refused('cannot remove preview on replay',$asked('preview.card',$question($decision($planOf('READ',2)))));
$call(Operation::Send,$go($previous,'READ',1),409);
$id = $previewCard['id'];
$f->check($find($previous['id'])['superseded'] && !isset($find($id)['content'])
    && $unread()===$count, 'Replacement is already effective, with no unread or disclosure');
$pending = array_column($call(Operation::Inbox,['scope'=>'all'])['items'], null, 'message_id')[$id];
$f->check(!isset($pending['alert']), 'The preview syncs without selecting a toast');
$call(Operation::Receive,['delivery_id'=>$pending['id'],'presentation'=>'deferred'],revision:$pending['revision']);
$page = $call(Operation::History,['message_id'=>$id]+$interactions);
foreach ([$find($id),$page['items'][0],$call(Operation::Message,['message_id'=>$id])] as $item) {
    $f->check($item['content']['form'][0]['plan']==$readOnly && $item['resolution']==='closed'
        && $item['question_until']===$item['created_at'] && !isset($item['answered_by']) && !isset($item['unopened']),
        'History, Interactions and get expose the same closed, unanswered plan');
}
$call(Operation::Send,$go($previewCard,'READ',2),409);
$reject($resolution($previewCard,'handled','preview'),'interaction_closed');
$f->check($unread()===$count && $page['ongoing']===$before
    && !$f->sql('SELECT 1 FROM message WHERE in_reply_to=?',[$id])->fetchColumn()
    && !$f->sql('SELECT 1 FROM form_resolution WHERE message_id=?',[$id])->fetchColumn(),
    'No unread, operation, stored decision or synthetic resolution');
$nextCard = $ask('preview.next',$decision($planOf('READ',3)));
$deliver();
$call(Operation::Send,$go($previewCard,'READ',2),409);
$call(Operation::Send,$go($nextCard,'READ',3),202);
$call(Operation::Send,$go($nextCard,'READ',3),409);

// A later start is one complete answer, separate from immediate approval.
$nightValues = ['options'=>['GO','GON']];
$nightReply = static fn ($card,$version) => $reply($card['id'],[['id'=>'decision','values'=>['GON']]],
    'Plan NIGHT · version '.$version.': "GON"');
$legacy = $ask('night.legacy',$decision($planOf('NIGHT',1),$nightValues));
$deliver();
$call(Operation::Send,$nightReply($legacy,1),400);
$nightPlan = static fn ($version) => $decision($planOf('NIGHT',$version,['night_start'=>'23:00']),$nightValues);
$oldOffer = $ask('night.old',$nightPlan(2));
$deliver();
$offer = $ask('night.offer',$nightPlan(3));
$deliver();
$call(Operation::Send,$nightReply($oldOffer,2),409);
$call(Operation::Send,$nightReply($offer,2),400);
$call(Operation::Send,$reply($offer['id'],[['id'=>'decision','values'=>['GO','GON']]],'Both'),400);
$prior = $call(Operation::History,$interactions)['ongoing'] ?? null;
$answer = $nightReply($offer,3);
$laterReceipt = $call(Operation::Send,$answer,202,request:$f->id('night.answer'));
$f->check($call(Operation::Send,$answer,200,request:$f->id('night.answer'))===$laterReceipt,
    'A repeated night intent recovers its own receipt');
$f->check($find($offer['id'])['answered_by']===$laterReceipt['id']
    && $find($laterReceipt['id'])['content']['answers']===$answer['content']['answers']
    && ($call(Operation::History,$interactions)['ongoing'] ?? null)===$prior,
    'The exact deferred answer closes the proposal without opening an immediate operation');
$call(Operation::Send,$go($offer,'NIGHT',3),409);
$immediate = $ask('night.now',$nightPlan(4));
$deliver();
$goNow = $call(Operation::Send,$go($immediate,'NIGHT',4),202);
$f->check($call(Operation::History,$interactions)['ongoing']['id']===$goNow['id'],
    'GO on the same kind of offer remains immediate');
$call(Operation::Send,$nightReply($immediate,4),409);
