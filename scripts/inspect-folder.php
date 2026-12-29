<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Application\InspectionWorker;
use Sowapps\SoHub\Infrastructure\{CurrentAccess,Database,FolderInspection,RunJournal};
use Sowapps\SoHub\Protocol\Fault;
use Symfony\Component\Uid\Uuid;

require dirname(__DIR__).'/vendor/autoload.php';

// One bounded pass. Provision only on an approved inspection host. No paths from the hub.
if (PHP_SAPI!=='cli' || $argc!==1) exit(2);
$profile=getenv('SOHUB_INSPECTION_PROFILE');
$host=getenv('SOHUB_INSPECTION_HOST');
$definition=getenv('SOHUB_INSPECTION_DEFINITION');
$root=getenv('SOHUB_INSPECTION_ROOT');
if (!$root || realpath($root)!==$root || !is_dir($root) || $root==='/'
    || !Uuid::isValid((string)$profile) || !Uuid::isValid((string)$host) || !Uuid::isValid((string)$definition)) exit(2);
$db=new Database(new PDO(getenv('SOHUB_DSN'),getenv('PGUSER') ?: null,getenv('PGPASSWORD') ?: null));
$journal=new RunJournal($db);
$reader=new FolderInspection($root,getenv('SOHUB_INSPECTION_HIDDEN_NAMES')==='1');
$worker=new InspectionWorker($journal,new CurrentAccess($db),$db,$profile,$host,$definition,$reader);
$blocked=0;
foreach ($journal->pending($profile,$host,$definition) as $run) {
    try {
        $worker->step($run['context_id'],$run['id']);
    } catch (Fault $error) {
        ++$blocked;
    }
}
exit($blocked ? 1 : 0);
