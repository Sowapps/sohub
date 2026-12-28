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
$choose=static function ($scope) use ($call) {
    $offers=array_column($call(Operation::Launches,[])['offers'],null,'scope');
    return ['offer_id'=>$offers[$scope]['id'],'revision'=>$offers[$scope]['revision'],'kind'=>'documents'];
};
$tools=new Tools($f->registry);
$allowed=$f->registry->visible($pc);
$f->check(count($tools->listing($allowed,new stdClass())['tools'])===3,'MCP has exactly three explicit grants');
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
    if (getenv('PW')) {
        $accessBrowser = true;
        putenv('SOHUB_BROWSER_ONLY=launch-live');
        require dirname(__DIR__).'/http/run.php';
    }
    $f->sql('UPDATE launch_target SET online_until=now() WHERE host_id=?',[$north]);
    $call(Operation::Launch,$exact,503);
    foreach (['network','group'] as $scope) {
        $select=$choose($scope);
        $task=$call(Operation::Launch,$select,202)['items'];
        $f->check(array_column($task,'server')===['South'],'First eligible member only');
        $worker=$factory($south,$select['offer_id'],$remote);
        if ($scope==='network') {
            $f->sql('UPDATE launch_profile SET revision=revision+1 WHERE id=?',[$select['offer_id']]);
            $call(Operation::Launch,$select,409);
        } else {
            $f->sql('DELETE FROM launch_access WHERE context_id=? AND profile_id=?',[$phone,$select['offer_id']]);
            $call(Operation::Launches,['run_id'=>$task[0]['id']],404);
        }
        $refusal(fn()=>$worker->step($phone,$task[0]['id']));
    }
} finally {
    foreach (new FilesystemIterator($path) as $entry) unlink($entry->getPathname());
    rmdir($path);
}
