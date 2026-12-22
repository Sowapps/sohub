<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Protocol\Operation;

$start = Operation::PairStart;
$offer = Operation::PairOffer;
$review = Operation::PairReview;
$confirm = Operation::PairConfirm;
$call($start, [], 403);
foreach ([$start, $review, $confirm] as $op) {
    $grant('phone', $op);
}
$f->sql("UPDATE access_context SET channel = 'web' WHERE id = ?", [$f->id('limited')]);
foreach ([$offer, Operation::Inbox, Operation::Receive, Operation::Contacts, Operation::History, Operation::Send] as $op) {
    $grant('limited', $op);
}
$grant('other', $offer);
$grant('phone', $offer);
if (in_array('--browser', $argv, true)) {
    $mobileBrowser = true;
    require dirname(__DIR__).'/http/run.php';
    return;
}
$challenge = $call($start, [], request: $f->id('start'));
$f->check(!isset($call($start, [], request: $f->id('start'))['code']), 'The code is shown once');
$id = ['challenge_id' => $challenge['id']];
$proposal = $id + ['name' => 'My new phone', 'code' => $challenge['code']];
$call($offer, $proposal, 403, 'other');
$call($offer, $proposal, 403);
$call($review, $id, 404);
$f->check(!$call($offer, ['code' => 'wrong'] + $proposal, actor: 'limited')['accepted'], 'No wrong proof');
$f->check($call($offer, $proposal, actor: 'limited')['accepted'], 'Independent authenticated proof');
$f->check(!$call($offer, $proposal, actor: 'limited')['accepted'], 'Consumed proof refused');
$f->check(!$f->sql('SELECT 1 FROM management_receipt WHERE intent::text LIKE ? OR result::text LIKE ?',
    ['%'.$challenge['code'].'%', '%'.$challenge['code'].'%'])->fetchColumn(), 'No raw pairing code in receipts');
$show = $call($review, $id);
$f->check($show['candidate']['name'] === 'My new phone' && $show['source']['name'] === 'Mobile'
    && $show['organization_id'] === $f->id('home'), 'Both devices and organization reviewed');
$call($confirm, $id + ['candidate_id' => $f->id('other')], 404);
$approval = $id + ['candidate_id' => $show['candidate']['id']];
$f->sql('UPDATE installation SET device_addition_closed = true');
$call($confirm, $approval, 403);
$f->sql('UPDATE installation SET device_addition_closed = false');
$call($confirm, $approval, request: $f->id('confirm'));
$call($confirm, $approval, request: $f->id('confirm'));
$call($confirm, $approval, 404);
$view = $f->registry->view($f->id('limited'));
$f->check($view->source !== null && $view->channel === 'phone' && in_array(Operation::Send, $view->operations, true),
    'New contact can use preauthorized operations');
$f->check($call(Operation::Contacts, [], actor: 'limited')['items'] === [], 'Existing peer grants not copied');
foreach (['phone', 'limited'] as $side) {
    $devices = $call(Operation::Devices, [], actor: $side)['items'];
    $f->check(count(array_filter($devices, fn ($item) => $item['name'] === 'My new phone')) === 1,
        'One personal device on both sides');
}
