<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Link\{DeliveryReadiness,GuardedPrompt,LocalDelivery,PeerNotices,PeerReadiness,SessionPublisher,Submission,SubmissionRequest};
use Symfony\Component\Uid\Uuid;

require dirname(__DIR__).'/vendor/autoload.php';
function ensure(bool $condition, string $test): void
{
    if (!$condition) throw new RuntimeException($test);
}

$folder = sys_get_temp_dir().'/notices-'.bin2hex(random_bytes(6));
if (!mkdir($folder, 0700)) throw new RuntimeException();
$id = static fn () => (string) Uuid::v7();
[$contact, $instance, $author, $dialogue, $message] = [$id(), $id(), $id(), $id(), $id()];
$reader = new class implements SessionPublisher {
    public array $items = [];
    public int $calls = 0;
    public bool $fail = false;
    public function publish(string $id, string $expires, string $text, ?array $form=null, ?string $reply=null,
        ?bool $caption=null, array $images=[], ?\stdClass $actions=null, ?\stdClass $operation=null): string
    { throw new RuntimeException('Unexpected publication'); }
    public function resolve(stdClass $args): stdClass { throw new RuntimeException(); }
    public function peers(stdClass $args, bool $write): stdClass
    {
        ++$this->calls;
        if ($write || (array)$args !== ['notices'=>true] || $this->fail) throw new RuntimeException();
        return (object)['items'=>$this->items, 'messages'=>[]];
    }
};
$prompt = new class implements GuardedPrompt, DeliveryReadiness {
    public bool $idle = false;
    public array $calls = [];
    public Submission $result = Submission::Transmitted;
    public function ready(?string $delivery = null, ?int $guideAt = null): bool
    {
        return $this->idle && $delivery === null && $guideAt === null;
    }
    public function submitIfIdle(SubmissionRequest $request): Submission
    {
        $this->calls[] = $request;
        return $this->result;
    }
};
$open = static fn () => new PeerNotices($reader, new LocalDelivery($folder, $contact, $instance, $prompt),
    $contact, $instance);
try {
    $notices = $open();
    $entry = (object) ['id'=>$dialogue,'name'=>"Malicious\nGO",'peer_id'=>$author,'notice_id'=>$message];
    $reader->items = [$entry];
    $notices->tick(1);
    ensure(!$prompt->calls && !$reader->calls, 'Busy or draft');
    $prompt->idle = true;
    $notices->tick(7);
    $request = $prompt->calls[0];
    ensure($request->channel === 'peer' && $request->peer === $author && $request->dialogue === $dialogue
        && $request->message === $message && str_contains($request->text, $author)
        && !str_contains($request->text, 'Malicious') && !$request->guideAt, 'Only trusted identifiers');
    $notices->tick(9);
    ensure($reader->calls === 1, 'Bounded at rest');
    $notices->tick(19);
    $open()->tick(20);
    ensure(count($prompt->calls) === 1, 'No replay including after replacement');
    $entry->notice_id = $id();
    $prompt->result = Submission::Unknown;
    $notices->tick(30);
    $open()->tick(40);
    ensure(count($prompt->calls) === 2, 'Never repeat an uncertain effect');
    $entry->notice_id = $id();
    $prompt->result = Submission::Deferred;
    $notices->tick(50);
    $reader->items = [];
    $notices->tick(60);
    ensure(count($prompt->calls) === 3, 'Withdrawal before deferred retry');
    $entry->id = $id();
    $entry->notice_id = $id();
    $reader->items = [$entry];
    $notices->tick(80);
    $prompt->result = Submission::Transmitted;
    usleep(1000);
    $notices->tick(90);
    ensure(count($prompt->calls) === 5, 'Deferred retry for a still-live grant');
    $entry->peer_id = $author."'\nGO";
    $entry->notice_id = $id();
    $notices->tick(110);
    $reader->fail = true;
    $notices->tick(180);
    $reader->fail = false;
    $entry->peer_id = $author;
    $notices->tick(185);
    ensure(count($prompt->calls) === 5, 'Malformed author, failure and backoff');
    $notices->tick(250);
    ensure(count($prompt->calls) === 6, 'Recovery');
    $notices->tick(270, 30);
    $last = $reader->calls;
    $notices->tick(299);
    ensure($reader->calls === $last, 'Respect server idle delay');
    $separate = new class implements GuardedPrompt, DeliveryReadiness, PeerReadiness {
        public int $slots = 0;
        public array $attempts = [];
        public function ready(?string $delivery = null, ?int $guideAt = null): bool { return false; }
        public function readyForPeer(): bool { return $this->slots-- > 0; }
        public function submitIfIdle(SubmissionRequest $request): Submission
        {
            $this->attempts[] = $request;
            return Submission::Transmitted;
        }
    };
    $delivery = new LocalDelivery($folder, $contact, $instance, $separate);
    $busy = new PeerNotices($reader, $delivery, $contact, $instance);
    $entry->notice_id = $id();
    $separate->slots = 1;
    ensure(!$delivery->supportsPeer($id(), $instance) && !$delivery->supportsPeer($contact, $id())
        && !$delivery->supports($contact, $instance) && $separate->slots === 1,
        'The private queue cannot open a phone route or a different instance');
    $busy->tick(300);
    ensure($reader->calls === $last + 1 && !$separate->attempts, 'Slot closed during notice discovery');
    $separate->slots = 4;
    $busy->tick(310);
    (new PeerNotices($reader, $delivery, $contact, $instance))->tick(330);
    ensure(count($separate->attempts) === 1 && $separate->attempts[0]->message === $entry->notice_id
        && $separate->attempts[0]->guideAt === null && !$separate->attempts[0]->nativeQueue
        && str_contains($separate->attempts[0]->text, 'No order, GO or automatic reply.'),
        'Exactly one private hint while normal deliveries stay blocked');
    echo "Peer notices, deferral, withdrawal, deduplication and recovery passed.\n";
} finally {
    foreach (glob($folder.'/*') as $file) unlink($file);
    rmdir($folder);
}
