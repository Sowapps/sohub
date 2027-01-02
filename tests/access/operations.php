<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Protocol\Operation;

// A reply-only session and a regular device use the same message protocol.
(function () use ($f,$call,$tool,$key,$registration,$simulate,$text,$decision,$planOf,$go,$enabled,$phonePoint): void {
    $instance = $f->id('work.instance');
    $agent = $call(Operation::Register, ['instance'=>$instance]+$registration,bearer:$key);
    $recover = fn ($session) => $tool($session,Operation::Tasks,['work'=>true])['structuredContent']['result'];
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
    $first = ['id'=>$f->id('work.lot.first'),'name'=>'Review'];
    $second = ['id'=>$f->id('work.lot.second'),'name'=>'Review'];
    $opening = $progress('running',['title'=>'Export','percent'=>0,'label'=>'Collecting','lot'=>$first]);
    $f->check($current()===null && !array_key_exists('ongoing',$call(Operation::History,[])),
        'An empty conversation has no operation, unfiltered history has no summary');
    $f->check($reply($opening,'unsolicited')['isError'],'Progress does not grant initiative');
    foreach ([null, 'Review', ['name'=>'Review'], ['id'=>$first['id']], ['id'=>'Review']+$first,
        ['name'=>' ']+$first, ['name'=>"Two\nlines"]+$first, ['name'=>str_repeat('a',121)]+$first,
        $first+['state'=>'completed']] as $lot) {
        $call(Operation::Send,$to+['content'=>$progress('running',['title'=>'Export','lot'=>$lot])],400);
    }
    foreach ([$progress('approved'),$progress('running'),$progress('running',['title'=>'False date','reported_at'=>gmdate('c')]),$progress('failed',['title'=>'Export']),
        $progress('running',['title'=>"Two\nlines"]),$progress('running',['title'=>'Export','percent'=>101]),
        $progress('running',['title'=>'Export','label'=>' ']),$opening+['timing'=>'steer']] as $bad) {
        $call(Operation::Send,$to+['content'=>$bad],400);
    }

    $request = $call(Operation::Send,$to+['content'=>$text('Prepare the plan')],202);
    $short = fn ($state,$mode='update')=>$progress($state,['title'=>'Quick check','short'=>$mode]);
    $quick = $short('running','start');
    $parent = $request['id'];
    $f->check($reply($quick,'premature',$parent)['isError'],'No commitment on an undelivered input');
    $simulate($request,$instance,$key);
    $f->check($current()===null && $reply($short('completed'),'unstarted',$parent)['isError'],
        'Receipt is not a commitment or a completion');
    $taken = $reply($quick,'taken',$parent);
    $f->check(!$taken['isError'] && $reply($quick,'taken',$parent)===$taken
        && $reply($quick,'duplicate',$parent)['isError'],'One short opening even on retry');
    $f->check($recover($agent['credential'])['work']['id']===$parent,'Recover the stable input before delivery');
    $age = fn ()=>$f->sql("UPDATE message SET created_at=created_at-interval '21 minutes'
        WHERE source_id=? OR target_id=?",[$room,$room]);
    $age();
    $f->check($recover($agent['credential'])['work']['reminders']===[$taken['structuredContent']['result']['id']]
        && $recover($enabled['credential'])['work']===null,'Only the overdue author gets a private reminder');
    $accept();
    $f->check($current()==['id'=>$parent]+$quick['operation'],'Short work is visible after delivery');
    $partial = $short('completed');
    $partial['operation']['percent']=40;
    $f->check($reply($partial,'partial',$parent)['isError'] && !$reply($short('blocked'),'block',$parent)['isError'],
        'An unfinished short operation can block but cannot declare partial success');
    $accept();
    $f->check($current()['state']==='blocked','A blocked operation stays open');
    $f->check($reply($progress('completed'),'unmarked',$parent)['isError']
        && !$reply($short('waiting'),'pause',$parent)['isError'],'Only a short update advances the operation');
    $accept();
    $f->check($current()['state']==='waiting' && !$reply($short('completed'),'settled',$parent)['isError'],
        'Resume by the same input after a wait');
    $accept();
    $f->check($current()===null && $reply($quick,'reopen',$parent)['isError'],'The input stays closed');
    $f->check($recover($agent['credential'])['work']===null && $reply($short('running'),'late',$parent)['isError'],
        'An obsolete reminder cannot restart closed work');
    $card = $text('Proposal')+['form'=>$decision($planOf('WORK',1)),'parts'=>['interaction'],'caption'=>true];
    $plan = $reply($card,'proposal',$request['id'])['structuredContent']['result'];
    $accept();
    $f->check($current()===null,'Proposing a plan does not start it');
    $plain = $call(Operation::Send,$to+['content'=>$text('GO')],202);
    $simulate($plain,$instance,$key);
    $f->check($current()===null,'Plain text cannot approve a plan');
    $call(Operation::Send,$go($plan,'WORK',1)+['message_expires_at'=>$f->ids['write_time']],400);
    $approval = $call(Operation::Send,$go($plan,'WORK',1),202);
    $id = $approval['id'];
    $f->check($f->sql('SELECT count(*) FROM message WHERE id IN (?,?) AND isfinite(expires_at)',
        [$plan['id'],$id])->fetchColumn()===2 && $f->sql('SELECT NOT isfinite(expires_at) FROM message WHERE id=?',
        [$plain['id']])->fetchColumn(), 'Only structured decisions keep the decision deadline');
    $base = ['id'=>$id,'title'=>'Find a document','plan_id'=>$plan['id']];
    $f->check($current()==$base+['state'=>'approved','pending'=>true],'Approval is visible before dispatch');
    $running = $progress('running',['label'=>'Fetching','percent'=>35,'lot'=>$first]);
    $f->check($reply($running,'early',$id)['isError'],'No report before the approval reaches the session');
    $simulate($approval,$instance,$key);
    $f->check($current()==$base+['state'=>'approved'],'Progress can be requested after dispatch');
    $f->check($reply($running,'foreign',$id,$enabled['credential'])['isError'],'A different session cannot report progress');
    $call(Operation::Send,['in_reply_to'=>$id,'content'=>$running],404);
    $f->sql("UPDATE message SET expires_at=clock_timestamp()-interval '1 second' WHERE id=?",[$id]);
    $f->check($current()===null,'An old approval without progress disappears');
    $f->check($reply($quick,'disguised',$id)['isError'],'A structured decision cannot become a short task');
    $empty = ['actions'=>[],'items'=>[],'work'=>null];
    $f->check($recover($agent['credential'])===$empty,'An approval is not a commitment');
    $f->check($tool($agent['credential'],Operation::Tasks,['work'=>true,'guides'=>true])['isError'],
        'Work cannot be mixed with other reads');
    $report = $reply($running,'start',$id);
    $f->check(!$report['isError'] && $reply($running,'start',$id)===$report,'A lost progress acknowledgement is repeatable');
    $f->check($f->sql('SELECT isfinite(expires_at) FROM message WHERE id=?',
        [$report['structuredContent']['result']['id']])->fetchColumn(), 'Operation reports remain bounded');
    $f->check($reply($progress('waiting'),'start',$id)['isError'],'A replay cannot change the report');
    $f->check($current()===null,'An incoming report remains hidden until receipt');
    $f->check($recover($agent['credential'])['work']['id']===$id && $recover($enabled['credential'])===$empty,
        'Only the current author can recover a pending report');
    $accept();
    $f->check($current()==$base+$running['operation'],'A received report restores the exact approved plan');
    $other = $call(Operation::History,$scope,actor:'other');
    $f->check(!$other['items'] && $other['ongoing']===null,'An unrelated browser cannot read reports or active work');
    $f->check($reply($card,'overlap',$request['id'])['isError'],'An explicitly running plan prevents a second proposal');
    $f->check($reply($running,'wrong',$request['id'])['isError'],'A regular message is not a progress anchor');
    $f->check($reply($progress('waiting',['title'=>'Replacement']),'renamed',$id)['isError'],'The original title stays fixed');
    $waiting = $progress('waiting',['label'=>'Offline','lot'=>$first]);
    $wait=$reply($waiting,'wait',$id);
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
    $f->check($current()==$base+$waiting['operation'],'The latest snapshot replaces stale details');
    $advance = $progress('running',['label'=>'Fetching','percent'=>35,'lot'=>$second]);
    $f->check($reply($advance,'start',$id)['isError'],'A retry cannot change the lot identity');
    $next = $reply($advance,'advance',$id);
    $f->check(!$next['isError'] && $current()==$base+$waiting['operation'],'An undelivered lot stays private');
    $accept();
    $recent = $call(Operation::History,$scope+['limit'=>1]);
    $earlier = $call(Operation::History,$scope+['limit'=>2,'cursor'=>$recent['next_cursor']]);
    $rows = [...$recent['items'], ...$earlier['items']];
    $f->check(array_column($rows,'in_reply_to')===[$id,$id,$id]
        && array_map(fn ($row)=>$row['content']['operation'],$rows)==[
            $advance['operation'],$waiting['operation'],$running['operation'],
        ] && $earlier['ongoing']===$recent['ongoing'] && $earlier['ongoing']['lot']==$second,
        'Same-name lots stay distinct across pages while one lot keeps its identity through a wait');
    $legacy = $progress('waiting',['label'=>'Review']);
    $f->check(!$reply($legacy,'legacy',$id)['isError'],'A previous client can still send an update');
    $accept();
    $f->check($current()==$base+$legacy['operation'],'An untagged report never inherits the preceding lot');
    $preview = $card;
    $preview['form'][0]['plan']['preview'] = 'For discussion while work continues';
    $posted = $reply($preview,'preview',$request['id']);
    $f->check(!$posted['isError'],'An informational plan can be shared during work');
    $accept();
    $f->check($current()==$base+['state'=>'waiting','label'=>'Review'],'A linked preview cannot replace the running operation');
    $done = $progress('completed',['percent'=>100,'lot'=>$second]);
    // Same live binding after the session credential rotates as in refreshDriver.
    $replacement = 'sh_'.bin2hex(random_bytes(32));
    $f->sql("UPDATE managed_credential SET fingerprint=? WHERE context_id=?", [hash('sha256',$replacement),$agent['id']]);
    $tool($agent['credential'],Operation::Send,['request_id'=>$f->id('work.retired'),'expires_at'=>$f->ids['write_time'],
        'input'=>['content'=>$done,'in_reply_to'=>$id]],401);
    $restored = $recover($replacement)['work'];
    $f->check($restored['id']===$id && $restored['state']==='waiting','Retired author cannot change the active operation');
    $final = $reply($done,'finish',$id,$replacement);
    $f->check(!$final['isError'] && $reply($done,'finish',$id,$replacement)===$final && $reply($running,'restart',$id,$replacement)['isError'],
        'A reply-only session can finish once, including a safe retry');
    $accept();
    $closed = $call(Operation::History,$scope+['limit'=>1]);
    $f->check($closed['ongoing']===null && $closed['items'][0]['content']['operation']==$done['operation'],
        'Closing a tagged operation preserves the final lot in history');
    $f->check($current()===null && !$reply($card,'next',$request['id'],$replacement)['isError'],'Completion frees the next proposal');
    $accept();

    $start = $call(Operation::Send,$to+['content'=>$opening],202);
    $f->check($current()==['id'=>$start['id'],'pending'=>true]+$opening['operation'],'A device can declare its own operation');
    $call(Operation::Send,$to+['content'=>$opening],409);
    $simulate($start,$instance,$key);
    $f->check($reply($done,'spoof',$start['id'],$replacement)['isError'],'The recipient cannot complete the device operation');
    $cancelled = $call(Operation::Send,['in_reply_to'=>$start['id'],'content'=>$progress('cancelled')],202);
    $simulate($cancelled,$instance,$key);
    $f->check($current()===null,'Cancellation hides the summary without reviving older work');
    $call(Operation::Send,['in_reply_to'=>$start['id'],'content'=>$running],409);
    $measured = fn ($lot,$position,$state,$percent,$overall='running',$extra=[]) =>
        $progress($overall,['label'=>"Lot $position/2 · Recette",'percent'=>$percent,'lot'=>$lot+
            ['position'=>$position,'total'=>2,'state'=>$state,'phase'=>'Recette']+$extra]);
    $parallel = $measured($first,1,'running',0);
    $parallel['operation']['title']='Parallel';
    $begin = $call(Operation::Send,$to+['content'=>$parallel],202);
    $simulate($begin,$instance,$key);
    $age();
    $update = fn ($body,$status=202) => $call(Operation::Send,['in_reply_to'=>$begin['id'],'content'=>$body],$status);
    $update($measured($second,2,'running',0));
    for ($i=0;$i<6;$i++) $update($measured($second,2,'running',0));
    $small = $call(Operation::History,$scope+['limit'=>5]);
    $f->check($small['work']['reminders']===[$begin['id']],'Fresh reports on one lot cannot mask its sibling');
    $age();
    $f->check($call(Operation::History,$scope)['work']['reminders']===array_column($small['work']['lots'],'report_id'),
        'Each overdue lot contributes only its latest report');
    $f->check(count($small['items'])===5 && array_column($small['work']['lots'],'id')===[$first['id'],$second['id']]
        && !in_array($begin['id'],array_column($small['items'],'id'),true),
        'A five-message view recovers both measured lots outside pagination');
    $update($progress('completed',['percent'=>100]),400);
    $update($progress('running',['percent'=>95,'lot'=>$second]),400);
    $update($measured($first,1,'completed',100,'completed'),400);
    $update($measured($second,1,'completed',50),400);
    $completion = $update($measured($first,1,'completed',50));
    $f->check($call(Operation::History,$scope)['work']['reminders']===[$small['work']['lots'][1]['report_id']],
        'Only the open sibling remains due');
    $f->sql("UPDATE message SET expires_at=clock_timestamp()-interval '1 second' WHERE id=?",[$completion['id']]);
    $f->check(array_column($call(Operation::History,$scope)['work']['lots'],'state')===['completed','running'],
        'An expired delivery does not undo the committed lot state');
    $f->check($current()['state']==='running' && $current()['lot']['state']==='completed',
        'Explicit lot closure preserves the plan and the concurrent lot');
    $update($measured($first,1,'running',50),400);
    $update($measured($second,2,'blocked',50,'blocked'));
    $update($progress('completed',['percent'=>100]),400);
    $f->check($current()['state']==='blocked','A blocked sibling prevents global success');
    $update($measured($second,2,'running',50));
    $update($measured($second,2,'completed',100));
    $ending = $update($progress('completed',['percent'=>100]));
    $f->sql("UPDATE message SET expires_at=clock_timestamp()-interval '1 second' WHERE id=?",[$ending['id']]);
    $update($progress('running'),409);
    $f->check($current()===null,'The final explicit plan closure releases the pair');
    $expired = $call(Operation::Send,$to+['content'=>$opening],202);
    $f->sql("UPDATE message SET expires_at=clock_timestamp()-interval '1 second' WHERE id=?",[$expired['id']]);
    $f->check($current()===null,'An undelivered expired operation cannot remain active');
})();
