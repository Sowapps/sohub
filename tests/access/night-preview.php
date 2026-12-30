<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Protocol\Operation;

// Simulate the supervisor's Plan de nuit action with a disposable session.
// Each new reader recovers from the server with only the recorded task ID.
(function () use ($f,$intent,$call,$tool,$session,$point,$dispatchTask,$publishPreview,$deliverPreviews,$text) {
    $night = ['key'=>'night-plan','version'=>1,'title'=>'Night plan','description'=>'Read only','cancellable'=>true,
        'icon'=>'moon','display'=>'icon_text'];
    $action = $call(Operation::Declare,$night,202,bearer:$session);
    $lookup = $point+['action_id'=>$action['id']];
    $start = fn ($revision) => $call(Operation::Execute,$lookup+['version'=>1],202,revision:$revision);
    $read = fn ($id) => $tool($session,Operation::Tasks,['task_id'=>$id])['structuredContent']['result']['items'][0];
    $select = fn () => $call(Operation::Actions,$lookup);
    $f->check($call(Operation::Actions,$point)['actions'][0]['icon']==='moon' && $select()['actions'][0]['display']==='icon_text',
        'Direct action presentation survives discovery and selection');
    $claim = fn ($id) => ['task_id'=>$id,'state'=>'running'];
    $lost = $start(1);
    $dispatchTask($lost);
    $id = $lost['id'];
    $initial = $read($id);
    $f->check($initial['id']===$id && $initial['action_id']===$action['id'] && $initial['key']==='night-plan'
        && $initial['version']===1 && empty($initial['parameters']) && $initial['state']==='recorded'
        && $initial['revision']===1 && isset($initial['message_id']), 'Exact delivered consultation with no parameters');
    $call(Operation::UpdateTask,$claim($id),401,bearer:'unavailable',revision:1);
    $f->check($initial===$read($id) && !isset($select()['preview']), 'Refusal grants nothing');

    // Lose the successful reply. No caller who reads the running state can infer a claim.
    $attempt = $intent('night-lost',$claim($id),1);
    $tool($session,Operation::UpdateTask,$attempt);
    $current = $read($id);
    $f->check($current['state']==='running' && !isset($current['claimed']) && !isset($select()['preview']),
        'Reconnect after an interrupted claim never starts a preview');
    $duplicate = $tool($session,Operation::UpdateTask,$attempt)['structuredContent']['result'];
    $f->check(!isset($duplicate['claimed']), 'Duplicate request cannot reconstruct the missing authority');
    $call(Operation::UpdateTask,$claim($id),409,bearer:$session,revision:1);
    $call(Operation::UpdateTask,['task_id'=>$id,'state'=>'unknown','result'=>'Receipt lost'],202,bearer:$session,revision:2);

    // An independent operator selection can now be claimed exactly once.
    $task = $start(2);
    $dispatchTask($task);
    $id = $task['id'];
    $request = $read($id);
    $f->check($request['message_id']!==$initial['message_id'] && $request['id']!==$initial['id']
        && $request['action_id']===$action['id'] && $request['state']==='recorded', 'Separate selection after failure');
    $attempt = $intent('night-current',$claim($id),$request['revision']);
    $receipt = $tool($session,Operation::UpdateTask,$attempt)['structuredContent']['result'];
    $f->check($receipt['claimed']===true && $receipt['id']===$id && $receipt['revision']===2, 'One fresh claim');
    $preview = $publishPreview(3,$request['message_id']);
    $deliverPreviews();
    $call(Operation::UpdateTask,['task_id'=>$id,'state'=>'completed','result'=>'Preview available'],202,bearer:$session,revision:2);
    $deliverPreviews();
    $go = ['in_reply_to'=>$preview['id'],'content'=>$text('Plan Thread · version 3: "GO"')
        + ['answers'=>[['id'=>'decision','values'=>['GO']]]]];
    $call(Operation::Send,$go,409);
    $shown = $select()['preview'];
    $f->check($shown['message_id']===$preview['id'] && $shown['task_id']===$id && $select()['preview']===$shown
        && $read($id)['revision']===3 && !isset($read($id)['claimed']), 'Repeated preview reads cannot approve or claim');
    $next = $start(3);
    $pending = $select();
    $f->check($pending['items']===[$next] && $pending['preview_task']['id']===$id && $pending['preview']===$shown,
        'Pending update leaves the earlier dated preview separate');
    $dispatchTask($next);
    $call(Operation::UpdateTask,['task_id'=>$next['id'],'state'=>'failed','result'=>'Permission unavailable'],
        202,bearer:$session,revision:1);
    $failed = $select();
    $f->check($failed['items'][0]['state']==='failed' && $failed['preview']===$shown
        && !isset($call(Operation::Actions,$point+['task_id'=>$next['id']])['preview']),
        'A failed task cannot inherit a preview');
    $call(Operation::Actions,$lookup,404,'limited');
    $call(Operation::Declare,['version'=>2,'display'=>'icon']+$night,202,bearer:$session);
    $f->check(!isset($select()['preview']) && $select()['actions'][0]['display']==='icon','New version starts without a preview');
    $call(Operation::Declare,['key'=>'night-plan','version'=>3,'withdraw'=>true],202,bearer:$session);
    $call(Operation::Actions,$lookup,404);
    echo "Night preview task refusal, claim loss, independent selection and read-only recovery passed.\n";
})();
