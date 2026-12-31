<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Infrastructure\{CurrentAccess,Database};
use Sowapps\SoHub\Protocol\{Fault,Operation};

// Compress a minute into one 180-request window as in activity.php. Model
// one upload and one read per successful live frame, using the server pace.
(function () use ($f,$db,$shared,$hosts,$ctx,$contact,$call,$key,$see,$report,$host,$text): void {
    $store = new Database($db);
    $access = new CurrentAccess($store);
    $frame = fn(bool $start) => $store->transaction(fn()=>$access->admitLive($ctx,$start));
    $used = fn() => (int)$f->sql('SELECT used FROM request_budget WHERE id=?',[$shared])->fetchColumn();
    $f->sql("UPDATE request_budget SET used=0,resets_at=now()+interval '60 seconds' WHERE id=?",[$shared]);
    $poll = array_fill_keys(array_keys($hosts),0);
    $next = $frames = $refused = 0;
    for ($second=0; $second<60; ++$second) {
        foreach ($hosts as $id=>$bearer) {
            if ($poll[$id]<=$second) $poll[$id]=$second+$f->registry->admit($id,true);
            foreach ([7,6,30] as $interval) if ($second%$interval===0) $f->registry->admit($id);
        }
        foreach ([2,5] as $interval) if ($second%$interval===0) $f->registry->admit($ctx);
        if ($second<$next) continue;
        $before = $used();
        try {
            $pace = $frame(true);
        } catch (Fault $error) {
            $f->check($error->status===429 && $error->retryAfter>0 && $error->retryAfter<=60
                && $before===$used() && $before>=126,'Only defer at the live threshold without spending a request');
            $next = 60;
            ++$refused;
            continue;
        }
        $f->registry->admit($host['id']);
        $next = $second + max($pace,$frame(false));
        ++$frames;
    }
    $before = $used();
    $f->check($frames>0 && $refused===1 && $before<=162,'Two connectors and live images leave a message reserve');
    $requests = [];
    $measure = getenv('SOHUB_CAPTURE_COST')==='1';
    if ($measure) {
        require_once __DIR__.'/CaptureMetrics.php';
        CaptureMetrics::begin($db);
        $load = new Sowapps\SoHub\Link\PaneRender(CaptureMetrics::grid());
        $load->poll();
    }
    $start = hrtime(true);
    for ($i=0; $i<6; ++$i) {
        $request = $f->id('live-send-'.$i);
        $data = ['target'=>['kind'=>'contact_point','id'=>$contact],
            'content'=>$text('Live burst '.$i)];
        $send = fn(int $status) => $call(Operation::Send,$data,$status,request:$request);
        $requests[] = $send(202)['deliveries'][0]['id'];
        if ($i===0) $f->check($send(200)['deliveries'][0]['id']===$requests[0],'Lost receipt retries once without duplication');
    }
    $poll = fn() => $call(Operation::Poll,[],bearer:$key)['items'];
    $f->check(count(array_unique($requests))===6,'Six distinct deliveries');
    foreach ([0,5] as $index) {
        $items = $poll();
        $f->check(array_column($items,'id')===[$requests[$index]],'Only the next ordered head is eligible');
        $head = $call(Operation::Dispatch,['delivery_id'=>$requests[$index],'instance'=>$f->id('live.run'),
            'batch_limit'=>5],202,bearer:$key,revision:$items[0]['revision']);
        $group = [$head,...($head['following']??[])];
        $f->check(array_column($group,'id')===array_slice($requests,$index,5),'Each delivery appears once in order');
        $ack = fn() => $call(Operation::Acknowledge,['delivery_id'=>$head['id'],'attempt_id'=>$head['attempt_id'],
            'evidence'=>'transmitted'],bearer:$key,request:$f->id('live-ack-'.$index),revision:$head['revision']);
        $receipt = $ack();
        if ($index===0) {
            $lost = hrtime(true);
            $f->check($ack()===$receipt,'Lost group receipt can be retrieved without new dispatch');
        }
    }
    $elapsed = round((hrtime(true)-$start)/1e6,1);
    $resume = round((hrtime(true)-$lost)/1e6,1);
    if ($measure) {
        fwrite(STDERR,"Delivery with renderer six through ack ms=$elapsed resume=$resume ".CaptureMetrics::end($db)."\n");
        while ($load->poll()===null) usleep(1000);
    }
    $f->check(!$poll() && $used()===$before+15,'No remaining delivery or uncharged retries');
    echo "Live window: $frames frames, $before of 180 before six sends through simulated ack in $elapsed ms, including $resume ms after lost ack.\n";

    // A missed report can expire a previously valid observation. Restoring
    // admission alone never recreates idle or treats an unreadable pane as idle.
    $f->sql("UPDATE session_activity SET observed_at=now()-interval '16 seconds' WHERE contact_id=?",[$contact]);
    $f->sql('UPDATE request_budget SET used=180 WHERE id=?',[$shared]);
    $report('idle',3,429);
    $f->sql("UPDATE request_budget SET resets_at=now()-interval '1 second' WHERE id=?",[$shared]);
    $f->check($see()['state']==='unknown','A stale report remains unknown after a reset');
    $report('unknown',2);
    $f->check($see()['state']==='unknown','A fresh unreadable editor remains unknown');
    $report('idle',1);
    $f->check($see()['state']==='idle','Only a fresh positive observation restores idle');
})();
