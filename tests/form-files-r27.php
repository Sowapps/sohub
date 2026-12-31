<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Link\{LocalPublisher, VerifiedPublisherSession, SessionReply};

require dirname(__DIR__).'/vendor/autoload.php';

// Companion of form-files-r27.py. All identities and the HTTPS listener are synthetic.
if ($argc !== 4 || !ctype_digit($argv[3]) || (int)$argv[3] > 65535) throw new InvalidArgumentException();
$session = new class($argv[2]) implements VerifiedPublisherSession {
    public function __construct(public readonly string $contact) {}
    public function observe(): bool { return true; }
    public function verifyContact(): void {}
};
$relay = new LocalPublisher($argv[1], $session, new SessionReply('https://localhost:1', 'fake',
    apiOrigin: 'https://127.0.0.1:'.$argv[3]));
echo "ready\n";
stream_set_blocking(STDIN, false);
$until = time()+25;
while (!feof(STDIN) && time() < $until) {
    $cmd = fgets(STDIN);
    if ($cmd === "stop\n") break;
    if ($cmd === "expire\n") {
        $downloads = new ReflectionProperty($relay, 'downloads');
        $items = $downloads->getValue($relay);
        foreach (array_keys($items) as $i) $items[$i]['until'] = 0;
        $downloads->setValue($relay, $items);
        $relay->tick();
        echo "expired\n";
    }
    $relay->tick();
    usleep(1000);
}
