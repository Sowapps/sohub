<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Protocol\Contract;
use Symfony\Component\Uid\Uuid;

require dirname(__DIR__).'/vendor/autoload.php';

$shape = match ($argc) {
    5 => true,
    6 => in_array($argv[5],['--question','--actions','--operation','--tree'],true),
    7 => $argv[5] === '--reply' && Uuid::isValid($argv[6]),
    default => false,
};
if (PHP_SAPI !== 'cli' || !$shape || stream_isatty(STDIN)) {
    fwrite(STDERR, "Usage: php scripts/publish.php LEDGER CONTACT REQUEST_ID EXPIRES_AT [--question | --actions | --operation | --tree | --reply MESSAGE] < input\n");
    exit(2);
}
try {
    [, $ledger, $contact, $request_id, $expires_at] = $argv;
    $shortLived = in_array($argv[5] ?? '', ['--operation','--tree'], true);
    $text = stream_get_contents(STDIN, $shortLived ? 65535 : 16385);
    if (strlen($text) >= 65535) throw new RuntimeException();
    $extra = [];
    if ($argc===6 && ($shortLived || $argv[5] === '--actions')) {
        $field = substr($argv[5], 2);
        $post = \Sowapps\SoHub\Protocol\Json::object($text);
        if (!isset($post->text,$post->$field) || !$post->$field instanceof stdClass
            || array_diff(array_keys((array)$post),['text',$field,'reply'])
            || (property_exists($post,'reply') && !Uuid::isValid($post->reply))) throw new RuntimeException();
        $text = $post->text;
        $extra = (array)$post;
        unset($extra['text']);
    } elseif ($argc===6) {
        $question = \Sowapps\SoHub\Protocol\Json::object($text);
        if (!isset($question->text,$question->form) || !is_array($question->form)
            || array_diff(array_keys((array)$question), ['text','form','caption','reply','images'])
            || (count((array)$question)!==2 && !is_bool($question->caption ?? null))) {
            throw new RuntimeException();
        }
        $text = $question->text;
        $extra = (array)$question;
        unset($extra['text']);
    }
    if ($argc===7) $extra['reply']=$argv[6];
    Contract::text($text);
    if (!Uuid::isValid($contact) || !Uuid::isValid($request_id)
        || !is_dir($ledger) || (fileperms($ledger) & 077) !== 0
        || !preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/D', $expires_at)
        || strtotime($expires_at) <= time() || strtotime($expires_at) > time()+($shortLived ? 300 : 86400)) {
        throw new RuntimeException();
    }
    $path = $ledger.'/'.$contact.'.sock';
    if (strlen($path) >= 108 || @filetype($path) !== 'socket') {
        throw new RuntimeException();
    }
    $wire = json_encode(compact('contact', 'request_id', 'expires_at', 'text')+$extra,
        JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n";
    if (strlen($wire) >= 65536) throw new RuntimeException();
    // A rate limit is an explicit pre-admission refusal. Wait outside the
    // driver so that it can keep polling and delivering correlated replies.
    $socket = lstat($path);
    for ($attempt=0; ; ++$attempt) {
        $client = @stream_socket_client('unix://'.$path, timeout: 3);
        if (!$client || !stream_set_timeout($client, 12) || fwrite($client, $wire) !== strlen($wire)) {
            throw new RuntimeException();
        }
        $id = trim((string) fgets($client, 64));
        fclose($client);
        if ($id === 'stop') {
            fwrite(STDERR,"Publication not confirmed. Check the link before continuing.\n");
            exit(3);
        }
        if (!preg_match('/^wait ([1-9][0-9]?)$/D',$id,$match)) break;
        $seconds = (int)$match[1];
        if ($seconds>60 || $attempt || time()+$seconds>=strtotime($expires_at)) {
            fwrite(STDERR,"Publication rate limited. Wait ".$seconds." seconds before another attempt.\n");
            exit(3);
        }
        // The development launcher rechecks the native caller and pairing too.
        if (getenv('SOHUB_MANAGED_POST')==='1') exit(10+$seconds);
        if (sleep($seconds)!==0) exit(3);
        clearstatcache(true);
        $current = @lstat($path);
        if (!$socket || !$current || @filetype($path)!=='socket' || $current['dev']!==$socket['dev']
            || $current['ino']!==$socket['ino'] || $current['ctime']!==$socket['ctime']
            || (fileperms($ledger) & 077)!==0 || time()>=strtotime($expires_at)) {
            fwrite(STDERR,"Publication stopped. Check the pairing and deadline.\n");
            exit(3);
        }
    }
    if (!Uuid::isValid($id)) {
        throw new RuntimeException();
    }
    echo "Accepted by SoHub: ".$id."\n";
} catch (Throwable) {
    fwrite(STDERR, "Unconfirmed. Check the link. Retry only the identical request before expiry.\n");
    exit(1);
}
