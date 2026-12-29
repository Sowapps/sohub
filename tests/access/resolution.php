<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Protocol\Operation;
use Sowapps\SoHub\Infrastructure\{CurrentAccess, Database, FilesystemImages, Services};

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

// A phone that started answering before another transaction committed must
// read a fresh snapshot after the delivery lock or the person's decision lock.
$blockedAnswer = function (array $attempt, string $reason) use ($db, $f): void {
    $child=proc_open([PHP_BINARY,__DIR__.'/blocked-answer.php'],[['pipe','r'],['pipe','w'],STDERR],$pipes);
    fwrite($pipes[0],json_encode([$db->query('SELECT current_schema()')->fetchColumn(),$f->id('phone'),$attempt,$reason],JSON_THROW_ON_ERROR));
    fclose($pipes[0]);
    $pid=(int)fgets($pipes[1]);
    $deadline=hrtime(true)+2_000_000_000;
    do {
        $blocked=$f->sql('SELECT pg_backend_pid()=ANY(pg_blocking_pids(?))',[$pid])->fetchColumn();
        if (!$blocked) usleep(10000);
    } while (!$blocked && hrtime(true)<$deadline);
    $db->commit();
    fclose($pipes[1]);
    $code=proc_close($child);
    $f->check($blocked && $code===0, 'Concurrent answer waits and sees '.$reason);
};
$raceStore = new Database($db);
$raceMailbox = Services::mailbox($raceStore, new FilesystemImages());
$intentObject = static fn (array $intent) => json_decode(json_encode($intent, JSON_THROW_ON_ERROR), flags:JSON_THROW_ON_ERROR);
foreach (['IJ'=>'interaction_closed', 'KL'=>'plan_set_aside', 'MN'=>'already_answered', 'OP'=>'plan_set_aside'] as $label=>$reason) {
    $race = $ask('concurrent.'.$label, $decision($planOf($label, 1)));
    $deliver();
    $attempt = ['request_id'=>$f->id('concurrent.go.'.$label), 'expires_at'=>$f->ids['write_time'],
        'input'=>$go($race,$label,1)];
    $db->beginTransaction();
    try {
        $raceAccess = new CurrentAccess($raceStore);
        $author = $raceAccess->current($f->sql('SELECT context_id FROM message_audit WHERE message_id=?',
            [$race['id']])->fetchColumn());
        $replacement = $planOf($label, 2, $label==='OP' ? ['preview'=>'Not ready for approval'] : []);
        $winner = match ($reason) {
            'interaction_closed' => $raceMailbox->resolve($author, $intentObject($resolution($race,'closed','race'))),
            'plan_set_aside' => $raceMailbox->send($author,
                $intentObject($asked('replacement.'.$label, $question($decision($replacement))))),
            'already_answered' => $raceMailbox->send($raceAccess->current($f->id('phone')),
                $intentObject(['request_id'=>$f->id('concurrent.winner')] + $attempt)),
        };
        $blockedAnswer($attempt, $reason);
    } finally {
        if ($db->inTransaction()) $db->rollBack();
    }
    $answers = $f->sql('SELECT id FROM message WHERE in_reply_to=?',[$race['id']])->fetchAll(PDO::FETCH_COLUMN);
    $f->check($winner->created && $answers === ($reason==='already_answered' ? [$winner->result['id']] : []),
        'Only the winning operation had an effect for '.$reason);
    if ($reason==='plan_set_aside') {
        $f->check(!empty($find($race['id'])['superseded']) && !isset($find($winner->result['id'])['content']),
            'The old plan is retired before the replacement is visible');
    }
}
