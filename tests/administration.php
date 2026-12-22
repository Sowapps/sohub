<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

$mustReject = function (string $sql, array $params = []) use ($f) {
    try {
        $f->sql($sql, $params);
        throw new LogicException('A protected change was accepted.');
    } catch (PDOException $error) {
        $f->check($error->getCode() === '23514', 'Expected invariant violation, got '.$error->getCode());
    }
};
$home = $f->id('home');
$owner = $f->id('person');
$second = $f->id('second');
$mustReject('DELETE FROM organization_administrator WHERE organization_id = ?', [$home]);
$mustReject('UPDATE person_access SET super_administrator = false WHERE actor_id = ?', [$owner]);
$mustReject('UPDATE person_access SET usable = false WHERE actor_id = ?', [$owner]);
$mustReject('UPDATE membership SET enabled = false WHERE actor_id = ?', [$owner]);
$mustReject('INSERT INTO organization (id) VALUES (?)', [$f->id('unfinished')]);
$f->api('phone', 'devices.list.v1', 200);
$f->check(!$f->sql('SELECT count(*) FROM membership WHERE organization_id = ? AND actor_id = ?',
    [$f->id('away'), $owner])->fetchColumn(), 'Super-administration does not grant organization membership');
$f->check(!$f->sql('SELECT count(*) FROM organization WHERE id = ?', [$f->id('unfinished')])->fetchColumn(),
    'No half-created organization');

// Hold both removal transactions open before either one commits.
$contenders = [['actor' => $owner], ['actor' => $second]];
$f->sql('INSERT INTO organization_administrator VALUES (?, ?)', [$home, $second]);
$statuses = array_column(compete($f, $schema, $contenders, 'remove_admin'), 0);
sort($statuses);
$f->check($statuses === [200, 409], 'At least one usable organization administrator survives');
$f->sql('INSERT INTO organization_administrator VALUES (?, ?) ON CONFLICT DO NOTHING', [$home, $owner]);
$f->sql('DELETE FROM organization_administrator WHERE actor_id = ?', [$second]);

$f->sql('UPDATE person_access SET super_administrator = true WHERE actor_id = ?', [$second]);
$statuses = array_column(compete($f, $schema, $contenders, 'remove_super'), 0);
sort($statuses);
$f->check($statuses === [200, 409], 'At least one usable super-administrator survives');
$f->sql('UPDATE person_access SET super_administrator = true WHERE actor_id = ?', [$owner]);
$f->sql('UPDATE person_access SET super_administrator = false WHERE actor_id = ?', [$second]);

$device = "INSERT INTO device (id, organization_id, name) VALUES (?, ?, 'New device')";
$person = 'INSERT INTO person_access (actor_id, usable) VALUES (?, true)';
$f->sql('UPDATE installation SET registration_closed = true, device_addition_closed = false');
$mustReject($person, [$f->id('new-person')]);
$f->sql($device, [$f->id('new-device'), $home]);
$f->sql('UPDATE installation SET registration_closed = false, device_addition_closed = true');
$mustReject($device, [$f->id('blocked-device'), $home]);
$f->sql($person, [$f->id('new-person')]);
$f->sql('UPDATE installation SET registration_closed = true, device_addition_closed = true');
$mustReject($device, [$f->id('blocked-device'), $home]);
$mustReject($person, [$f->id('blocked-person')]);
$f->api('phone', 'devices.list.v1', 200);
$f->sql('UPDATE installation SET registration_closed = false, device_addition_closed = false');

// An unusable person cannot act even if a stale context is presented.
$f->sql('UPDATE person_access SET usable = false WHERE actor_id = ?', [$second]);
$f->api('other', 'devices.list.v1', 403, code: 'forbidden');
$f->sql('UPDATE access_context SET revoked_at = NULL WHERE id = ?', [$f->id('other')]);
$f->api('other', 'devices.list.v1', 403, code: 'forbidden');
$f->sql('UPDATE person_access SET usable = true WHERE actor_id = ?', [$second]);

require __DIR__.'/revocation.php';
