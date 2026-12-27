<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Protocol\Operation;

// Use the original session MCP and phone. No approval or reply is manufactured.
$resolution = fn (array $item, string $state, string $name) => [
    'request_id' => $f->id('resolve.'.$name), 'expires_at' => $f->ids['write_time'],
    'input' => ['message_id' => $item['id'], 'resolution' => $state],
];
$resolve = fn (array $intent) => $tool($enabled['credential'], Operation::Resolve, $intent);
$reject = function (array $intent, string $code) use ($resolve, $f): void {
    $failure = $resolve($intent);
    $f->check($failure['isError'] && json_decode($failure['content'][0]['text'], true)['error']['code'] === $code,
        'Expected resolution refusal: '.$code);
};
$keyboard = $ask('keyboard.plan', $decision($planOf('EF', 1)));
$otherPlan = $ask('independent.plan', $decision($planOf('GH', 1)));
$deliver();
$handled = $resolution($keyboard, 'handled', 'keyboard');
$call(Operation::Resolve, $handled['input'], 404);
$call(Operation::Resolve, $handled['input'], 404, bearer:$key);
$f->check($tool($active['credential'], Operation::Resolve, $handled)['isError'], 'A different session cannot close this card');
$reject($resolution($keyboard, 'GO', 'fake'), 'invalid_input');
$reject(['expires_at'=>'2020-01-01T00:00:00Z'] + $handled, 'expired');
$reject($resolution($posted['structuredContent']['result'], 'closed', 'text'), 'not_found');
$reject($resolution($thirdPlan, 'closed', 'old'), 'plan_set_aside');
$reject($resolution($fourthPlan, 'handled', 'answered'), 'already_answered');
$reject($resolution($expiredAction, 'closed', 'late'), 'expired');
$db->exec('LISTEN sohub_change');
$confirmed = $resolve($handled);
$notified = [];
foreach ([1, 2] as $signal) {
    $notice = json_decode($db->getNotify(PDO::FETCH_ASSOC, 500)['payload'], true);
    $f->check(array_keys($notice) === ['o','p'], 'The refresh signal contains no form data');
    $notified[] = $notice['p'];
}
$f->check(!$confirmed['isError'] && $confirmed['structuredContent']['result'] === ['id'=>$keyboard['id'], 'resolution'=>'handled']
    && $resolve($handled) === $confirmed, 'The same external resolution returns its original receipt');
$f->check(!array_diff([$phonePoint, $room], $notified) && !$db->getNotify(PDO::FETCH_ASSOC, 50),
    'The original participants receive one refresh each, even with a retry');
$db->exec('UNLISTEN sohub_change');
$reject($resolution($keyboard, 'closed', 'keyboard'), 'request_conflict');
$reject($resolution($otherPlan, 'handled', 'keyboard'), 'request_conflict');
$reject($resolution($keyboard, 'closed', 'new'), 'interaction_closed');
$call(Operation::Send, $go($keyboard, 'EF', 1), 409, request:$f->id('stale.go'));
$drawer = $call(Operation::History, ['message_id'=>$keyboard['id']] + $interactions)['items'][0];
$detail = $call(Operation::Message, ['message_id'=>$keyboard['id']]);
foreach ([$drawer, $detail, $find($keyboard['id'])] as $entry) {
    $f->check($entry['resolution'] === 'handled' && !isset($entry['answered_by'])
        && $entry['content']['form'][0]['plan']['key'] === 'EF', 'Keep the exact original card and its external resolution');
}
$call(Operation::Send, $go($otherPlan, 'GH', 1), 202, request:$f->id('independent.go'));
$revision = $ask('keyboard.revision', $decision($planOf('EF', 2)));
$closedQuestion = $ask('withdrawn.question');
$closedAction = $ask('withdrawn.action', [$button(5)]);
$f->check(!$resolve($resolution($closedQuestion, 'closed', 'question'))['isError']
    && !isset($find($closedQuestion['id'])['resolution']), 'An early closure cannot expose a pending form');
$deliver();
$f->check(!$resolve($resolution($closedAction, 'closed', 'action'))['isError']
    && $find($closedAction['id'])['resolution'] === 'closed' && $find($closedQuestion['id'])['resolution'] === 'closed',
    'Questions and named actions can be withdrawn');
$call(Operation::Send, $reply($closedQuestion['id'], $good), 409, request:$f->id('stale.question'));
$call(Operation::Send, $press($closedAction,5), 409, request:$f->id('stale.action'));
$call(Operation::Send, $go($revision, 'EF', 2), 202, request:$f->id('fresh.go'));
$f->check(!$f->sql('SELECT 1 FROM message WHERE in_reply_to IN (?,?,?)',
    [$keyboard['id'], $closedAction['id'], $closedQuestion['id']])->fetchColumn(), 'No fabricated or stale answer was stored');
echo "External resolution, withdrawal, identical retry, sender, revision and stale phone checks passed.\n";
