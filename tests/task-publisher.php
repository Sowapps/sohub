<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Link\{LocalPublisher, PublisherSession, SessionPublisher, TaskPublisher};
use Sowapps\SoHub\Protocol\{Contract, Operation};
use Symfony\Component\Uid\Uuid;

require dirname(__DIR__).'/vendor/autoload.php';

function taskCheck(bool $ok): void
{
    if (!$ok) throw new RuntimeException('Unexpected task publisher behavior.');
}

$contact = (string) Uuid::v7();
$owner = new class($contact) implements PublisherSession {
    public function __construct(public readonly string $contact, public bool $live=true) {}
    public function observe(): bool { return $this->live; }
};
class NoTask implements SessionPublisher
{
    public function publish(string $id, string $expires, string $text, ?array $form=null, ?string $reply=null,
        ?bool $caption=null, array $images=[], ?stdClass $actions=null): string
    { throw new RuntimeException('Unexpected publication'); }
    public function resolve(stdClass $args): stdClass { throw new RuntimeException(); }
    public function peers(stdClass $args, bool $write): stdClass { throw new RuntimeException(); }
}
$reply = new class extends NoTask implements TaskPublisher {
    public array $calls = [];
    public function task(string $kind, stdClass $args): stdClass
    {
        $op = match ($kind) {
            'tasks'=>Operation::Tasks,'declare'=>Operation::Declare,'task-update'=>Operation::UpdateTask,
        };
        Contract::input($op,$args);
        $this->calls[] = $kind;
        return (object)['accepted'=>$kind];
    }
};

$folder = sys_get_temp_dir().'/task-'.bin2hex(random_bytes(6));
if (!mkdir($folder,0700)) throw new RuntimeException();
try {
    $request = function (LocalPublisher $publisher, array $input) use ($folder,$contact): string {
        $socket = stream_socket_client('unix://'.$folder.'/'.$contact.'.sock');
        stream_set_timeout($socket,1);
        fwrite($socket,json_encode($input + ['contact'=>$contact],JSON_THROW_ON_ERROR)."\n");
        $publisher->tick();
        $result = trim((string) fgets($socket));
        fclose($socket);
        return $result;
    };
    $query = ['task'=>'tasks','arguments'=>(object)[]];
    $without = new LocalPublisher($folder,$owner,new NoTask());
    taskCheck($request($without,$query)==='');
    unset($without);
    $publisher = new LocalPublisher($folder,$owner,$reply);
    taskCheck($request($publisher,['contact'=>(string)Uuid::v7()]+$query)==='');
    taskCheck($request($publisher,['task'=>'shell']+$query)==='');
    taskCheck($request($publisher,['command'=>'script']+$query)==='');
    $owner->live = false;
    taskCheck($request($publisher,$query)==='');
    $owner->live = true;
    $write = ['request_id'=>(string) Uuid::v7(),'expires_at'=>gmdate('Y-m-d\TH:i:s\Z',time()+120)];
    $offer = ['key'=>'report','version'=>1,'title'=>'Prepare report','description'=>'Last week','cancellable'=>true];
    $start = ['task_id'=>(string) Uuid::v7(),'state'=>'running'];
    foreach (['declare'=>$write+['input'=>$offer],'tasks'=>(object)[],
        'task-update'=>$write+['expected_revision'=>1,'input'=>$start]] as $kind=>$arguments) {
        $actual = $request($publisher,['task'=>$kind,'arguments'=>$arguments]);
        taskCheck(json_decode($actual,true)===['accepted'=>$kind]);
    }
    taskCheck($reply->calls===['declare','tasks','task-update']);
    echo "Substitute task publisher, unsupported publisher, foreign contact and lost binding passed.\n";
} finally {
    unset($publisher,$without);
    rmdir($folder);
}
