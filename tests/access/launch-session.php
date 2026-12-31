<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Application\{AgentLaunchWorker, AgentLauncher, LaunchedSession};
use Sowapps\SoHub\Infrastructure\{CurrentAccess, RunJournal};
use Sowapps\SoHub\Protocol\Operation;

$grant('phone',Operation::Enroll);
$until=gmdate('Y-m-d\TH:i:s\Z',time()+1800);
$device=$f->id('shared');
$hostKey=$call(Operation::Enroll,['name'=>'North','device_id'=>$device,'valid_until'=>$until])['credential'];
$f->sql('UPDATE launch_target SET host_id=? WHERE profile_id=?',[$device,$target]);
$rotate=fn()=>$f->sql('UPDATE launch_profile SET revision=revision+1 WHERE id=?',[$target]);
$rotate();
$opening=$call(Operation::Launch,$startInput($target),202)['items'][0]['id'];
$witness=new class($call,$hostKey,$until,$f->id('observed.instance')) implements AgentLauncher {
    public ?LaunchedSession $point=null;
    public string $client;
    public function __construct(private Closure $call, private string $key, private string $until, private string $instance) {}
    public function matches(string $profile,string $host,string $definition): bool { return true; }
    public function start(): LaunchedSession
    {
        $session=($this->call)(Operation::Register,['instance'=>$this->instance,'name'=>'Reviewer',
            'valid_until'=>$this->until],bearer:$this->key);
        $this->client=$session['id'];
        return $this->point=LaunchedSession::fromAddress($session['contact_point_id'],$this->instance);
    }
};
$observer=new AgentLaunchWorker(new RunJournal($store),new CurrentAccess($store),$store,$target,$device,$definitions[$north],$witness);
$see=fn()=>$read($opening)['ready_contact'] ?? null;
$f->check($observer->step($phone,$opening)==='completed' && !$see(),'Wrapper success is not presence');
$contact=$witness->point->contact;
$f->sql("INSERT INTO session_activity(contact_id,instance_id,request_id,state,client,project,observed_at)
    VALUES (?,?,?,'idle','Codex','Elsewhere',clock_timestamp())",[$contact,$witness->point->instance,$f->id('fresh')]);
$f->check(!$see(),'Different project');
$f->sql("UPDATE session_activity SET project='Playground' WHERE contact_id=?",[$contact]);
$f->check($see()===$contact,'Only the freshly registered session opens');
$firstMessage=$call(Operation::Send,['target'=>['kind'=>'contact_point','id'=>$see()],
    'content'=>['type'=>'text','version'=>1,'text'=>'Confirm the folder']],202);
$delivery=$firstMessage['deliveries'][0];
$attempt=$call(Operation::Dispatch,['delivery_id'=>$delivery['id'],'instance'=>$witness->point->instance],
    202,bearer:$hostKey,revision:$delivery['revision']);
$call(Operation::Acknowledge,['delivery_id'=>$delivery['id'],'attempt_id'=>$attempt['attempt_id'],
    'evidence'=>'transmitted'],bearer:$hostKey,revision:$attempt['revision']);
$firstAnswer=$tools->call($witness->client,$f->registry->visible($witness->client),(object)[
    'name'=>Operation::Send->tool(),'arguments'=>(object)['request_id'=>$f->id('first.reply'),
        'expires_at'=>$f->ids['write_time'],'input'=>(object)['in_reply_to'=>$firstMessage['id'],
            'content'=>(object)['type'=>'text','version'=>1,'text'=>'Folder ready']]]]);
$f->check(($firstAnswer['structuredContent']['result']['in_reply_to'] ?? null)===$firstMessage['id'],
    'The newly registered session can answer the first phone message');
$f->check(!isset(array_column($call(Operation::Launches,[])['items'],null,'id')[$opening]['ready_contact']),
    'No live shortcut in the list');
$f->sql('UPDATE session_activity SET instance_id=? WHERE contact_id=?',[$f->id('wrong.instance'),$contact]);
$f->check(!$see(),'An unrelated instance cannot prove readiness');
$f->sql('UPDATE session_activity SET instance_id=? WHERE contact_id=?',[$witness->point->instance,$contact]);
$f->sql("UPDATE session_activity SET observed_at=now()-interval '30 seconds' WHERE contact_id=?",[$contact]);
$f->check(!$see(),'Stale observation');
$f->sql('UPDATE session_activity SET observed_at=clock_timestamp() WHERE contact_id=?',[$contact]);
$f->sql('UPDATE launch_target SET online_until=now() WHERE profile_id=?',[$target]);
$f->check(!$see(),'Host offline');
$f->sql("UPDATE launch_target SET online_until=now()+interval '1 hour' WHERE profile_id=?",[$target]);
$f->check($see()===$contact,'Same authorized destination returns');
$f->sql("DELETE FROM allowed_operation WHERE context_id=? AND operation='launches.request'",[$phone]);
$f->check(!$see(),'Read-only launch history grants no shortcut');
$grant('phone',Operation::Launch);
$f->check($see()===$contact,'Restoring the right returns only the initial contact');
$f->sql('DELETE FROM allowed_contact WHERE context_id=? AND contact_id=?',[$phone,$contact]);
$f->check(!$see(),'Contact access withdrawn');
$f->sql('INSERT INTO allowed_contact VALUES (?,?,?)',[$f->id('home'),$phone,$contact]);
$rotate();
$f->check(!$see(),'Changed assignment');
$invalid=new class implements AgentLauncher {
    public function matches(string $profile,string $host,string $definition): bool { return true; }
    public function start(): bool|LaunchedSession
    {
        return LaunchedSession::fromAddress('malformed','instance') ?? true;
    }
};
$unlinked=$call(Operation::Launch,$startInput($target),202)['items'][0]['id'];
$withoutAddress=new AgentLaunchWorker(new RunJournal($store),new CurrentAccess($store),$store,$target,$device,
    $definitions[$north],$invalid);
$f->check($withoutAddress->step($phone,$unlinked)==='completed' && !isset($read($unlinked)['ready_contact']),
    'Invalid address from a substitute never rolls back a successful launch');
