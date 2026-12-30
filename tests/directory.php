<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Infrastructure\{Credentials, CurrentAccess, Database, DirectoryQuery, SessionAccess};
use Sowapps\SoHub\Protocol\Operation;

$f->api('unknown', 'devices.list.v1', 401, code: 'unauthenticated');
$f->api('phone', 'devices.list.v2', 400, code: 'unsupported_version');
$f->api('phone', 'devices.list.v1', 405, [], 'invalid_input');
foreach (['limit=0', 'limit=101', 'lim%69t=1&limit=2', 'actor=fake', 'query=%00', 'query=%FF', 'query[]=a'] as $bad) {
    $f->api('phone', 'devices.list.v1?'.$bad, 400, code: 'invalid_input');
}
$list = $f->api('phone', 'devices.list.v1', 200)['result'];
$f->check(array_column($list['items'], 'name') === ['Mobile', 'Shared'], 'Personal device visibility');
$f->check(!isset($list['next_cursor']), 'No cursor on last page');
$limited = $f->api('limited', 'devices.list.v1', 200)['result'];
$f->check(array_column($limited['items'], 'name') === ['Mobile'], 'Narrow device scope');
$f->check($f->registry->visible($f->id('limited')) === [Operation::Devices], 'Hidden operations');
$f->api('limited', 'contacts.list.v1', 403, code: 'forbidden');
$first = $f->api('phone', 'devices.list.v1?limit=1', 200)['result'];
$cursor = $first['next_cursor'];
$last = $f->api('phone', 'devices.list.v1?cursor='.$cursor, 200)['result'];
$f->check([...$first['items'], ...$last['items']] === $list['items'], 'Stable pagination');
$f->api('outsider', 'devices.list.v1?cursor='.$cursor, 400, code: 'invalid_input');
$f->api('phone', 'contacts.list.v1?cursor='.$cursor, 400, code: 'invalid_input');
$f->api('phone', 'devices.list.v1?query=x&cursor='.$cursor, 400, code: 'invalid_input');
$contacts = $f->api('phone', 'contacts.list.v1?query=ASSI', 200)['result']['items'];
$f->check(count($contacts) === 1 && $contacts[0]['id'] === $f->id('agent.point'), 'Only visible binding');
$f->check(!isset($contacts[0]['instance_id']) && !isset($contacts[0]['actor_id']), 'Private metadata');
$exactContact = 'contacts.list.v1?contact_point_id=';
$matchedContact = $f->api('phone', $exactContact.$f->id('agent.point'), 200)['result'];
$f->check($matchedContact['items'] === $contacts && !isset($matchedContact['next_cursor']), 'Exact visible contact');
$f->check($f->api('phone', $exactContact.$f->id('agent.point').'&query=absent', 200)['result']['items'] === [],
    'Exact contact does not bypass search');
$f->check($f->api('phone', $exactContact.$f->id('phone'), 200)['result']['items'] === [], 'Unknown contact is empty');
$f->api('phone', $exactContact.'bad', 400, code: 'invalid_input');
$f->api('limited', $exactContact.$f->id('agent.point'), 403, code: 'forbidden');
$f->api('phone', 'devices.list.v1?contact_point_id='.$f->id('agent.point'), 400, code: 'invalid_input');
$f->sql("UPDATE list_cursor SET expires_at = now() WHERE id = ?", [$cursor]);
$f->api('phone', 'devices.list.v1?cursor='.$cursor, 400, code: 'invalid_input');

