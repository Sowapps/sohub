<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Link\{ChannelPrompt, LocalDelivery, LocalPublisher, PublisherSession, SessionPublisher, Submission, SubmissionRequest};
use Symfony\Component\Uid\Uuid;

require dirname(__DIR__).'/vendor/autoload.php';

function checkChannel(bool $pass, string $step): void
{
    if (!$pass) throw new RuntimeException($step);
}

$folder = sys_get_temp_dir().'/channel-'.bin2hex(random_bytes(6));
if (!mkdir($folder, 0700)) throw new RuntimeException();
$contact = (string) Uuid::v7();
$instance = (string) Uuid::v7();
$permit = false;
$expected = null;
$input = new ChannelPrompt($folder, $contact, $instance, static function (?int $guideAt) use (&$permit) {
    return $permit || $guideAt !== null;
}, static function (int $pid, bool $sameInterpreter) use (&$expected) {
    // The local PHP listener simulates an accepted transport losing its acknowledgement.
    return $pid === $expected && ($sameInterpreter || $expected === getmypid());
});
$delivery = new LocalDelivery($folder, $contact, $instance, $input);
$message = Closure::bind(static fn (bool $long = false, array $documents = []) => new SubmissionRequest((string) Uuid::v7(), 1, (string) Uuid::v7(),
    (string) Uuid::v7(), $contact, $instance, 'web', $long ? str_repeat('a',16384) : "Channel test\nNo approval", time()+29,
    parent: $long ? (string)Uuid::v7() : null, excerpt: $long ? 'quote' : null, documents: $documents), null, SubmissionRequest::class);

