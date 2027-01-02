<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Application\{FolderReader, InspectionWorker};
use Sowapps\SoHub\Http\Mcp\Tools;
use Sowapps\SoHub\Infrastructure\{CurrentAccess,Database,FolderInspection,RunJournal};
use Sowapps\SoHub\Protocol\{Operation, Fault};

$phone=$f->id('phone');
$pc=$f->id('desk');
$f->sql("INSERT INTO access_context(id,organization_id,actor_id,client_id,session_id,source_id,channel,expires_at)
    SELECT ?,organization_id,actor_id,client_id,session_id,source_id,'mcp',expires_at FROM access_context WHERE id=?",[$pc,$phone]);
foreach ([Operation::Launch,Operation::Launches,Operation::ControlRun] as $op) $grant('desk',$op);
$call(Operation::Launches,[],403);
$north=$f->id('north');
$south=$f->id('south');
$definitions=[$north=>$f->id('north.rev'),$south=>$f->id('south.rev')];
foreach (['target','group','network','all'] as $scope) {
    $id=$f->id('inspect.'.$scope);
    $f->sql("INSERT INTO launch_profile VALUES (?,?,?,'Workshop','Studio',?,'inspect.files.v1',1,now()+interval '1 hour')",
        [$id,$f->id('home'),$f->id('person'),$scope]);
    foreach ([$pc,$phone] as $source) $f->sql('INSERT INTO launch_access VALUES (?,?)',[$source,$id]);
    foreach ([$north=>'North',$south=>'South'] as $host=>$name) {
        $f->sql("INSERT INTO launch_target VALUES (?,?,?,?,?,now()+interval '1 hour')",
            [$id,$host,$name,$definitions[$host],$host===$north?1:2]);
        if ($scope==='target') break;
    }
}
require __DIR__.'/shared-text.php';
$choose=static function ($scope) use ($call) {
    $offers=array_column($call(Operation::Launches,[])['offers'],null,'scope');
    return ['offer_id'=>$offers[$scope]['id'],'revision'=>$offers[$scope]['revision'],'kind'=>'documents'];
};
$tools=new Tools($f->registry);
$allowed=$f->registry->visible($pc);
$f->check(count($tools->listing($allowed,new stdClass())['tools'])===4,'Discovery metadata accompanies the three launch tools');
$exact=$choose('target');
$call(Operation::Launches,[],403,'other');
$call(Operation::Launch,$exact+['command'=>'run'],400);
$call(Operation::Launch,['revision'=>'old']+$exact,409);
$call(Operation::Launches,['date'=>'2026-02-31'],400);
$call(Operation::Launches,['cursor'=>'invalid'],400);
$write=['request_id'=>$f->id('one.start'),'expires_at'=>gmdate('Y-m-d\TH:i:s\Z',time()+240),'input'=>$exact];
$params=json_decode(json_encode(['name'=>Operation::Launch->tool(),'arguments'=>$write]));
$start=$tools->call($pc,$allowed,$params);
$f->check(!$start['isError'] && $start['structuredContent']==$tools->call($pc,$allowed,$params)['structuredContent'],'One MCP intent across a reconnect');
$item=$start['structuredContent']['result']['items'][0];
$f->check($item['state']==='recorded' && $item['server']==='North','Immediate named receipt');
$run=$item['id'];
$factory=static function ($host,$profile,FolderReader $reader) use ($db,$definitions) {
    $store = new Database($db);
    return new InspectionWorker(new RunJournal($store),new CurrentAccess($store),$store,$profile,$host,$definitions[$host],$reader);
};
$refusal=static function ($attempt) use ($f) {
    try { $attempt(); throw new LogicException('Expected refusal'); }
    catch (Fault $error) { $f->check(in_array($error->status,[403,404],true),'Fresh right or target required'); }
};
$action=static fn ($row,$answer,$status=202) => $call(Operation::ControlRun,
    ['run_id'=>$row['id'],'expected_revision'=>$row['revision'],'action'=>$answer],$status)['items'][0] ?? null;
$read=static fn ($run) => $call(Operation::Launches,['run_id'=>$run])['items'][0];
$path=sys_get_temp_dir().'/inspection-'.bin2hex(random_bytes(12));
mkdir($path,0700);
try {
    for ($i=0;$i<26;++$i) touch($path.'/file-'.$i.'.md');
    touch($path.'/.hidden.md');
    touch($path.'/skip.png');
    symlink($path.'/file-1.md',$path.'/link.md');
    $disk=new FolderInspection($path);
    $remote=new class implements FolderReader {
        public int $calls=0;
        public function inspect(string $kind,bool $includeCount): array
        {
            if (++$this->calls===1) throw new RuntimeException('Confirmed failure');
            return ['Remote.md'];
        }
    };
    $worker=$factory($north,$exact['offer_id'],$disk);
    $refusal(fn()=>$factory($south,$exact['offer_id'],$remote)->step($pc,$run));
    $f->check($worker->step($pc,$run)==='running' && $read($run)['percent']===10,'First claim');
    $worker=$factory($north,$exact['offer_id'],$disk);
    $f->check($worker->step($pc,$run)==='waiting','Reopen and see pending input');
    $question=$read($run);
    $action($question,'yes');
    $action($question,'no',409);
    $f->check($worker->step($pc,$run)==='completed' && $worker->step($pc,$run)==='completed','Single response and durable completion');
    $first=$call(Operation::Launches,['run_id'=>$run]);
    $next=$call(Operation::Launches,['run_id'=>$run,'cursor'=>$first['next']]);
    $f->check($first['lines'][0]==='Files: 26' && count($first['lines'])===20 && count($next['lines'])===7
        && !isset($next['next']) && $next['items'][0]['answer']==='yes','Bounded output after revisit');
    $filter=['folder'=>'Workshop','author'=>$item['author'],'date'=>substr($item['created_at'],0,10),'state'=>'completed'];
    $f->check(count($call(Operation::Launches,$filter)['items'])===1 && !$call(Operation::Launches,['author'=>'other']+$filter)['items'],'All filters intersect');
    $action($read($run),'retry',409);
    $request=$f->id('fan');
    $all=$choose('all');
    $fan=$call(Operation::Launch,$all,202,request:$request)['items'];
    $f->check(array_column($fan,'server')===['North','South'] && $call(Operation::Launch,$all,request:$request)['items']==$fan,
        'One immutable receipt per selected target');
    $call(Operation::Launch,$exact,409,request:$request);
    $worker=$factory($north,$all['offer_id'],$disk);
    $stop=$action($fan[0],'stop');
    $f->check($stop['state']==='stop_requested' && $worker->step($phone,$fan[0]['id'])==='stopped','Stop confirmation is separate');
    $action($read($fan[0]['id']),'retry',409);
    $worker=$factory($south,$all['offer_id'],$remote);
    $current=$fan[1];
    foreach (['failed','completed'] as $expected) {
        $id=$current['id'];
        $worker->step($phone,$id);
        $worker->step($phone,$id);
        $action($read($id),'no');
        $f->check($worker->step($phone,$id)===$expected && $worker->step($phone,$id)===$expected,'One remote effect despite repeat');
        if ($expected==='failed') {
            $failed=$read($id);
            $current=$action($failed,'retry');
            $action($failed,'retry',409);
        }
    }
    $f->check($remote->calls===2 && $read($id)['server']==='South','Retry only the failed member');
    // Two separately pinned processes, both restarted on every pass. Only fixture roots are read.
    $otherPath=$path.'/south';
    mkdir($otherPath,0700);
    touch($otherPath.'/South.md');
    try {
        $runs=$call(Operation::Launch,$all,202)['items'];
        $pass=static function () use ($north,$south,$path,$otherPath,$all,$definitions,$schema,$f) {
            $processes=[];
            foreach ([$north=>$path,$south=>$otherPath] as $host=>$root) {
                $env=['SOHUB_DSN'=>getenv('SOHUB_TEST_DSN'),'PGOPTIONS'=>"-c search_path=$schema",
                    'SOHUB_INSPECTION_HOST'=>$host,'SOHUB_INSPECTION_ROOT'=>$root,
                    'SOHUB_INSPECTION_PROFILE'=>$all['offer_id'],'SOHUB_INSPECTION_DEFINITION'=>$definitions[$host]];
                foreach (['PGUSER','PGPASSWORD','PATH','LD_LIBRARY_PATH','PHPRC','PHP_INI_SCAN_DIR'] as $name) {
                    if (getenv($name)!==false) $env[$name]=getenv($name);
                }
                $processes[]=proc_open([PHP_BINARY,dirname(__DIR__,2).'/scripts/inspect-folder.php'],
                    [0=>['file','/dev/null','r'],1=>STDOUT,2=>STDERR],$pipes,null,$env);
            }
            foreach ($processes as $process) $f->check(proc_close($process)===0,'Isolated inspection host succeeded');
        };
        $pass();
        $pass();
        foreach ($runs as $pending) $action($read($pending['id']),'yes');
        $pass();
        $pass();
        $outputs=array_map(fn($run)=>$call(Operation::Launches,['run_id'=>$run['id']])['lines'],$runs);
        $f->check($outputs[0][0]==='Files: 26' && $outputs[1]===['Files: 1','South.md'],'Independent hosts and roots kept separate');
    } finally {
        unlink($otherPath.'/South.md');
        rmdir($otherPath);
    }
    $f->sql('INSERT INTO launch_access VALUES (?,?)',[$f->id('other'),$exact['offer_id']]);
    $f->check(!$call(Operation::Launches,[],actor:'other')['offers'],'A foreign actor cannot discover a misassigned scope');
    $call(Operation::Launches,['run_id'=>$run],404,'other');
    $call(Operation::ControlRun,['run_id'=>$run,'expected_revision'=>1,'action'=>'stop'],404,'other');

    require __DIR__.'/inspection-outbound.php';
    require __DIR__.'/inspection-search.php';
    require __DIR__.'/inspection-selection.php';
    // Interleave a second pass while the first is outside its transaction.
    foreach (['stop','withdraw','late'] as $race) {
        $row=$call(Operation::Launch,$exact,202)['items'][0];
        $id=$row['id'];
        $probe=new class implements FolderReader {
            public Closure $during;
            public function inspect(string $kind,bool $count): array {
                ($this->during)();
                return ['Should never be displayed'];
            }
        };
        $reader=$factory($north,$exact['offer_id'],$probe);
        $reader->step($phone,$id);
        $reader->step($phone,$id);
        $action($read($id),'yes');
        $probe->during=static function () use ($f,$read,$action,$reader,$phone,$id,$race,$exact) {
            if ($race==='stop') {
                $action($read($id),'stop');
                $f->check($reader->step($phone,$id)==='stop_requested','Another poll cannot acknowledge a read in flight');
            } elseif ($race==='withdraw') {
                $f->sql('DELETE FROM launch_access WHERE context_id=? AND profile_id=?',[$phone,$exact['offer_id']]);
            } else {
                $f->sql("UPDATE launch_run SET claimed_at=now()-interval '61 seconds' WHERE id=?",[$id]);
            }
        };
        $f->check($reader->step($phone,$id)===($race==='late'?'unknown':'stopped'),'Stop, withdrawal or uncertain end');
        if ($race==='withdraw') $f->sql('INSERT INTO launch_access VALUES (?,?)',[$phone,$exact['offer_id']]);
        $f->check(!$call(Operation::Launches,['run_id'=>$id])['lines'],'No output after stop, revocation or lost claim');
        $action($read($id),'retry',409);
    }
    $f->sql('DELETE FROM launch_access WHERE context_id=? AND profile_id=?',[$pc,$exact['offer_id']]);
    $f->check($tools->call($pc,$allowed,$params)['isError'],'No receipt replay after withdrawal');
    $f->sql('INSERT INTO launch_access VALUES (?,?)',[$pc,$exact['offer_id']]);
    $params->arguments->request_id=$f->id('lost.context');
    $lost=$tools->call($pc,$allowed,$params)['structuredContent']['result']['items'][0];
    $f->sql('DELETE FROM launch_access WHERE context_id=? AND profile_id=?',[$pc,$exact['offer_id']]);
    $action($lost,'stop');
    $f->check($reader->step($pc,$lost['id'])==='stopped','Phone stop retires a revoked initiator');
    // A withdrawn batch larger than one poll must not starve a newer item.
    $f->sql('INSERT INTO launch_access VALUES (?,?)',[$pc,$exact['offer_id']]);
    for ($i=0;$i<33;++$i) {
        $params->arguments->request_id=$f->id('queue.'.$i);
        $f->check(!$tools->call($pc,$allowed,$params)['isError'],'Prepare independent queue item');
    }
    $f->sql('DELETE FROM launch_access WHERE context_id=? AND profile_id=?',[$pc,$exact['offer_id']]);
    $latest=$call(Operation::Launch,$exact,202)['items'][0];
    $journal=new RunJournal(new Database($db));
    for ($poll=0;$poll<2;++$poll) {
        foreach ($journal->pending($exact['offer_id'],$north,$definitions[$north]) as $job) {
            $reader->step($job['context_id'],$job['id']);
        }
    }
    $f->check($read($latest['id'])['state']==='running','New work starts behind more than one batch of revoked work');
    $history=$call(Operation::Launches,['state'=>'stopped']);
    $following=$call(Operation::Launches,['state'=>'stopped','cursor'=>$history['next']]);
    $f->check(count($history['items'])===20 && count($following['items'])>=13
        && !array_intersect(array_column($history['items'],'id'),array_column($following['items'],'id')),'Disjoint history pages');
    if (getenv('PW')) {
        $f->sql("UPDATE launch_target SET online_until=now() WHERE profile_id=? AND host_id=?",[$f->id('inspect.group'),$north]);
        $accessBrowser = true;
        putenv('SOHUB_BROWSER_ONLY=launch-live');
        require dirname(__DIR__).'/http/run.php';
    }
    $f->sql('UPDATE launch_target SET online_until=now() WHERE host_id=?',[$north]);
    $offlineRequest = ['request_id'=>$f->id('offline.launch')] + $write;
    $offline = $tools->call($pc,$allowed,(object)['name'=>Operation::Launch->tool(),
        'arguments'=>json_decode(json_encode($offlineRequest, JSON_THROW_ON_ERROR), flags:JSON_THROW_ON_ERROR)]);
    $f->check(!str_contains($offline['content'][0]['text'],'offline'), 'A withdrawn offer reveals no availability');
    $f->sql('INSERT INTO launch_access VALUES (?,?)',[$pc,$exact['offer_id']]);
    $offline = $tools->call($pc,$allowed,(object)['name'=>Operation::Launch->tool(),
        'arguments'=>json_decode(json_encode($offlineRequest, JSON_THROW_ON_ERROR), flags:JSON_THROW_ON_ERROR)]);
    $f->sql('DELETE FROM launch_access WHERE context_id=? AND profile_id=?',[$pc,$exact['offer_id']]);
    $detail = json_decode($offline['content'][0]['text'], true, flags:JSON_THROW_ON_ERROR)['error'];
    $f->check($offline['isError'] && $detail['reason']==='offline' && $detail['code']==='unavailable',
        'Offline explanation preserves the original service error');
    $call(Operation::Launch,$exact,503);
    foreach (['network','group'] as $scope) {
        $select=$choose($scope);
        if ($scope==='group') {
            $f->sql('UPDATE launch_target SET online_until=now() WHERE profile_id=? AND host_id=?',[$select['offer_id'],$south]);
            $call(Operation::Launch,$select,503);
            $f->sql("UPDATE launch_target SET online_until=now()+interval '1 hour' WHERE profile_id=? AND host_id=?",[$select['offer_id'],$south]);
        }
        $request=$f->id('withdraw.'.$scope);
        $task=$call(Operation::Launch,$select,202,request:$request)['items'];
        $f->check(array_column($task,'server')===['South'],'First eligible member only');
        $worker=$factory($south,$select['offer_id'],$remote);
        if ($scope==='network') {
            $f->sql('UPDATE launch_profile SET revision=revision+1 WHERE id=?',[$select['offer_id']]);
            $call(Operation::Launch,$select,409);
        } else {
            $f->sql('DELETE FROM launch_access WHERE context_id=? AND profile_id=?',[$phone,$select['offer_id']]);
            $call(Operation::Launches,['run_id'=>$task[0]['id']],404);
            $call(Operation::Launch,$select,403,request:$request);
        }
        $f->check($worker->step($phone,$task[0]['id'])==='stopped' && $remote->calls===2,'Revoked or stale job retires without reading');
    }
} finally {
    foreach (new FilesystemIterator($path) as $entry) unlink($entry->getPathname());
    rmdir($path);
}
require __DIR__.'/agent-start.php';
