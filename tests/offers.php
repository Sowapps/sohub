<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Infrastructure\Database;
use Sowapps\SoHub\Infrastructure\LocalEnrollment;
use Sowapps\SoHub\Protocol\Fault;
use Symfony\Component\Uid\Uuid;

// Included from tests/access.php (--offers) after replies.php: uses $f and $db of that fixture.
// Real `php scripts/offer.php` children wait in an isolated temporary SOHUB_ENROLLMENT_DIR.
// Private by design: no credential is printed, logged or compared with a fixed value.
(function () use ($f, $db): void {
    $root = dirname(__DIR__);
    $base = sys_get_temp_dir().'/sohub-offers-'.bin2hex(random_bytes(6));
    if (!mkdir($base, 0700) || !chmod($base, 0700) || !($dir = realpath($base))) {
        throw new RuntimeException('Cannot prepare an isolated enrollment directory.');
    }
    $previous = getenv('SOHUB_ENROLLMENT_DIR');
    putenv('SOHUB_ENROLLMENT_DIR='.$dir);
    $children = [];

    $until = time() + 3600;
    $start = function (string $name) use (&$children, $f, $root, $until, $dir): int {
        $proc = proc_open([PHP_BINARY, 'scripts/offer.php', $f->id('person'), $f->id('home'), $name,
            gmdate('c', $until)], [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes, $root,
            ['SOHUB_ENROLLMENT_DIR' => $dir] + getenv());
        $f->check(is_resource($proc), "Child $name started");
        $children[] = compact('proc','pipes') + ['exit'=>null, 'out'=>''];
        return array_key_last($children);
    };
    $running = function (int $i) use (&$children): bool {
        $child = &$children[$i];
        if ($child['exit'] !== null) {
            return false;
        }
        $state = proc_get_status($child['proc']);
        if ($state['running']) {
            return true;
        }
        $child['exit'] = $state['exitcode'];
        $child['out'] = (string) stream_get_contents($child['pipes'][1]);
        return false;
    };
    $until_true = function (callable $condition, string $what) use ($f): void {
        for ($end = microtime(true) + 15; microtime(true) < $end; usleep(50000)) {
            if ($condition()) {
                $f->check(true, $what);
                return;
            }
        }
        $f->check(false, "Timeout: $what");
    };
    $denied = function (callable $action): bool {
        try {
            $action();
        } catch (Fault) {
            return true;
        }
        return false;
    };
    $stop = function (int $i) use (&$children): void {
        $child = &$children[$i];
        if ($child['exit'] === null && is_resource($child['proc'])) {
            proc_terminate($child['proc'], 9);
        }
        foreach ($child['pipes'] as $pipe) {
            is_resource($pipe) && fclose($pipe);
        }
        is_resource($child['proc']) && proc_close($child['proc']);
        $child['exit'] ??= -1;
    };

    try {
        $viewer = $f->registry->view($f->id('phone'));
        $f->check($viewer->administrator && $viewer->source !== null, 'Fixture viewer is an administrator with a source');
        $enroll = fn ($source, $org, $prior = null) =>
            (new \Sowapps\SoHub\Application\LocalPairing($f->registry,$source))->enroll(
                $viewer->id,$viewer->actor,$org,'Managed terminal',$until,$prior);
        $f->check($denied(fn () => $enroll((string) Uuid::v4(), $viewer->organization)), 'Other source denied');
        $f->check($denied(fn () => $enroll($viewer->source, (string) Uuid::v4())), 'Other organization denied');
        $f->check($denied(fn () => $enroll($viewer->source, $viewer->organization, ['source_id'=>'other'])), 'Foreign renewal denied');
        $f->check((bool) $enroll($viewer->source, $viewer->organization), 'Preauthorized local owner can register');

        $names = fn (array $list): array => array_map(fn ($info) => $info['name'], $list);
        $byName = function (array $list, string $name): ?array {
            foreach ($list as $info) {
                if ($info['name'] === $name) {
                    return $info;
                }
            }
            return null;
        };

        // Continuing a thread is a suggestion for its original phone. Another device sees a plain offer.
        $prefix = (new ReflectionMethod(LocalEnrollment::class, 'path'))->invoke(null, $viewer->actor, $viewer->organization);
        $pending = new ReflectionMethod(LocalEnrollment::class, 'pending');
        foreach ([[true, false], [false, null]] as [$optional, $expected]) {
            $offerId = (string) Uuid::v4();
            $offerFile = $prefix.'.'.$offerId;
            $prior = ['contact' => (string) Uuid::v4(), 'device_id' => (string) Uuid::v4(), 'source_id' => (string) Uuid::v4()]
                + ($optional ? ['optional' => true] : []);
            $held = fopen($offerFile, 'x');
            flock($held, LOCK_EX);
            fwrite($held, json_encode(['id' => $offerId, 'name' => 'Desk', 'until' => time() + 600, 'prior' => $prior]));
            fflush($held);
            $seen = $pending->invoke(null, $viewer, $offerFile);
            $f->check($expected === null ? $seen === null : $seen !== null && !isset($seen['prior']), 'Another device sees a suggestion as a new session only');
            fclose($held);
            unlink($offerFile);
        }

        // Two names for the same actor and organization wait at the same time.
        $f->check(LocalEnrollment::offers($viewer) === [], 'No offer before any child');
        $alpha = $start('Alpha host');
        $until_true(fn () => count(LocalEnrollment::offers($viewer)) === 1, 'First offer visible');
        $beta = $start('Beta host');
        $until_true(fn () => count(LocalEnrollment::offers($viewer)) === 2, 'Both offers visible together');
        $offers = LocalEnrollment::offers($viewer);
        $f->check(array_is_list($offers) && count($offers) === 2, 'Offers are a list of two');
        foreach ($offers as $info) {
            $keys = array_keys($info);
            sort($keys);
            $f->check($keys === ['id', 'name', 'prior', 'until'], 'Offer carries id, name, until and prior only');
            $f->check(Uuid::isValid($info['id']) && $info['until'] === $until && $info['prior'] === null,
                'Offer has a valid id, requested expiry and no prior');
        }
        $f->check($names($offers) !== [] && array_diff($names($offers), ['Alpha host', 'Beta host']) === []
            && count(array_unique($names($offers))) === 2, 'Both requested names are listed once');
        $a = $byName($offers, 'Alpha host');
        $b = $byName($offers, 'Beta host');
        $f->check($a && $b && $a['id'] !== $b['id'], 'Each offer has its own id');

        // Another viewer sees and approves nothing, even with a valid id.
        foreach (['other' => 'Same organization, not an administrator', 'outsider' => 'Another organization'] as $name => $why) {
            $stranger = $f->registry->view($f->id($name));
            $f->check(!LocalEnrollment::offers($stranger), "$why sees no offer");
            $f->check($denied(fn () => LocalEnrollment::approve($f->registry, $stranger, $a['id'])), "$why cannot approve");
        }
        $f->check($running($alpha) && $running($beta) && count(LocalEnrollment::offers($viewer)) === 2,
            'Refused viewers consume nothing');

        // Stale or unknown id: refused, and neither offer is touched.
        $f->check($denied(fn () => LocalEnrollment::approve($f->registry, $viewer, (string) Uuid::v4())), 'Unknown id refused');
        $f->check($denied(fn () => LocalEnrollment::approve($f->registry, $viewer, 'not-an-id')), 'Malformed id refused');
        $f->check($running($alpha) && $running($beta) && count(LocalEnrollment::offers($viewer)) === 2,
            'Stale id consumes nothing');

        // Approving one offer delivers one credential to that child only.
        $f->check($denied(fn () => LocalEnrollment::approve($f->registry, $viewer, $a['id'], 'everything')) && $running($alpha),
            'An unknown sharing choice consumes nothing');
        LocalEnrollment::approve($f->registry, $viewer, $a['id'], 'default');
        $f->check($db->query('SELECT mode, detail FROM sharing_choice')->fetchAll(PDO::FETCH_NUM) === [['continuous', 'progress']],
            'Approval records the announced sharing for this host only');
        $until_true(fn () => !$running($alpha), 'Approved child finishes');
        $f->check($children[$alpha]['exit'] === 0
            && preg_match('/^sh_[a-f0-9]{64}\n$/D', $children[$alpha]['out']) === 1, 'Approved child receives one credential');
        $state = new Database($db);
        $contact = null;
        $f->check(LocalEnrollment::connection($state, $f->id('phone'), $a['id'], $contact) === 'approved',
            'Approval recorded for the approved offer');
        $f->check(LocalEnrollment::connection($state, $f->id('phone'), $b['id']) === null,
            'No approval recorded for the second offer');
        $f->check($running($beta), 'Second child still waiting');
        $f->check($names(LocalEnrollment::offers($viewer)) === ['Beta host']
            && LocalEnrollment::offers($viewer)[0]['id'] === $b['id'], 'Second offer is untouched and alone');

        // Retry of the consumed offer is refused and leaves the second one alone.
        $f->check($denied(fn () => LocalEnrollment::approve($f->registry, $viewer, $a['id'])), 'Retry refused');
        $f->check($running($beta) && $names(LocalEnrollment::offers($viewer)) === ['Beta host'], 'Retry consumes nothing');

        // Closed child: its stdin ends, it exits with failure and no credential, and the offer disappears.
        fclose($children[$beta]['pipes'][0]);
        $until_true(fn () => !$running($beta), 'Closed child exits');
        $f->check($children[$beta]['exit'] === 1 && $children[$beta]['out'] === '', 'Closed child has no credential');
        $until_true(fn () => LocalEnrollment::offers($viewer) === [], 'Closed child offer disappears');
        $f->check($denied(fn () => LocalEnrollment::approve($f->registry, $viewer, $b['id'])), 'Closed offer refused');
        $f->check(LocalEnrollment::connection($state, $f->id('phone'), $b['id']) === null, 'Closed offer never approved');

        // Lost child: killed without cleanup, so its record and socket stay behind.
        $gamma = $start('Gamma host');
        $until_true(fn () => count(LocalEnrollment::offers($viewer)) === 1, 'Third offer visible');
        $c = LocalEnrollment::offers($viewer)[0];
        proc_terminate($children[$gamma]['proc'], 9);
        $until_true(fn () => !$running($gamma), 'Lost child is gone');
        $f->check(LocalEnrollment::offers($viewer) === [], 'Lost child offer is not listed');
        $f->check($denied(fn () => LocalEnrollment::approve($f->registry, $viewer, $c['id'])), 'Lost offer refused');
        $f->check(LocalEnrollment::connection($state, $f->id('phone'), $c['id']) === null, 'Lost offer never approved');

        // Leftovers of a lost child do not block a fresh offer for the same actor and organization.
        $delta = $start('Delta host');
        $until_true(fn () => count(LocalEnrollment::offers($viewer)) === 1, 'Fresh offer after a lost child');
        $d = LocalEnrollment::offers($viewer)[0];
        $f->check($d['name'] === 'Delta host' && $d['id'] !== $c['id'], 'Fresh offer has a new id');
        LocalEnrollment::approve($f->registry, $viewer, $d['id']);
        $until_true(fn () => !$running($delta), 'Fresh child finishes');
        $f->check($children[$delta]['exit'] === 0
            && preg_match('/^sh_[a-f0-9]{64}\n$/D', $children[$delta]['out']) === 1, 'Fresh child receives one credential');
        $f->check($children[$delta]['out'] !== $children[$alpha]['out'], 'Credentials are distinct');
    } finally {
        foreach (array_keys($children) as $i) {
            $stop($i);
        }
        $previous === false ? putenv('SOHUB_ENROLLMENT_DIR') : putenv('SOHUB_ENROLLMENT_DIR='.$previous);
        foreach (glob($dir.'/*') ?: [] as $leftover) {
            @unlink($leftover);
        }
        @rmdir($dir);
    }
})();
