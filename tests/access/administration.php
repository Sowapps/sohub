<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Protocol\Operation;

$members = Operation::Members;
$role = Operation::Role;
$membership = Operation::Membership;
$locks = Operation::Locks;
$configure = Operation::SetLocks;
$call($members, [], 403);
foreach ([$members, $role, $membership, $locks, $configure] as $op) {
    $grant('phone', $op);
    $grant('other', $op);
}
$f->sql("UPDATE access_context SET channel = 'web' WHERE id = ?", [$f->id('other')]);
$call($members, [], 403, 'other');
$call($members, [], 404, bearer: $key);
$people = fn () => array_column($call($members, [])['items'], null, 'id');
$second = $f->id('second');
$f->check(count($people()) === 2 && $people()[$f->id('person')]['self'], 'Only people in the selected organization');
$call($role, ['actor_id' => $f->id('person'), 'administrator' => false], 409, revision: 1);
$call($membership, ['actor_id' => $f->id('person'), 'enabled' => false], 409, revision: 1);
$call($role, ['actor_id' => $f->id('foreign'), 'administrator' => true], 404, revision: 1);
$call($role, ['actor_id' => $f->id('service'), 'administrator' => true], 404, revision: 1);
$promote = ['actor_id' => $second, 'administrator' => true];
$call($role, $promote, 403, 'other', revision: 1);
$call($role, $promote, revision: 1);
$call($role, $promote, 409, revision: 1);
$f->check($people()[$second]['administrator'], 'Promotion visible');
$call($members, [], actor: 'other');
$call($locks, [], 403, 'other');
$call($role, ['actor_id' => $second, 'administrator' => false], revision: 2);
$call($members, [], 403, 'other');
$call($membership, ['actor_id' => $second, 'enabled' => false], revision: 3);
$call(Operation::Devices, [], 403, 'other');
$call($role, $promote, 409, revision: 4);
$call($membership, ['actor_id' => $second, 'enabled' => true], revision: 4);
$f->check($people()[$second]['enabled'], 'Restored membership');
$call(Operation::Devices, [], 403, 'other');
$revision = $call($locks, [])['revision'];
foreach ([[true, false], [true, true], [false, true], [false, false]] as [$closed, $devices]) {
    $input = ['registration_closed' => $closed, 'device_addition_closed' => $devices];
    $call($configure, $input, revision: $revision);
    $call($configure, $input, 409, revision: $revision);
    $state = $call($locks, []);
    $f->check($state['registration_closed'] === $closed && $state['device_addition_closed'] === $devices
        && $state['revision'] === ++$revision, 'Independent revisioned locks');
}