// Keep the temporary enrollment and its observations out of the other directory fixtures.
$db->beginTransaction();
try {
    $db->exec("SET LOCAL TIME ZONE 'UTC'");
    $store = new Database($db);
    $directory = new DirectoryQuery($store);
    $access = new CurrentAccess($store);
    $f->sql('INSERT INTO allowed_operation VALUES (?, ?, ?)',
        [$f->id('phone'), Operation::Enroll->operation(), Operation::Enroll->major()]);
    $viewer = $access->current($f->id('phone'));
    $devices = fn (bool $web = true) => array_column(
        $directory->page($viewer, Operation::Devices, (object) [], $web)['items'], null, 'id');
    $plain = $devices();
    $f->check(!array_column($plain, 'session_access'), 'An unmanaged binding does not identify a session device');

    $credentials = new Credentials($store);
    $shared = $f->id('shared');
    [$actor, $point] = $credentials->point($viewer->organization, $shared, 'Mobile');
    $until = gmdate('Y-m-d\TH:i:s\Z', time() + 3600);
    $grant = $credentials->issue($viewer, 'host', 'api', 'Mobile', $until, $actor, $point, [Operation::Register]);
    $expected = $plain;
    $expected[$shared]['session_access'] = true;
    $marked = $devices();
    $f->check($marked == $expected && $marked[$shared]['session_access'] === true && $devices(false) === $plain,
        'Only the organization device gains the web hint, independently of names');
    $narrow = $directory->page($access->current($f->id('limited')), Operation::Devices, (object) [], true);
    $f->check($narrow['items'] === $limited['items'], 'The new purpose grants no device visibility');

    $instance = $f->id('workstation.instance');
    $session = (new SessionAccess($store))->register($access->current($grant['id']), (object) [
        'name'=>'Mobile', 'instance'=>$instance, 'valid_until'=>$until,
    ], false);
    $contact = $session['contact_point_id'];
    $entry = fn (bool $web = true, array $filter = ['sessions'=>'continuous']) => array_column(
        $directory->page($viewer, Operation::Contacts, (object) $filter, $web)['items'], null, 'id')[$contact];
    $f->sql('INSERT INTO workstation_lease VALUES (?, ?, ?, ?, ?, ?)',
        [hash('sha256', $contact), $grant['id'], $session['id'], $contact, $f->id('older.instance'), $viewer->source]);
    $f->check(!array_key_exists('awaiting_workstation', $entry()), 'A lease for another instance is irrelevant');
    $f->sql('UPDATE workstation_lease SET instance_id=? WHERE contact_id=?', [$instance, $contact]);
    $waiting = $entry();
    $exactPage = $directory->page($viewer, Operation::Contacts, (object) [
        'sessions'=>'continuous', 'contact_point_id'=>$contact, 'limit'=>1,
    ], true);
    $f->check(array_column($exactPage['items'], 'id') === [$contact] && !isset($exactPage['next_cursor']),
        'A notification can reach a retained contact in one authorized page');
    $f->check($waiting['awaiting_workstation'] === true && !array_key_exists('activity', $waiting)
        && !array_key_exists('awaiting_workstation', $entry(false))
        && !array_key_exists('awaiting_workstation', $entry(true, [])),
        'Only the retained web page reports registration without fabricating a heartbeat');
    $f->sql("UPDATE access_context SET expires_at=now()-interval '1 minute' WHERE id=?", [$grant['id']]);
    $closed = $entry();
    $f->check(isset($closed['archived_at']) && !array_key_exists('awaiting_workstation', $closed)
        && $devices() == $expected, 'A past grant still identifies the device, a closed session is never waiting');
    $f->sql('UPDATE access_context SET expires_at=? WHERE id=?', [$until, $grant['id']]);

    $observed = $f->sql("INSERT INTO session_activity (contact_id, instance_id, request_id, state, client, observed_at)
        VALUES (?, ?, ?, 'idle', 'claude', clock_timestamp()) RETURNING extract(epoch FROM observed_at)",
        [$contact, $instance, $f->id('heartbeat')])->fetchColumn();
    $live = $entry();
    $f->check(!array_key_exists('awaiting_workstation', $live) && $live['activity']['workstation'] === true
        && $live['activity']['state'] === 'idle' && strtotime($live['activity']['observed_at']) === (int) $observed,
        'The first heartbeat replaces the waiting hint');
    $f->sql("UPDATE session_activity SET observed_at='2020-01-01T00:00:00Z' WHERE contact_id=?", [$contact]);
    $stale = $entry();
    $f->check(!array_key_exists('awaiting_workstation', $stale) && $stale['activity']['workstation'] === true
        && $stale['activity']['state'] === 'unknown' && $stale['activity']['observed_at'] === '2020-01-01T00:00:00Z',
        'An expired heartbeat preserves its timestamp and workstation origin');
} finally {
    $db->rollBack();
}
