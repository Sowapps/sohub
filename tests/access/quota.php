<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

// Runs after activity.php with its browser request helper and two signed-in people.
use Sowapps\SoHub\Infrastructure\{Database, Quota};
use Symfony\Component\HttpFoundation\Request;

$quotaDb = new Database($db);
$quota = new Quota($quotaDb);
$person = $quotaDb->run('SELECT actor_id FROM access_context WHERE id = ?', [$ctx])->fetchColumn();
$renews = time() + 90000;
$read = static fn (float|int $used, int $ago = 0, ?int $until = null, string $provider = 'claude', ?int $resets = null) => (object) [
    'provider' => $provider, 'account' => 'forge', 'observed' => time() - $ago, 'resets' => $resets,
    'windows' => [(object) ['minutes' => 10080, 'used' => $used, 'renews' => $until ?? $renews]]];
$shown = static fn (string $provider = 'claude') => array_values(array_filter($quota->view($person), static fn ($row) => $row['provider'] === $provider))[0] ?? null;

$f->check($quota->view($person) === [], 'No reading is an empty view, not zero');
$f->check($quota->record($person, $read(70, 60)) === [], 'Comfortable capacity raises no alert');
$f->check($shown()['known'] && $shown()['remaining'] === 30.0 && $shown()['resets'] === null, 'Remaining capacity and unknown resets');
$f->check(count($quota->record($person, $read(81, 50))) === 1, 'Below 20% raises one alert');
$f->check($quota->record($person, $read(82, 40)) === [] && $quota->record($person, $read(82, 39, $renews + 20)) === [],
    'Another reading of the same period stays silent, even if the provider moves its clock');
$f->check(count($quota->record($person, $read(96, 30))) === 1 && $shown()['threshold'] === 5, 'Crossing 10% and 5% together announces the lowest');
$f->check($quota->record($person, $read(10, 35)) === [] && $shown()['remaining'] === 4.0, 'An older reading never replaces a newer one');
$f->check(count($quota->record($person, $read(100, 20, null, 'codex', 0))) === 1 && $shown('codex')['resets'] === 0
    && $shown()['remaining'] === 4.0, 'Providers stay separate and a real zero remains zero');
$f->check(count($quota->record($person, $read(85, 10, $renews + 604800))) === 1, 'A renewed period can alert again');
$quotaDb->run("UPDATE quota_reading SET observed_at = observed_at - interval '1 hour' WHERE provider = 'claude'");
$f->check(!$shown()['known'] && $shown('codex')['known'], 'An old value is unknown');
$quotaDb->run("UPDATE quota_reading SET renews_at = clock_timestamp() - interval '1 minute' WHERE provider = 'codex'");
$f->check(!$shown('codex')['known'], 'A renewed window waits for a new reading');
foreach ([$read(101), $read(50, 0, null, 'other'), $read(50, 3600), (object) ['windows' => []] , (object) (['account' => "a\nb"] + (array) $read(5))] as $broken) {
    try {
        $quota->record($person, $broken);
    } catch (InvalidArgumentException) {
        continue;
    }
    throw new RuntimeException('Accepted an invalid reading');
}
$page = static fn (array $server) => $web->handle(Request::create($origin.'/app/quota', 'GET', server: $server));
$mine = $page(['HTTP_AUTHORIZATION' => 'Bearer test-web-phone', 'HTTP_X_SOHUB_VIEW' => $ctx]);
$f->check($mine->getStatusCode() === 200 && count(json_decode($mine->getContent(), true)['readings']) === 2
    && $mine->headers->get('Cache-Control') !== null, 'The person reads their own quotas');
$f->check($page(['HTTP_AUTHORIZATION' => 'Bearer test-web-phone', 'HTTP_X_SOHUB_VIEW' => $f->id('other')])->getStatusCode() === 403, 'Another view is refused');
$f->check($page([])->getStatusCode() === 401, 'An anonymous request is refused');
$stranger = $quotaDb->run('SELECT actor_id FROM access_context WHERE actor_id <> ? LIMIT 1', [$person])->fetchColumn();
$f->check($quota->view($stranger) === [], 'Nobody else sees these readings');
$quotaDb->run('DELETE FROM quota_reading');
$quotaDb->run('DELETE FROM quota_alert');
