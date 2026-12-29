<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Application\InspectionInterrupted;
use Sowapps\SoHub\Infrastructure\{FolderInspection,OutboundInspection};

// No application bootstrap, account, database extension or inherited socket on the inspected host.
if (PHP_SAPI !== 'cli' || extension_loaded('pdo')) exit(2);
foreach (glob('/proc/self/fd/*') as $path) {
    if (str_starts_with((string)@readlink($path), 'socket:')) exit(2);
}
[$endpoint,$dir,$root,$scope,$dropAfterRead,$allowHidden] = json_decode(stream_get_contents(STDIN), true, 8, JSON_THROW_ON_ERROR);
if (!preg_match('/^127\.0\.0\.1:[0-9]{1,5}$/D', $endpoint)) exit(2);
$context = stream_context_create(['ssl'=>[
    'local_cert'=>"$dir/host.crt", 'local_pk'=>"$dir/host.key", 'cafile'=>"$dir/hub.crt",
    'verify_peer'=>true, 'verify_peer_name'=>true, 'peer_name'=>'hub.test',
]]);
$stream = stream_socket_client('tls://'.$endpoint, $errno, $error, 5, STREAM_CLIENT_CONNECT, $context);
if (!$stream || !stream_set_timeout($stream, 5)) exit(2);
$src = dirname(__DIR__,2).'/src';
require "$src/Application/FolderReader.php";
require "$src/Application/HiddenFolderReader.php";
require "$src/Application/BoundFolderReader.php";
require "$src/Application/InspectionInterrupted.php";
require "$src/Infrastructure/FolderInspection.php";
require "$src/Infrastructure/InspectionStream.php";
require "$src/Infrastructure/OutboundInspection.php";
try {
    $reader=new FolderInspection($root,$allowHidden);
    if ($dropAfterRead) {
        $reader=new class($reader) implements \Sowapps\SoHub\Application\FolderReader {
            public function __construct(private FolderInspection $disk) {}
            public function inspect(string $kind,bool $count): array
            {
                if (!$this->disk->inspect($kind,$count)) exit(2);
                exit(4);
            }
        };
    }
    OutboundInspection::serve($stream, $scope, $reader);
} catch (InspectionInterrupted) {
    exit(3);
}
