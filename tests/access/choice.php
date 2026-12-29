<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

// Runs after sharing.php. The approval card decides how the next session of one host starts.
use Sowapps\SoHub\Infrastructure\Database;
use Sowapps\SoHub\Protocol\{Fault, Operation};

$choices = new Database($db);
$issued = $choices->run("SELECT context_id AS host, issuer_id AS viewer FROM managed_credential WHERE kind = 'host' AND fingerprint = ?",
    [hash('sha256', $otherHost['credential'])])->fetch(PDO::FETCH_ASSOC);
$refusedChoice = static function (callable $act): bool {
    try {
        $act();
    } catch (Fault $fault) {
        return $fault->status === 403;
    }
    return false;
};
$choose = static fn (string $viewer, string $choice, ?string $prior = null) => $f->registry->chooseSharing($viewer, $issued['host'], $choice, $prior);
$f->check($refusedChoice(fn () => $choose($f->id('other'), 'default')), 'Another person cannot choose for this host');
$choose($issued['viewer'], 'default');
$stored = static fn () => $choices->run('SELECT mode, detail, catch_up FROM sharing_choice WHERE context_id = ?', [$issued['host']])->fetch(PDO::FETCH_NUM);
$f->check($stored() === ['continuous', 'progress', 5], 'The announced default is continuous, with progress');
$started = $call(Operation::Register, ['sharing' => true, 'instance' => $f->id('choice.run')] + $registration, bearer: $otherHost['credential']);
$policyOf = static fn (string $contact) => $choices->run('SELECT mode, detail FROM session_sharing WHERE contact_id = ?', [$contact])->fetch(PDO::FETCH_NUM);
$f->check($policyOf($started['contact_point_id']) === ['continuous', 'progress'], 'The approved choice applies to the new session');

// The displayed name ends with the client. The stored name, used for maintenance, stays the same.
$choices->run('UPDATE contact_point SET name = ? WHERE id = ?', ['Orion desk', $started['contact_point_id']]);
$choices->run("INSERT INTO session_activity (contact_id, instance_id, request_id, state, client, observed_at)
    SELECT id, instance_id, gen_random_uuid(), 'idle', 'claude', clock_timestamp() FROM contact_point WHERE id = ?
    ON CONFLICT (contact_id) DO UPDATE SET client = 'claude'", [$started['contact_point_id']]);
$choices->run('INSERT INTO allowed_contact (context_id, organization_id, contact_id)
    SELECT id, organization_id, ? FROM access_context WHERE id = ? ON CONFLICT DO NOTHING',
    [$started['contact_point_id'], $issued['viewer']]);
$listed = static fn (bool $web) => array_column($f->registry->call($issued['viewer'], Operation::Contacts,
    (object) ['sessions' => 'retained', 'limit' => 100], $web)->result['items'], 'name', 'id')[$started['contact_point_id']] ?? null;
$f->check($listed(true) === 'Orion desk Claude' && $listed(false) === 'Orion desk', 'The browser shows the client suffix only');
$choices->run('UPDATE contact_point SET name = ? WHERE id = ?', ['Orion Claude', $started['contact_point_id']]);
$f->check($listed(true) === 'Orion Claude', 'An existing suffix is not repeated');

$f->check($stored() === false, 'The choice serves one registration only');
$choices->run("UPDATE session_sharing SET mode = 'demand', detail = 'final', catch_up = 2 WHERE contact_id = ?", [$started['contact_point_id']]);
$choices->run('INSERT INTO allowed_contact (context_id, organization_id, contact_id)
    SELECT id, organization_id, ? FROM access_context WHERE id = ? ON CONFLICT DO NOTHING',
    [$started['contact_point_id'], $issued['viewer']]);
$choose($issued['viewer'], 'default', $started['contact_point_id']);
$f->check($stored() === ['demand', 'final', 2], 'A renewal keeps the setting already chosen');
$choices->run('DELETE FROM sharing_choice WHERE context_id = ?', [$issued['host']]);
$choose($issued['viewer'], 'explicit');
$f->check($stored() === ['explicit', 'dialogue', 5], 'Another choice on the card is respected');

if (in_array('--sharing', $argv, true)) {
    require __DIR__.'/continuation.php';
}
