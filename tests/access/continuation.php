<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Application\LocalPairing;
use Sowapps\SoHub\Infrastructure\SessionWindow;
use Sowapps\SoHub\Protocol\Operation;

(function () use ($f, $call, $registration, $choices, $summary, $schema) {
    $owner = $f->registry->view($f->id('phone'));
    $pair = new LocalPairing($f->registry, $owner->source);
    $name = 'Restarted relay';
    $enroll = fn (?array $previous) => $pair->enroll($owner->id, $owner->actor, $owner->organization,
        $name, time()+7000, $previous);
    $register = function (string $credential, string $key) use ($call, $registration, $name) {
        $binding = ['instance'=>(string) Symfony\Component\Uid\Uuid::v4()];
        $new = $call(Operation::Register, $binding + ['name'=>$name, 'thread_key'=>$key, 'sharing'=>true]
            + $registration, bearer:$credential);
        return ['contact_point_id'=>$new['contact_point_id']] + $binding;
    };
    $close = function ($binding, $host) use ($call, $owner, $choices, $name) {
        $call(Operation::End, $binding, bearer:$host);
        return SessionWindow::renewal($choices, $owner->actor, $owner->organization, $name,
            $binding['contact_point_id'], $binding['instance']);
    };
    $thread = hash('sha256','local restart');
    $first = $enroll(null);
    $binding = $register($first, $thread);
    $f->check($call(Operation::Observe, $binding, bearer:$first)['mode']==='explicit', 'No automatic opt-in');
    $choice = ['mode'=>'continuous','detail'=>'progress','catch_up'=>3];
    $call(Operation::Configure, $choice + ['contact_point_id'=>$binding['contact_point_id']], revision:1);
    // The guard has neither a live checkpoint nor authority to request a first pairing.
    $continuation = function (string $key, string $source, bool $allowed=false) use ($f,$owner,$name,$schema): string {
        $audit=tmpfile();
        fwrite($audit,Fixture::AUDIT_TEST_BYTES);
        fflush($audit);
        $process=proc_open([PHP_BINARY,'scripts/offer.php',$owner->actor,$owner->organization,$name,
            gmdate('c',time()+7000),'--continue-thread',$key],
            [['pipe','r'],['pipe','w'],['pipe','w']],$pipes,dirname(__DIR__,2),
            ['SOHUB_LOCAL_PAIRING_SOURCE'=>$source,'SOHUB_DSN'=>getenv('SOHUB_TEST_DSN'),
                'PGOPTIONS'=>'-c search_path='.$schema,'SOHUB_AUDIT_KEY_FILE'=>stream_get_meta_data($audit)['uri']]+getenv());
        fclose($pipes[0]);
        $result=trim(stream_get_contents($pipes[1]));
        fclose($pipes[1]);
        fclose($pipes[2]);
        $f->check((proc_close($process)===0)===$allowed && ($result!=='')===$allowed,
            'Continuation requires a known thread and its configured source');
        return $result;
    };
    $f->sql("INSERT INTO session_activity(contact_id,instance_id,request_id,state,client,observed_at)
        VALUES (?,?,?,'idle','codex',now()-interval '61 seconds')",
        [$binding['contact_point_id'],$binding['instance'],$f->id('stale-probe')]);
    $continuation($thread,'');
    $continuation($thread,$f->id('other.point'));
    $continuation($thread,$owner->source);
    $f->check($call(Operation::Observe,$binding,bearer:$first)['mode']==='continuous',
        'The holder guard cannot retire a silent client before admission');
    $prior = $close($binding, $first);
    $continuation($thread,'');
    $continuation(hash('sha256','unknown thread'),$owner->source);
    $host = $continuation($thread,$owner->source,true);
    $racing = $enroll($prior);
    $other = $enroll($prior);
    $different = $register($other, hash('sha256','different'));
    $f->check($call(Operation::Observe, $different, bearer:$other)['mode']==='explicit', 'No thread substitution');
    $current = $register($host, $thread);
    $f->check(array_intersect_key($call(Operation::Observe, $current, bearer:$host),$choice)==$choice,
        'Exact settings on the same thread');
    $event = $current + ['snapshot'=>false, 'incomplete'=>false, 'events'=>[
        ['id'=>$f->id('spontaneous'), 'category'=>'final', 'text'=>'Resumed']]];
    foreach ([1,2] as $_) $call(Operation::Publish, $event, bearer:$host, revision:1);
    $target = ['contact_point_id'=>$current['contact_point_id']];
    $items = $call(Operation::Inbox, $target)['items'];
    $f->check(count($items)===1 && $items[0]['text']==='Resumed' && $summary($target['contact_point_id'])['unread']===1,
        'Spontaneous observation delivered and counted once');
    $call(Operation::Receive, ['delivery_id'=>$items[0]['id']], revision:$items[0]['revision']);
    $f->check($summary($target['contact_point_id'])['unread']===0, 'Opening clears this receipt');
    $call(Operation::Configure, ['mode'=>'explicit'] + $choice + $target, revision:1);
    $last = $close($current,$host);
    $next = $enroll($last);
    $off = $register($next, $thread);
    $f->check($call(Operation::Observe,$off,bearer:$next)['mode']==='explicit', 'Withdrawal stays effective');
    $call(Operation::Publish, $off + $event, 403, bearer:$next, revision:1);
    $late = $register($racing, $thread);
    $f->check($call(Operation::Observe,$late,bearer:$racing)['mode']==='explicit', 'No older choice through a stale offer');
    $again = $register($host, $thread);
    $f->check($call(Operation::Observe,$again,bearer:$host)['mode']==='explicit', 'One continuation per host');

    $start = $enroll(null);
    $onDemand = hash('sha256','on demand');
    $request = $register($start, $onDemand);
    $demand = ['mode'=>'demand'] + $choice;
    $call(Operation::Configure, ['contact_point_id'=>$request['contact_point_id']] + $demand, revision:1);
    $sample = ['snapshot'=>true, 'incomplete'=>true, 'events'=>[]];
    $call(Operation::Publish, $request + $sample, bearer:$start, revision:2);
    $previous = $close($request, $start);
    $restart = $enroll($previous);
    $new = $register($restart, $onDemand);
    $observed = $call(Operation::Observe, $new, bearer:$restart);
    $f->check($observed['mode']==='demand' && isset($observed['checked_at']) && $observed['incomplete'],
        'An automatic restart keeps a consumed check and its gap');
    $call(Operation::Publish, $new + $sample, 403, bearer:$restart, revision:1);
    $call(Operation::Configure, ['contact_point_id'=>$new['contact_point_id']] + $demand, revision:1);
    $call(Operation::Publish, $new + $sample, bearer:$restart, revision:2);
    $revoked = $close($new, $restart);
    $pending = $enroll($revoked);
    $choices->run('DELETE FROM allowed_contact WHERE context_id=? AND contact_id=?', [$owner->id, $revoked['contact']]);
    $restricted = $register($pending, $onDemand);
    $f->check($call(Operation::Observe,$restricted,bearer:$pending)['mode']==='explicit',
        'A grant removed after enrollment cannot serve registration');
})();
