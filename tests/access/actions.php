<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Protocol\Operation;

// Real session identity, HTTP, MCP, PostgreSQL and queue in an isolated test schema.
$session = $active['credential'];
$guideRead = fn () => $tool($session,Operation::Tasks,['guides'=>true])['structuredContent']['result'];
$f->check($guideRead()===['actions'=>[],'items'=>[],'guides'=>[]], 'No implicit guide on shared hardware');
$f->check($tool($session,Operation::Tasks,['guides'=>true,'cursor'=>$f->id('test.cursor')])['isError'],
    'No task selector with guides');
$hostDevice = $f->sql('SELECT device_id FROM contact_point WHERE id=?',[$active['contact_point_id']])->fetchColumn();
$f->sql('UPDATE device SET owner_id=? WHERE id=?',[$f->id('person'),$hostDevice]);
foreach (['plans','night','php','documentation'] as $module) {
    $f->sql("INSERT INTO device_guide (device_id,module,revision,decision,version,active_version)
        VALUES (?,?,1,'adopt',1,1)",[$hostDevice,$module]);
}
$selections = $guideRead()['guides'];
$f->check(array_column($selections,'module')===['night','plans'] && $selections[1]['version']===1
    && $selections[1]['text']==\Sowapps\SoHub\Application\SowappsGuides::EDITIONS['plans'][1],
    'Only adopted plan and night versions on this exact session device');
$f->sql("UPDATE device_guide SET decision='withdraw', active_version=NULL,revision=2 WHERE device_id=?",[$hostDevice]);
$f->check(!$guideRead()['guides'], 'Withdrawal clears subsequent reads');
$f->sql('UPDATE device SET owner_id=NULL WHERE id=?',[$hostDevice]);
$point = ['contact_point_id'=>$active['contact_point_id']];
$action = ['key'=>'report','version'=>1,'title'=>'Prepare report','description'=>'Review observations','cancellable'=>true,
    'form'=>[['id'=>'period','label'=>'Period','kind'=>'single','required'=>true,'options'=>['week','month']]]];
$intent = fn (string $name, array $input, ?int $revision=null) => [
    'request_id'=>$f->id('actions.'.$name),'expires_at'=>$f->ids['write_time'],'input'=>$input,
] + ($revision===null ? [] : ['expected_revision'=>$revision]);

$call(Operation::Declare,$action,404);
$call(Operation::Declare,$action,401,bearer:$key);
$call(Operation::Send,[],401,bearer:$session);
$call(Operation::Declare,['command'=>'script']+$action,400,bearer:$session);
$call(Operation::Declare,['version'=>0]+$action,400,bearer:$session);
$call(Operation::Declare,['display'=>'icon']+$action,400,bearer:$session);
$call(Operation::Declare,['icon'=>'<svg>']+$action,400,bearer:$session);
$call(Operation::Declare,['display'=>'image']+$action,400,bearer:$session);
$call(Operation::Declare,['key'=>'Invalid key']+$action,400,bearer:$session);
$call(Operation::Declare,['withdraw'=>true]+$action,400,bearer:$session);
$call(Operation::Declare,['form'=>array_merge($action['form'],$action['form'])]+$action,400,bearer:$session);
$declare = $intent('declare',$action);
$one = $tool($session,Operation::Declare,$declare)['structuredContent']['result'];
$f->check(!$one['withdrawn'] && $one['revision'] === 1,'Session publishes through MCP');
$f->check($one == $call(Operation::Declare,$action,bearer:$session,request:$declare['request_id']),'Same API and MCP intent');
$call(Operation::Declare,$action,409,bearer:$session);
$call(Operation::Declare,['version'=>2]+$action,409,bearer:$session,request:$declare['request_id']);
$call(Operation::Actions,$point,403,'other');
$call(Operation::Actions,['contact_point_id'=>$f->id('agent.point')],404);
$list = $call(Operation::Actions,$point);
$f->check(count($list['actions'])===1 && !isset($list['actions'][0]['form']) && !$list['items'],'Discovery excludes task values');
$lookup = $point+['action_id'=>$one['id']];
$selected = fn () => $call(Operation::Actions,$lookup)['actions'][0];
$f->check($selected()['form']==$action['form'],'Exact schema available on selection');
$f->check($call(Operation::Actions,$lookup)['items']===[],'An unused action has no previous task');

$start = $lookup+['version'=>1,'answers'=>[['id'=>'period','values'=>['week']]]];
$call(Operation::Execute,$lookup+['version'=>1],400,revision:1);
$call(Operation::Execute,['answers'=>[['id'=>'period','values'=>['never']]]]+$start,400,revision:1);
$call(Operation::Execute,['version'=>2]+$start,409,revision:1);
$call(Operation::Execute,['command'=>'script']+$start,400,revision:1);
$call(Operation::Execute,$start,403,'other',revision:1);
$f->check(!$call(Operation::Tasks,[],bearer:$session)['items'],'Invalid and foreign requests leave no task');
$task = $call(Operation::Execute,$start,202,request:$f->id('first-task'),revision:1);
$drawer = fn () => $call(Operation::History,$point+['category'=>'interactions'])['items'];
$f->check($drawer()[0]['task']['id']===$task['id'] && $drawer()[0]['task']['state']==='recorded',
    'Only the attested receipt opens tracking from history and the drawer');
$again = $call(Operation::Execute,$start,request:$f->id('first-task'),revision:1);
$f->check($task == $again && $task['state']==='recorded' && $task['revision']===1,'Immediate stable receipt');
$findReceipt = $point+['original_request_id'=>$f->id('first-task')];
$f->check($call(Operation::Actions,$findReceipt)['items'][0]['id']===$task['id'],'Lost receipt recovered by read only');
$call(Operation::Actions,$findReceipt+['task_id'=>$task['id']],400);
$call(Operation::Actions,$point+['original_request_id'=>$f->id('absent-task')],404);
$call(Operation::Execute,$start,409,revision:1);
$loadTask = fn (array $ref) => $call(Operation::Actions,$point+['task_id'=>$ref['id']])['items'][0];
$id = ['task_id'=>$task['id']];
$startWork = $intent('claim',$id+['state'=>'running'],1);
$f->check($tool($session,Operation::UpdateTask,$startWork)['isError'],'No claim before delivery');
$f->check(!isset($call(Operation::Tasks,$id,bearer:$session)['items'][0]['parameters']),'No waiting input via alternate channel');
$dispatchTask = function (array $ref) use ($f,$simulate,$key) {
    $notice = $f->sql('SELECT m.id,m.content,d.id AS delivery,d.revision,m.expires_at=t.expires_at AS bounded FROM agent_task t
        JOIN message m ON m.id=t.message_id JOIN delivery d ON d.message_id=m.id WHERE t.id=?',[$ref['id']])->fetch(PDO::FETCH_ASSOC);
    $f->check($notice['bounded'], 'The fixed task notice expires with its task');
    $f->check(str_contains($notice['content'],$ref['id']) && !str_contains($notice['content'],'week')
        && !str_contains($notice['content'],'Prepare report'),'No label or parameters in terminal input');
    $simulate(['id'=>$notice['id'],'deliveries'=>[['id'=>$notice['delivery'],'revision'=>$notice['revision']]]],
        $f->id('live.run'),$key);
};
$dispatchTask($task);
$seen = $tool($session,Operation::Tasks,$id)['structuredContent']['result']['items'][0];
$copied = $call(Operation::Send,['target'=>['kind'=>'contact_point','id'=>$point['contact_point_id']],
    'content'=>$drawer()[0]['content']],202);
$f->check(!in_array($copied['id'],array_column($drawer(),'id'),true),'Matching text cannot become a task link');
$simulate($copied,$f->id('live.run'),$key);
$call(Operation::Tasks,['message_id'=>$seen['message_id']],400,bearer:$session);
$call(Operation::Tasks,$id+['message_id'=>$f->id('not-the-notice')],404,bearer:$session);
$call(Operation::UpdateTask,$startWork['input']+['message_id'=>$f->id('not-the-notice')],404,bearer:$session,revision:1);
$call(Operation::Tasks,$id+['message_id'=>$seen['message_id']],bearer:$session);
$f->check($seen['parameters']===$start['answers'] && $seen['version']===1,'Only the bound session reads the actual arguments');
$agent = $call(Operation::Register,['instance'=>$f->id('tasks.other')]+$registration,bearer:$key);
$call(Operation::Tasks,$id,404,bearer:$agent['credential']);
$call(Operation::UpdateTask,$startWork['input'],404,bearer:$agent['credential'],revision:1);
$call(Operation::UpdateTask,$id+['state'=>'completed','result'=>'Not started'],409,bearer:$session,revision:1);
$claimed = $tool($session,Operation::UpdateTask,$startWork)['structuredContent']['result'];
$f->check($claimed['claimed'] && $claimed['state']==='running' && $loadTask($task)['revision']===2,'One fresh claim');
$f->check($call(Operation::Actions,$lookup)['items']==[array_diff_key($claimed,['claimed'=>true])],
    'Reselecting a running action gives the current summary without another claim');
$f->check($call(Operation::Tasks,['action_id'=>$one['id']],bearer:$session)['items']===[],
    'Session selection still returns the declaration alone');
$retryClaim = $call(Operation::UpdateTask,$startWork['input'],bearer:$session,request:$startWork['request_id'],revision:1);
$f->check(!isset($retryClaim['claimed']),'Uncertain claim retry gives status only');
$call(Operation::UpdateTask,$startWork['input'],409,bearer:$session,revision:1);
$question = $id+['state'=>'question','detail'=>'Choose detail','form'=>[
    ['id'=>'detail','kind'=>'single','required'=>true,'label'=>'Detail','options'=>['full','summary']],
]];
$call(Operation::UpdateTask,$question,202,bearer:$session,revision:2);
$f->check($loadTask($task)['form']==$question['form'],'Follow-up attaches to the task');
$response = $point+$id+['answers'=>[['id'=>'detail','values'=>['summary']]]];
$call(Operation::Respond,['answers'=>$start['answers']]+$response,400,revision:3);
$call(Operation::Respond,['cancel'=>true]+$response,400,revision:3);
$call(Operation::Respond,$response,409,revision:2);
$call(Operation::Respond,$response,202,revision:3);
$call(Operation::Respond,$response,409,revision:3);
$dispatchTask($task);
$received = $call(Operation::Tasks,$id,bearer:$session)['items'][0];
$f->check($received['state']==='answered' && $received['answers']==$response['answers'],'One correlated answer');
$finish = $id+['state'=>'completed','result'=>'Twelve observations'];
$call(Operation::UpdateTask,['result'=>str_repeat('x',4097)]+$finish,400,bearer:$session,revision:4);
$finished = $call(Operation::UpdateTask,$finish,202,bearer:$session,revision:4);
$f->check($loadTask($task)['result']===$finish['result'] && $loadTask($task)['state']==='completed','Bounded result reopens');
// A plan reply belongs to a delivered task notice, never to a matching name.
$publishPreview = function (int $version, string $parent) use ($tool,$intent,$session,$f): array {
    $plan = ['key'=>'Thread','version'=>$version,'title'=>'Draft','preview'=>'Read only',
        'duration'=>'1 min','progress'=>'0 %','lots'=>[['name'=>'Check','result'=>'A result','duration'=>'1 min']]];
    $form = [['id'=>'decision','label'=>"Plan Thread · version $version",'kind'=>'single',
        'required'=>true,'options'=>['GO'],'plan'=>$plan]];
    $reply = ['in_reply_to'=>$parent,'content'=>['type'=>'text','version'=>1,'text'=>'Draft','caption'=>false,'parts'=>['interaction'],'form'=>$form]];
    $result = $tool($session,Operation::Send,$intent('plan.'.$version,$reply));
    $f->check(!$result['isError'],'Session can send a preview for a task');
    return $result['structuredContent']['result'];
};
$deliverPreviews = function () use ($call,$point): void {
    foreach ($call(Operation::Inbox,$point)['items'] as $item) {
        $call(Operation::Receive,['delivery_id'=>$item['id']],revision:$item['revision']);
    }
};
$firstPreview = $publishPreview(1,$seen['message_id']);
$f->check(!isset($call(Operation::Actions,$lookup)['preview']),'A waiting plan cannot be read as a result');
$deliverPreviews();
$fromAction = $call(Operation::Actions,$lookup)['preview'];
$f->check($fromAction['message_id']===$firstPreview['id'] && $fromAction['task_id']===$task['id']
    && $fromAction===$call(Operation::Actions,$point+$id)['preview'],'Current action and tracking agree on the exact reply');
$f->check(!isset($call(Operation::Actions,$point)['preview']) && !isset($call(Operation::Tasks,$id,bearer:$session)['preview']),
    'No preview in the list or agent view');
$updatedPreview = $publishPreview(2,$seen['message_id']);
$f->check(!isset($call(Operation::Actions,$lookup)['preview']),'Stale result disappears before replacement delivery');
$deliverPreviews();
$f->check($call(Operation::Actions,$lookup)['preview']['message_id']===$updatedPreview['id'],'Latest preview only');
// A second client for the same owner and source has its own current contact grant.
$f->sql("UPDATE access_context SET source_id=?, channel='phone' WHERE id=?",[$f->id('phone.point'),$f->id('limited')]);
$call(Operation::Actions,$lookup,403,'limited');
foreach ([Operation::Send,Operation::History,Operation::Contacts] as $grantNeeded) $grant('limited',$grantNeeded);
$call(Operation::Actions,$lookup,404,'limited');
$deviceGrant = [$f->id('limited'),$point['contact_point_id']];
$f->sql('INSERT INTO allowed_contact VALUES (?,?,?)',[$f->id('home'),...$deviceGrant]);
$f->check($call(Operation::Actions,$lookup,200,'limited')['items']==[$finished],
    'Another authorized device recovers only the summary, without parameters, answers or result');
$f->check(!isset($call(Operation::Actions,$lookup,200,'limited')['preview']),'Task discovery does not grant message access');
$f->sql('DELETE FROM allowed_contact WHERE context_id=? AND contact_id=?',$deviceGrant);
$call(Operation::Actions,$lookup,404,'limited');
$call(Operation::Respond,$point+$id+['cancel'=>true],409,revision:5);
$call(Operation::UpdateTask,$finish,409,bearer:$session,revision:5);

// An explicit new selection can start a new task. Cancellation is a request until observed.
$secondTask = $call(Operation::Execute,$start,202,revision:$selected()['revision']);
$dispatchTask($secondTask);
$secondId = ['task_id'=>$secondTask['id']];
$call(Operation::UpdateTask,$secondId+['state'=>'running'],202,bearer:$session,revision:1);
$cancel = $point+$secondId+['cancel'=>true];
$requested = $call(Operation::Respond,$cancel,202,revision:2);
$f->check($requested['state']==='cancel_requested','Cancellation is pending');
$call(Operation::Respond,$cancel,409,revision:3);
$call(Operation::UpdateTask,$secondId+['state'=>'running'],409,bearer:$session,revision:3);
$cancelReport=$secondId+['state'=>'cancelled','result'=>'Stopped'];
$call(Operation::UpdateTask,$cancelReport,202,bearer:$session,request:$f->id('cancel-confirm'),revision:3);
$call(Operation::UpdateTask,$cancelReport,200,bearer:$session,request:$f->id('cancel-confirm'),revision:3);
$alerts=$f->sql("SELECT count(*) FROM agent_task_notice WHERE task_id=? AND state='cancelled'",[$secondTask['id']]);
$f->check($alerts->fetchColumn()===1,'One alert even when the cancellation has not yet been delivered');
$dispatchTask($secondTask);
$f->check($loadTask($secondTask)['state']==='cancelled','Only session confirms a running task was stopped');

require __DIR__.'/night-preview.php';
$expired = $call(Operation::Execute,$start,202,revision:$selected()['revision']);
$f->sql("UPDATE agent_task SET expires_at=now()-interval '1 second' WHERE id=?",[$expired['id']]);
$f->check($loadTask($expired)['state']==='expired','Expired tasks remain readable');
$call(Operation::UpdateTask,['task_id'=>$expired['id'],'state'=>'running'],409,bearer:$session,revision:1);
$pending = $call(Operation::Execute,$start,202,revision:$selected()['revision']);
$call(Operation::Respond,$point+['task_id'=>$pending['id'],'cancel'=>true],202,revision:1);
$f->check($loadTask($pending)['state']==='cancelled','No unclaimed work after cancellation');

$old = $call(Operation::Execute,$start,202,revision:$selected()['revision']);
$otherAction = $call(Operation::Declare,['key'=>'other-report']+$action,202,bearer:$session);
for ($revision = 1; $revision <= 26; ++$revision) {
    $call(Operation::Execute,['action_id'=>$otherAction['id']]+$start,202,revision:$revision);
}
$page = $call(Operation::Actions,$point);
$f->check(isset($page['next_cursor']) && !in_array($old['id'],array_column($page['items'],'id'),true),
    'Newer tasks for another action fill the first page');
$match = $call(Operation::Actions,$lookup);
$f->check($match['items']==[$old] && !isset($match['next_cursor']),'Selection finds only the newest match across pages');
$call(Operation::Declare,['key'=>'other-report','version'=>2,'withdraw'=>true],202,bearer:$session);
$oldSelection = $selected();
$edit = ['version'=>2,'cancellable'=>false]+$action;
unset($edit['form']);
$updated = $call(Operation::Declare,$edit,202,bearer:$session);
$f->check($updated['id']===$one['id'] && $loadTask($old)['state']==='superseded','Queued old version is never claimed');
$f->check($call(Operation::Actions,$lookup)['items']===[],'A new declaration version has no prior task');
$call(Operation::UpdateTask,['task_id'=>$old['id'],'state'=>'running'],409,bearer:$session,revision:1);
$call(Operation::Execute,$start,409,revision:$oldSelection['revision']);
$new = $call(Operation::Execute,$lookup+['version'=>2],202,revision:$selected()['revision']);
$f->check($call(Operation::Actions,$lookup)['items']==[$new],'Selection follows the latest version');
$call(Operation::Respond,$point+['task_id'=>$new['id'],'cancel'=>true],409,revision:1);
$withdraw = $intent('withdraw',['key'=>'report','version'=>3,'withdraw'=>true]);
$f->check($tool($session,Operation::Declare,$withdraw)['structuredContent']['result']['withdrawn'],'Withdrawing through MCP');
$call(Operation::Declare,$edit,409,bearer:$session);
$f->check(!$call(Operation::Actions,$point)['actions'] && $loadTask($task)['version']===1,'Withdrawal preserves the original receipt');
$call(Operation::Actions,$lookup,404);
$call(Operation::Execute,$lookup+['version'=>2],409,revision:$new['revision']);
$f->sql('DELETE FROM allowed_contact WHERE context_id=? AND contact_id=?',[$active['id'],$f->id('phone.point')]);
$call(Operation::Actions,$point,404);
$call(Operation::Tasks,$id,404,bearer:$session);
$call(Operation::Declare,$action,404,bearer:$session,request:$declare['request_id']);
