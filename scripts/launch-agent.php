<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Application\AgentLaunchWorker;
use Sowapps\SoHub\Infrastructure\{CurrentAccess,Database,ProjectAgentLauncher,RunJournal};
use Sowapps\SoHub\Protocol\Fault;
use Symfony\Component\Uid\Uuid;

require dirname(__DIR__).'/vendor/autoload.php';

if (PHP_SAPI!=='cli' || $argc!==1 || !function_exists('posix_geteuid') || posix_geteuid()===0) exit(2);
$profile=(string)getenv('SOHUB_AGENT_PROFILE');
$host=(string)getenv('SOHUB_AGENT_HOST');
$definition=(string)getenv('SOHUB_AGENT_DEFINITION');
$root=(string)getenv('SOHUB_AGENT_ROOT');
$digest=(string)getenv('SOHUB_AGENT_SHA256');
if (!Uuid::isValid($profile) || !Uuid::isValid($host) || !Uuid::isValid($definition)
    || !$root || realpath($root)!==$root || !preg_match('/^[a-f0-9]{64}$/D',$digest)) exit(2);
$db=new Database(new PDO(getenv('SOHUB_DSN'),getenv('PGUSER') ?: null,getenv('PGPASSWORD') ?: null));
$store=new RunJournal($db);
$launcher=new ProjectAgentLauncher($profile,$host,$definition,$root,$digest);
$worker=new AgentLaunchWorker($store,new CurrentAccess($db),$db,$profile,$host,$definition,$launcher);
$status=0;
foreach ($store->pending($profile,$host,$definition,true) as $run) {
    try {
        $result=$worker->step($run['context_id'],$run['id']);
        if ($result!=='completed') $status=1;
    } catch (Fault $error) {
        $status=1;
    }
}
exit($status);