try {
    $out = new class implements SessionPublisher, \Sowapps\SoHub\Link\TreePublisher {
        public string $receipt = 'unconfirmed';
        public array $published = [];
        public function publishTree(string $id,string $expires,string $text,stdClass $tree,?string $reply): string
        {
            $this->published[] = compact('text','tree','reply');
            return $this->receipt;
        }
        public function resolve(stdClass $args): stdClass { throw new RuntimeException(); }
        public function peers(stdClass $args, bool $write): stdClass { throw new RuntimeException(); }
        public function publish(string $id, string $expires, string $text, ?array $form=null, ?string $reply=null,
            ?bool $caption=null, array $images=[], ?\stdClass $actions=null, ?\stdClass $operation=null): string
        {
            $this->published[] = $operation ? compact('text','reply','operation') : compact('text','reply','caption','images');
            return $this->receipt;
        }
    };
    $owner = new class($contact) implements PublisherSession {
        public function __construct(public readonly string $contact) {}
        public function observe(): bool { return true; }
    };
    $publisher = new LocalPublisher($folder, $owner, $out);
    $parent = (string) Uuid::v7();
    $other = (string) Uuid::v7();
    $image = (string) Uuid::v7();
    $report = ['text'=>'**Report**','reply'=>$parent,'caption'=>true,'images'=>[$image]];
    $publish = static function (LocalPublisher $publisher, array $body) use ($folder,$contact): string {
        $socket = stream_socket_client('unix://'.$folder.'/'.$contact.'.sock');
        stream_set_timeout($socket,1);
        fwrite($socket,json_encode($body + ['contact'=>$contact,'request_id'=>(string)Uuid::v4(),
            'expires_at'=>gmdate('Y-m-d\TH:i:s\Z',time()+60)],JSON_THROW_ON_ERROR)."\n");
        $publisher->tick();
        $response = trim((string) fgets($socket));
        fclose($socket);
        return $response;
    };
    $automatic = [];
    $forward = static function (array $intent) use (&$automatic) { $automatic[] = $intent['input']['in_reply_to']; };
    $plan = ['form'=>[['id'=>'decision','plan'=>['key'=>'T']]]];
    checkChannel($publish($publisher,$report+$plan)==='stop', 'Unconfirmed plan');
    $publisher->automatic($forward)(['input'=>['in_reply_to'=>$parent]]);
    checkChannel($automatic===[$parent], 'No suppression without a confirmed receipt');
    $out->receipt = (string) Uuid::v7();
    checkChannel($publish($publisher,$report+$plan)===$out->receipt && $out->published===[$report,$report], 'Linked report');
    $bare = (string) Uuid::v7();
    checkChannel($publish($publisher,['text'=>'Fallback','reply'=>$bare,'caption'=>false]+$plan)===$out->receipt,
        'Linked plan with generated text');
    checkChannel($publish($publisher,['text'=>'Update','reply'=>$other])===$out->receipt, 'Ordinary reply');
    checkChannel($publish($publisher,['text'=>'Independent proposal']+$plan)===$out->receipt, 'Independent plan');
    $snapshot = ['text'=>'Four checks passed', 'reply'=>$other,
        'operation'=>(object)['state'=>'running','label'=>'Reviewing','percent'=>40,
            'lot'=>(object)['id'=>(string) Uuid::v4(),'name'=>'Publication']]];
    checkChannel($publish($publisher, $snapshot) === $out->receipt && end($out->published) == $snapshot,
        'Missing progress report or incorrect parent');
    $tree = ['text'=>'Outline','reply'=>$other,'tree'=>(object)['title'=>'Plan','items'=>[(object)['name'=>'Topic','level'=>1]]]];
    checkChannel($publish($publisher,$tree)===$out->receipt && end($out->published)==$tree,'Linked tree');
    $count = count($out->published);
    foreach ([$tree+$plan,$tree+$snapshot,['reply'=>'']+$tree,['tree'=>null]+$tree] as $invalid) {
        checkChannel($publish($publisher,$invalid)==='' && count($out->published)===$count,'Ambiguous tree');
    }
    foreach ([$snapshot+$plan, $snapshot+['actions'=>(object)[]], ['operation'=>null]+$snapshot,
        $snapshot+['images'=>[$image]], $snapshot+['caption'=>true],
        ['reply'=>null]+$snapshot, ['reply'=>'']+$snapshot] as $invalid) {
        checkChannel($publish($publisher,$invalid) === '' && count($out->published) === $count,
            'Invalid operation reached the publisher');
    }
    unset($publisher);
    $publisher = new LocalPublisher($folder,$owner,$out);
    foreach ([$parent,$bare,$parent,$other] as $source) $publisher->automatic($forward)(['input'=>['in_reply_to'=>$source]]);
    checkChannel($automatic===[$parent,$other], 'Only the confirmed parent is suppressed across a restart');
    echo "Linked publication, lost receipt, restart and independent final reply passed.\n";
    checkChannel(!$delivery->supports($contact, $instance), 'No receiver');
    foreach (['client'=>'claude','pin'=>'proof','caller'=>(string)getmypid()] as $path=>$value) {
        file_put_contents("$folder/$path", $value);
    }
    $process = proc_open(['python3','-IB',__DIR__.'/test_channel.py','--server',$folder],
        [['pipe','r'],['pipe','w'],STDERR],$pipes);
    if (!is_resource($process)) throw new RuntimeException();
    $expected = proc_get_status($process)['pid'];
    stream_set_timeout($pipes[1], 4);
    fwrite($pipes[0], '{"jsonrpc":"2.0","id":1,"method":"initialize","params":{}}'."\n");
    $reply = json_decode(fgets($pipes[1]),true,32,JSON_THROW_ON_ERROR);
    checkChannel(isset($reply['result']['capabilities']['experimental']['claude/channel']), 'Missing channel');
    fwrite($pipes[0], '{"jsonrpc":"2.0","method":"notifications/initialized"}'."\n");
    $path = "$folder/$contact.chan";
    for ($i=0; $i<100 && !file_exists($path); $i++) usleep(30000);
    checkChannel(!$delivery->supports($contact, $instance), 'Do not dispatch to a blocked session');
    $permit = true;
    checkChannel($delivery->supports($contact, $instance), 'Missing active channel');
    checkChannel(!$delivery->supports($contact, (string) Uuid::v7()), 'Replaced agent');
    $request = $message();
    $permit = false;
    checkChannel($delivery->submit($request) === Submission::Deferred, 'Eligibility changed');
    $permit = true;
    $request = $message();
    foreach ([1,2] as $_) checkChannel($delivery->submit($request) === Submission::Transmitted, 'Channel handoff');
    $event = json_decode(fgets($pipes[1]),true,32,JSON_THROW_ON_ERROR);
    checkChannel($event['method']==='notifications/claude/channel' && $event['params']['content']===$request->text
        && $event['params']['meta']===['type'=>'mobile','message'=>$request->message], 'Misdirected channel event');
    $long = $message(true);
    checkChannel($delivery->submit($long) === Submission::Transmitted, 'Long reply with optional quote');
    $event = json_decode(fgets($pipes[1]),true,32,JSON_THROW_ON_ERROR);
    checkChannel($event['params']['content'] === $long->text, 'Preserve the complete body without a long quote');
    $item = (object) ['id'=>(string) Uuid::v7(), 'name'=>'private.js', 'size'=>123];
    $document = $message(documents: [$item]);
    checkChannel($delivery->submit($document) === Submission::Transmitted, 'Document delivery');
    $event = json_decode(fgets($pipes[1]),true,32,JSON_THROW_ON_ERROR);
    checkChannel($event['params'] === ['content'=>$document->text,
        'meta'=>['type'=>'mobile','message'=>$document->message,'documents'=>$item->id]], 'Only document IDs reach the native channel');
    $notice = SubmissionRequest::peerNotice($contact, $instance, (string)Uuid::v7(), (string)Uuid::v7(), (string)Uuid::v7());
    $steerable = new ChannelPrompt($folder, $contact, $instance, static fn () => true,
        static fn () => true, true);
    checkChannel($steerable->submitIfIdle($notice) === Submission::Deferred,
        'A channel that can steer a running turn cannot also start private turns');
    $permit = false;
    checkChannel($input->submitIfIdle($notice) === Submission::Deferred, 'Peer notice requires an idle client');
    $permit = true;
    foreach ([1,2] as $_) checkChannel($delivery->submit($notice) === Submission::Transmitted, 'Peer handoff');
    $event = json_decode(fgets($pipes[1]),true,32,JSON_THROW_ON_ERROR);
    checkChannel($event['method'] === 'notifications/claude/channel' && $event['params']['content'] === $notice->text
        && $event['params']['meta'] === ['type'=>'peer', 'author'=>$notice->peer, 'dialogue_id'=>$notice->dialogue,
            'message'=>$notice->message], 'Peer notice must match the fixed local template and identifiers');
    fclose($pipes[0]);
    checkChannel(stream_get_contents($pipes[1]) === '', 'Repeated input');
    fclose($pipes[1]);
    checkChannel(proc_close($process) === 0, 'Bridge failed');
    unset($publisher);
    $lost = stream_socket_server('unix://'.$path);
    chmod($path, 0600);
    checkChannel($delivery->submit($message()) === Submission::Deferred, 'Unknown listener refused');
    $foreign = stream_socket_accept($lost, 1);
    checkChannel(fread($foreign, 1) === '', 'No input may reach another listener');
    fclose($foreign);
    $expected = getmypid();
    $request = $message();
    checkChannel($delivery->submit($request) === Submission::Unknown, 'Lost acknowledgement');
    $peer = stream_socket_accept($lost, 1);
    checkChannel((bool)fgets($peer), 'First handoff');
    fclose($peer);
    checkChannel($delivery->submit($request) === Submission::Unknown && !@stream_socket_accept($lost, 0),
        'An unknown handoff cannot be replayed');
    fclose($lost);
    echo "Channel delivery, eligibility, sender, instance, duplicate and lost evidence passed.\n";
} finally {
    if (isset($process) && is_resource($process)) {
        if (is_resource($pipes[0])) fclose($pipes[0]);
        proc_close($process);
    }
    unset($publisher);
    foreach (glob($folder.'/*') as $path) unlink($path);
    rmdir($folder);
}
