<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Application\{AgentLauncher,AgentLaunchWorker};
use Sowapps\SoHub\Infrastructure\{CurrentAccess,Database,RunJournal};
use Sowapps\SoHub\Protocol\Operation;

// Two independent project roots. Their reviewed wrappers append one line and never open a session.
$root=sys_get_temp_dir().'/launch-'.bin2hex(random_bytes(12));
$wrapper=<<<'SH'
#!/bin/bash
# @author Florent HAZARD <f.hazard@sowapps.com>
test "$#" = 0 && test -z "${SOHUB_DSN:-}" || exit 3
printf 'started\n' >> starts
if test -f uncertain; then exit 4; fi
SH;
$hosts=[$north=>'North',$south=>'South'];
$paths=[];
$declaration=static function(string $scope) use ($f,$hosts,$definitions,$phone,$pc): string {
    $profile=$f->id('agent.'.$scope);
    $f->sql("INSERT INTO launch_profile VALUES (?,?,?,'Playground','Studio',?,'agent.start.v1',1,now()+interval '1 hour','Reviewer')",
        [$profile,$f->id('home'),$f->id('person'),$scope]);
    $f->sql('INSERT INTO launch_access(context_id,profile_id,agent_start) VALUES (?,?,true)',[$phone,$profile]);
    $f->sql('INSERT INTO launch_access(context_id,profile_id) VALUES (?,?)',[$pc,$profile]);
    foreach ($hosts as $host=>$name) {
        $f->sql("INSERT INTO launch_target VALUES (?,?,?,?,?,now()+interval '1 hour')",
            [$profile,$host,$name,$definitions[$host],$name==='North'?1:2]);
        if ($scope==='target') break;
    }
    return $profile;
};
$offer=static fn($profile)=>array_column($call(Operation::Launches,[])['offers'],null,'id')[$profile];
$startInput=static fn($profile)=>['offer_id'=>$profile,'revision'=>$offer($profile)['revision'],'kind'=>'agent'];
$target=$declaration('target');
$group=$declaration('group');
foreach (['network','all'] as $scope) {
    try {
        $f->sql('UPDATE launch_profile SET scope=? WHERE id=?',[$scope,$group]);
        throw new LogicException('Forbidden agent scope');
    } catch (PDOException $error) { $f->check($error->getCode()==='23514','No broad agent profile'); }
}
$f->check($offer($target)['contract']==='agent.start.v1' && $offer($target)['agent']==='Reviewer','Named agent on its own offer');
$input=$startInput($target);
$notGranted=(object)['name'=>Operation::Launch->tool(),'arguments'=>(object)['request_id'=>$f->id('no.agent'),
    'expires_at'=>$f->ids['write_time'],'input'=>(object)$input]];
