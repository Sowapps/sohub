<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Protocol\Contract;
use Symfony\Component\Uid\Uuid;

require dirname(__DIR__).'/vendor/autoload.php';

if (PHP_SAPI !== 'cli' || ($argc !== 5 && !($argc===6 && $argv[5]==='--question')) || stream_isatty(STDIN)) {
    fwrite(STDERR, "Usage: php scripts/publish.php LEDGER CONTACT REQUEST_ID EXPIRES_AT [--question] < input\n");
    exit(2);
}
try {
    [, $ledger, $contact, $request_id, $expires_at] = $argv;
    $text = stream_get_contents(STDIN, 16385);
    $extra = [];
    if ($argc===6) {
        $question = \Sowapps\SoHub\Protocol\Json::object($text);
        if (!isset($question->text,$question->form) || count((array)$question)!==2 || !is_array($question->form)) {
            throw new RuntimeException();
        }
        $text = $question->text;
        $extra['form']=$question->form;
    }
    Contract::text($text);
    if (!Uuid::isValid($contact) || !Uuid::isValid($request_id)
        || !is_dir($ledger) || (fileperms($ledger) & 077) !== 0
        || !preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/D', $expires_at)
        || strtotime($expires_at) <= time() || strtotime($expires_at) > time()+86400) {
        throw new RuntimeException();
    }
    $path = $ledger.'/'.$contact.'.sock';
    if (strlen($path) >= 108 || @filetype($path) !== 'socket') {
        throw new RuntimeException();
    }
    $wire = json_encode(compact('contact', 'request_id', 'expires_at', 'text')+$extra,
        JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n";
    $client = @stream_socket_client('unix://'.$path, timeout: 3);
    if (!$client || !stream_set_timeout($client, 12) || fwrite($client, $wire) !== strlen($wire)) {
        throw new RuntimeException();
    }
    $id = trim((string) fgets($client, 64));
    if ($id === 'stop' || preg_match('/^wait [0-9]+$/D',$id)) {
        fwrite(STDERR,$id==='stop' ? "Publication not confirmed. Check the link before continuing.\n"
            : "Publication rate limited. ".$id." seconds before another attempt.\n");
        exit(3);
    }
    if (!Uuid::isValid($id)) {
        throw new RuntimeException();
    }
    echo "Accepted by SoHub: ".$id."\n";
} catch (Throwable) {
    fwrite(STDERR, "Unconfirmed. Check the link. Retry only the identical request before expiry.\n");
    exit(1);
}
