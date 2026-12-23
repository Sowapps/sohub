<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Application\Context;
use Sowapps\SoHub\Infrastructure\Realtime;
use Sowapps\SoHub\Protocol\Operation;
use Symfony\Component\Uid\Uuid;

// Run from the Forge web container. No real account, message, receipt or endpoint is read.
if (PHP_SAPI !== 'cli') exit(2);
require 'vendor/autoload.php';

function probe(string $method, string $topic, string $token = ''): array
{
    $stream = stream_socket_client('tcp://gateway:8080', timeout: 4);
    if (!$stream) throw new RuntimeException('Gateway unavailable.');
    stream_set_timeout($stream, 5);
    $headers = $token ? "Authorization: Bearer $token\r\n" : '';
    $path = '/.well-known/mercure?'.http_build_query(['match'=>$topic]);
    fwrite($stream,"$method $path HTTP/1.1\r\nHost: sohub.forge.sowapps.com\r\nAccept: text/event-stream\r\n".$headers."\r\n");
    $status = (int) (explode(' ', (string) fgets($stream))[1] ?? 0);
    while (($line = fgets($stream)) !== false && trim($line) !== '') {}
    return [$stream,$status];
}

$id = static fn () => (string) Uuid::v4();
$org = $id();
$device = $id();
$viewer = new Context($id(),$org,$id(),null,$id(),$id(),null,$device,'web',[Operation::Inbox]);
$grant = Realtime::subscription($viewer) ?? throw new RuntimeException('Subscription unavailable.');
$topic = $grant['topic'];
if (probe('POST',$topic)[1] !== 405 || !in_array(probe('GET',$topic)[1],[401,403],true)) {
    throw new RuntimeException('Unexpected gateway policy.');
}
[$stream,$code] = probe('GET',$topic,$grant['token']);
if ($code !== 200) throw new RuntimeException("Stream unavailable ($code).");
$pdo = new PDO(getenv('SOHUB_DSN'),getenv('PGUSER'),getenv('PGPASSWORD'));
$pdo->prepare('SELECT pg_notify(?,?)')->execute([Realtime::CHANNEL,json_encode(['o'=>$org,'p'=>$device])]);
$deadline = time()+8;
while (time() < $deadline && ($line = fgets($stream,4096)) !== false) {
    if (preg_match('/^data: *\{"changed":true\}$/D',trim($line))) {
        echo "Private PostgreSQL signal through relay, hub and gateway passed. Anonymous reads and external writes refused.\n";
        exit(0);
    }
}
throw new RuntimeException('No private event received.');