$f->check($tools->call($pc,$allowed,$notGranted)['isError'],'Ordinary profile membership is not an agent grant');
$call(Operation::Launch,['kind'=>'images']+$input,400);
$call(Operation::Launch,['kind'=>'agent']+$exact,400);
$call(Operation::Launch,$input+['hidden_names'=>false],400);
foreach (['prompt','path','command'] as $extra) $call(Operation::Launch,$input+[$extra=>'ignored'],400);
try {
    foreach ($hosts as $host=>$name) {
        $paths[$host]=$root.'/'.$name;
        if (!mkdir($paths[$host].'/scripts/dev',0700,true)) throw new RuntimeException();
        $file=$paths[$host].'/scripts/dev/sohub-start.sh';
        file_put_contents($file,$wrapper);
        chmod($file,0700);
    }
    $passes=static function (string $profile, ?string $uncertain=null) use ($paths,$wrapper,$definitions,$schema,$f) {
        $workers=[];
        foreach ($paths as $host=>$path) {
            $env=['SOHUB_DSN'=>getenv('SOHUB_TEST_DSN'),'PGOPTIONS'=>"-c search_path=$schema",
                'SOHUB_AGENT_PROFILE'=>$profile,'SOHUB_AGENT_HOST'=>$host,'SOHUB_AGENT_DEFINITION'=>$definitions[$host],
                'SOHUB_AGENT_ROOT'=>$path,'SOHUB_AGENT_SHA256'=>hash('sha256',$wrapper)];
            foreach (['PGUSER','PGPASSWORD','PATH','LD_LIBRARY_PATH','PHPRC','PHP_INI_SCAN_DIR'] as $name) {
                if (getenv($name)!==false) $env[$name]=getenv($name);
            }
            $workers[$host]=proc_open([PHP_BINARY,dirname(__DIR__,2).'/scripts/launch-agent.php'],
                [0=>['file','/dev/null','r'],1=>STDOUT,2=>STDERR],$pipes,null,$env);
        }
        foreach ($workers as $host=>$worker) $f->check(proc_close($worker)===($uncertain===$host?1:0),'Isolated host pass');
    };
    $starts=static fn($host)=>is_file($paths[$host].'/starts') ? count(file($paths[$host].'/starts')) : 0;
    $one=$call(Operation::Launch,$input,202)['items'][0];
    $f->check($one['server']==='North' && $one['kind']==='agent' && !$offer($target)['available'],'Chosen target consumes its revision');
    $call(Operation::Launch,$input,409);
    $refusal(fn()=>$factory($north,$target,$disk)->step($phone,$one['id']));
    $passes($target);
    $passes($target);
    $f->check($read($one['id'])['state']==='completed' && $starts($north)===1 && !$starts($south),'One confirmed named start');
    $action($read($one['id']),'retry',409);
    $call(Operation::Launches,['run_id'=>$one['id'],'name'=>'file'],400);

    $f->sql('UPDATE launch_target SET online_until=now() WHERE profile_id=? AND host_id=?',[$group,$north]);
    $input=$startInput($group);
    $request=$f->id('agent.recover');
    $accepted=$call(Operation::Launch,$input,202,request:$request);
    $selected=$accepted['items'][0];
    $f->check($selected['server']==='South' && count($accepted['items'])===1,'Only the first available group host');
    $f->sql("UPDATE launch_target SET online_until=now()+interval '1 hour' WHERE profile_id=? AND host_id=?",[$group,$north]);
    // JSON object keys can change order on a jsonb round trip. Compare every
    // field with its original type and retain the exact order of the items.
    $receipt=static function (array $value): array {
        ksort($value);
        foreach ($value['items'] as &$item) ksort($item);
        return $value;
    };
    $f->check($receipt($call(Operation::Launch,$input,request:$request))===$receipt($accepted),'Lost response recovers the pinned receipt');
    $passes($group);
    $passes($group);
    $f->check($read($selected['id'])['state']==='completed' && $starts($north)===1 && $starts($south)===1,'Recovered priority never moves a start');

    $advance=static fn()=>$f->sql('UPDATE launch_profile SET revision=revision+1 WHERE id=?',[$group]);
    $advance();
    $call(Operation::Launch,$input,409);
    touch($paths[$north].'/uncertain');
    $uncertain=$call(Operation::Launch,$startInput($group),202)['items'][0];
    $passes($group,$north);
    $passes($group);
    $observed=$read($uncertain['id']);
    $f->check($observed['state']==='unknown' && !$observed['retryable'] && $starts($north)===2,'Lost confirmation is never replayed');
    $action($observed,'retry',409);
    $call(Operation::Launch,$startInput($group),409);

    // Replace the adapter. A second worker sees the committed claim even before the first returns.
    $advance();
    $crash=$call(Operation::Launch,$startInput($group),202)['items'][0]['id'];
    $adapter=new class implements AgentLauncher {
        public Closure $probe;
        public int $calls=0;
        public function matches(string $profile,string $host,string $definition): bool { return true; }
        public function start(): ?bool {
            ++$this->calls;
            ($this->probe)();
            throw new RuntimeException('Lost host');
        }
    };
    $store=new Database($db);
    $worker=new AgentLaunchWorker(new RunJournal($store),new CurrentAccess($store),$store,$group,$north,$definitions[$north],$adapter);
    $adapter->probe=static fn()=>$f->check(!$db->inTransaction() && $worker->step($phone,$crash)==='running','Claim committed before launcher');
    try { $worker->step($phone,$crash); throw new LogicException('Expected interruption'); }
    catch (RuntimeException $error) { $f->check($error->getMessage()==='Lost host','Connection lost after claim'); }
    $f->sql("UPDATE launch_run SET claimed_at=now()-interval '61 seconds' WHERE id=?",[$crash]);
    $f->check($worker->step($phone,$crash)==='unknown' && $adapter->calls===1,'Expired claim cannot be reassigned');
    $byState=static fn($state)=>array_column($call(Operation::Launches,['state'=>$state])['items'],'id');
    $f->check(in_array($crash,$byState('unknown'),true) && !in_array($crash,$byState('running'),true),
        'History filters match the observed state after a lost host');
    $advance();
    $stale=$call(Operation::Launch,$startInput($group),202)['items'][0]['id'];
    $f->sql('UPDATE launch_target SET definition=? WHERE profile_id=? AND host_id=?',[$f->id('replaced.agent'),$group,$north]);
    $f->check($worker->step($phone,$stale)==='stopped' && $adapter->calls===1,'Stale definition blocked before launch');
    $f->sql('UPDATE launch_target SET definition=? WHERE profile_id=? AND host_id=?',[$definitions[$north],$group,$north]);
    $advance();
    $expired=$call(Operation::Launch,$startInput($group),202)['items'][0]['id'];
    $f->sql("UPDATE launch_run SET agent_until=now()-interval '10 seconds' WHERE id=?",[$expired]);
    $f->check($worker->step($phone,$expired)==='stopped' && $adapter->calls===1,'Expired request cannot start');
    $advance();
    $lostGrant=$call(Operation::Launch,$startInput($group),202)['items'][0]['id'];
    $f->sql('UPDATE launch_access SET agent_start=false WHERE profile_id=? AND context_id=?',[$group,$phone]);
    $call(Operation::Launches,['run_id'=>$lostGrant],404);
    $call(Operation::Launch,$input,403,request:$request);
    $f->check($worker->step($phone,$lostGrant)==='stopped' && $adapter->calls===1,'Withdrawn grant blocked before launch');
    require __DIR__.'/launch-session.php';
} finally {
    foreach ($paths as $path) {
        foreach (['starts','uncertain','scripts/dev/sohub-start.sh'] as $name) if (is_file($path.'/'.$name)) unlink($path.'/'.$name);
        rmdir($path.'/scripts/dev');
        rmdir($path.'/scripts');
        rmdir($path);
    }
    rmdir($root);
}
