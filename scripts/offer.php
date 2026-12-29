<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Infrastructure\{Database, LocalEnrollment, SessionWindow};
use Sowapps\SoHub\Application\LocalPairing;
use Sowapps\SoHub\Infrastructure\{Services, FilesystemImages, LocalAuditKeys};

require dirname(__DIR__).'/vendor/autoload.php';

if (PHP_SAPI !== 'cli' || (!in_array($argc,[5,7,8],true) || ($argc === 8 && !in_array($argv[7], ['--check','--closed'], true))) || stream_isatty(STDOUT)) {
    fwrite(STDERR, "Usage: php scripts/offer.php ACTOR ORGANIZATION NAME UNTIL [CONTACT INSTANCE | --thread KEY] | php scripts/link.php ...\n");
    exit(2);
}
try {
    umask(0077);
    $prior = null;
    if ($argc >= 7) {
        $pdo = new PDO(getenv('SOHUB_DSN'), getenv('PGUSER') ?: null, getenv('PGPASSWORD') ?: null);
        $db = new Database($pdo);
        $pair = [$argv[5], $argv[6]];
        $continuation = $argv[5] === '--continue-thread';
        if ($continuation || $argv[5] === '--thread') {
            if ($argc !== 7 || !preg_match('/^[0-9a-f]{64}$/D', $argv[6])) {
                throw new InvalidArgumentException('Invalid thread.');
            }
            // A relay killed a moment ago still looks alive. Wait for its silence, never cut a reporting one.
            // The holder guard may only continue an already closed binding.
            // It is never responsible for retiring or replacing an open one.
            if (!$continuation) {
                for ($i = 0; $i < 15 && SessionWindow::abandoned($db, $argv[1], $argv[2], $argv[3], $argv[6]); $i++) sleep(5);
            }
            // Same conversation after a close: propose to continue it, on the same host device.
            $pair = SessionWindow::previous($db, $argv[1], $argv[2], $argv[3], $argv[6]);
        }
        $prior = $pair ? SessionWindow::renewal($db, $argv[1], $argv[2], $argv[3], ...$pair, checkOnly: $argc === 8 && $argv[7] === '--check') : null;
        if ($prior && $argv[5] === '--thread') $prior['optional'] = true;
        if ($argc === 8) {
            echo "Eligible pairing.\n";
            exit(0);
        }
        // Only a locally provisioned installation may initiate this. A remote
        // request, a phone wake-up and a bare offer cannot nominate the owner.
        $source = getenv('SOHUB_LOCAL_PAIRING_SOURCE');
        // A managed holder returning without a volatile checkpoint cannot
        // initiate a first pairing or leave a pending offer on the phone.
        if ($continuation && (!$prior || !$source)) throw new RuntimeException('Prior authorization required');
        if ($source && ($continuation || $argv[5] === '--thread')) {
            $contexts = $db->run(<<<'SQL'
                SELECT id FROM access_context
                WHERE actor_id=? AND organization_id=? AND source_id=? AND channel IN ('web','phone')
                  AND revoked_at IS NULL AND expires_at>statement_timestamp()
                  AND represented_id IS NULL AND delegation_id IS NULL
                ORDER BY expires_at DESC LIMIT 2
                SQL, [$argv[1], $argv[2], $source])->fetchAll(PDO::FETCH_COLUMN);
            if (count($contexts) !== 1 || $db->run(<<<'SQL'
                SELECT 1 FROM session_thread t JOIN contact_point p ON p.id=t.contact_id
                WHERE t.thread_key=? AND p.organization_id=? AND p.ended_at IS NULL
                SQL, [$argv[6], $argv[2]])->fetchColumn()) throw new RuntimeException('Ambiguous binding');
            if (!$prior && $db->run('SELECT 1 FROM session_thread WHERE thread_key=?', [$argv[6]])->fetchColumn()) {
                throw new RuntimeException('Prior authorization required');
            }
            $policy = new LocalPairing(Services::registry($pdo,new LocalAuditKeys(),new FilesystemImages()),$source);
            $secret = $policy->enroll($contexts[0],$argv[1],$argv[2],$argv[3],(int) strtotime($argv[4]),$prior);
            fwrite(STDOUT, $secret."\n");
            exit(0);
        }
        unset($db);
    }
    $secret = LocalEnrollment::wait($argv[1], $argv[2], $argv[3], (int) strtotime($argv[4]), $prior);
    fwrite(STDOUT, $secret."\n");
} catch (Throwable) {
    fwrite(STDERR, "No host credential received. Check expiry and device approval.\n");
    exit(1);
}
