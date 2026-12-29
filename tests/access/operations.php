<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Protocol\Operation;

// A reply-only session and a regular device use the same message protocol.
(function () use ($f,$call,$tool,$key,$registration,$simulate,$text,$decision,$planOf,$go,$enabled,$phonePoint): void {
    $instance = $f->id('work.instance');
    $agent = $call(Operation::Register, ['instance'=>$instance]+$registration,bearer:$key);
    $room = $agent['contact_point_id'];
    $scope = ['contact_point_id'=>$room];
    $to = ['target'=>['kind'=>'contact_point','id'=>$room]];
    $current = function () use ($call,$scope): ?array {
        $page = $call(Operation::History,$scope+['limit'=>1,'sessions'=>'continuous']);
        if (!array_key_exists('ongoing',$page)) throw new RuntimeException('Missing ongoing status');
        $work=$page['ongoing'];
        if ($work && $work['state']!=='approved') {
            $frozen = $work['reported_at'] ?? '';
            if (!strtotime($frozen) || strtotime($frozen)>time()+1) throw new RuntimeException('Invalid report age');
            unset($work['reported_at'],$work['report_id']);
        }
        return $work;
    };
    $accept = function () use ($call,$scope): void {
        foreach ($call(Operation::Inbox,$scope)['items'] as $item) {
            $call(Operation::Receive,['delivery_id'=>$item['id']],revision:$item['revision']);
        }
    };
    $reply = fn (array $body,string $name,?string $parent=null,?string $credential=null) =>
        $tool($credential ?? $agent['credential'],Operation::Send,[
            'request_id'=>$f->id('work.'.$name),'expires_at'=>$f->ids['write_time'],
            'input'=>['content'=>$body]+($parent ? ['in_reply_to'=>$parent] :
                ['target'=>['kind'=>'contact_point','id'=>$phonePoint]])]);
    $progress = fn (string $state,array $more=[]) => $text('Work report')+['operation'=>['state'=>$state]+$more];
    $opening = $progress('running',['title'=>'Export','percent'=>0,'label'=>'Collecting']);
    $f->check($current()===null && !array_key_exists('ongoing',$call(Operation::History,[])),
        'An empty conversation has no operation, unfiltered history has no summary');
    $f->check($reply($opening,'unsolicited')['isError'],'Progress does not grant initiative');
    foreach ([$progress('approved'),$progress('running'),$progress('running',['title'=>'False date','reported_at'=>gmdate('c')]),$progress('failed',['title'=>'Export']),
        $progress('running',['title'=>"Two\nlines"]),$progress('running',['title'=>'Export','percent'=>101]),
        $progress('running',['title'=>'Export','label'=>' ']),$opening+['timing'=>'steer']] as $bad) {
        $call(Operation::Send,$to+['content'=>$bad],400);
    }

    $request = $call(Operation::Send,$to+['content'=>$text('Prepare the plan')],202);
    $simulate($request,$instance,$key);
    $card = $text('Proposal')+['form'=>$decision($planOf('WORK',1)),'parts'=>['interaction'],'caption'=>true];
    $plan = $reply($card,'proposal',$request['id'])['structuredContent']['result'];
    $accept();
    $f->check($current()===null,'Proposing a plan does not start it');
    $plain = $call(Operation::Send,$to+['content'=>$text('GO')],202);
    $simulate($plain,$instance,$key);
    $f->check($current()===null,'Plain text cannot approve a plan');
    $approval = $call(Operation::Send,$go($plan,'WORK',1),202);
    $id = $approval['id'];
    $base = ['id'=>$id,'title'=>'Find a document','plan_id'=>$plan['id']];
    $f->check($current()==$base+['state'=>'approved','pending'=>true],'Approval is visible before dispatch');
    $running = $progress('running',['label'=>'Fetching','percent'=>35]);
    $f->check($reply($running,'early',$id)['isError'],'No report before the approval reaches the session');
    $simulate($approval,$instance,$key);
    $f->check($current()==$base+['state'=>'approved'],'Progress can be requested after dispatch');
    $f->check($reply($running,'foreign',$id,$enabled['credential'])['isError'],'A different session cannot report progress');
    $call(Operation::Send,['in_reply_to'=>$id,'content'=>$running],404);
    $f->sql("UPDATE message SET expires_at=clock_timestamp()-interval '1 second' WHERE id=?",[$id]);
    $f->check($current()===null,'An old approval without progress disappears');
    $report = $reply($running,'start',$id);
    $f->check(!$report['isError'] && $reply($running,'start',$id)===$report,'A lost progress acknowledgement is repeatable');
    $f->check($reply($progress('waiting'),'start',$id)['isError'],'A replay cannot change the report');
    $f->check($current()===null,'An incoming report remains hidden until receipt');
    $accept();
    $f->check($current()==$base+$running['operation'],'A received report restores the exact approved plan');
    $f->check(($call(Operation::History,$scope,actor:'other')['ongoing'] ?? null)===null,
        'An unrelated browser cannot read active work');
    $f->check($reply($card,'overlap',$request['id'])['isError'],'An explicitly running plan prevents a second proposal');
    $f->check($reply($running,'wrong',$request['id'])['isError'],'A regular message is not a progress anchor');
    $f->check($reply($progress('waiting',['title'=>'Replacement']),'renamed',$id)['isError'],'The original title stays fixed');
    $wait=$reply($progress('waiting',['label'=>'Review']),'wait',$id);
    $f->check(!$wait['isError'],'Waiting is reportable');
    $accept();
    $history=$call(Operation::History,$scope+['limit'=>2]);
    $last=$history['ongoing'];
    $f->check(array_column($history['items'],'id') === [
        $wait['structuredContent']['result']['id'], $report['structuredContent']['result']['id'],
    ] && array_map(fn ($row)=>$row['content']['operation']['state'],$history['items']) === ['waiting','running'],
        'Both routine reports remain distinct in synchronized history');
    $f->check($last['report_id']===$wait['structuredContent']['result']['id'],
        'A report has its own identity even when time and content match another report');
    $f->check($last['reported_at']===$wait['structuredContent']['result']['created_at'],
        'The server time belongs to the newest received report, not the GO or a read');
    $f->check($current()==$base+['state'=>'waiting','label'=>'Review'],'The latest snapshot replaces stale details');
    $preview = $card;
    $preview['form'][0]['plan']['preview'] = 'For discussion while work continues';
    $posted = $reply($preview,'preview',$request['id']);
    $f->check(!$posted['isError'],'An informational plan can be shared during work');
    $accept();
    $f->check($current()==$base+['state'=>'waiting','label'=>'Review'],'A linked preview cannot replace the running operation');
    $done = $progress('completed',['percent'=>100]);
    $final = $reply($done,'finish',$id);
    $f->check(!$final['isError'] && $reply($done,'finish',$id)===$final && $reply($running,'restart',$id)['isError'],
        'A reply-only session can finish once, including a safe retry');
    $accept();
    $f->check($current()===null && !$reply($card,'next',$request['id'])['isError'],'Completion frees the next proposal');
    $accept();

    $start = $call(Operation::Send,$to+['content'=>$opening],202);
    $f->check($current()==['id'=>$start['id'],'pending'=>true]+$opening['operation'],'A device can declare its own operation');
    $call(Operation::Send,$to+['content'=>$opening],409);
    $simulate($start,$instance,$key);
    $f->check($reply($done,'spoof',$start['id'])['isError'],'The recipient cannot complete the device operation');
    $call(Operation::Send,['in_reply_to'=>$start['id'],'content'=>$progress('cancelled')],202);
    $f->check($current()===null,'Cancellation hides the summary without reviving older work');
    $call(Operation::Send,['in_reply_to'=>$start['id'],'content'=>$running],409);
    $expired = $call(Operation::Send,$to+['content'=>$opening],202);
    $f->sql("UPDATE message SET expires_at=clock_timestamp()-interval '1 second' WHERE id=?",[$expired['id']]);
    $f->check($current()===null,'An undelivered expired operation cannot remain active');
})();
