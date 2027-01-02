<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Protocol\Operation;
use Sowapps\SoHub\Protocol\Contract;

require __DIR__.'/features.php';

$paths = [];
$names = [];
foreach (Operation::cases() as $op) {
    $f->check(Operation::resolve($op->operation(), $op->major()) === $op, 'Reversible operation identity');
    $f->check(!isset($paths[$op->path()]) && !isset($names[$op->tool()]), 'Unique HTTP and tool selectors');
    $f->check(preg_match('/^[a-z0-9_]{1,128}$/D', $op->tool()) === 1, 'Portable tool name');
    $paths[$op->path()] = $names[$op->tool()] = true;
}
$f->check(Operation::resolve('devices.list', 2) === null, 'No implicit fallback');
$f->check(Operation::resolve('devices.list.v1', 1) === null, 'No duplicated version');
$f->sql("INSERT INTO allowed_operation VALUES (?, 'messages.send', 2)", [$f->id('phone')]);
$f->sql("DELETE FROM allowed_operation WHERE context_id = ? AND operation = 'messages.send' AND major = 1", [$f->id('phone')]);
$f->api('phone', 'messages.send.v1', 403, $f->write('future-right'), 'forbidden');
$f->api('phone', 'messages.send.v2', 400, $f->write('future-right'), 'unsupported_version');
$f->check(!in_array(Operation::Send, $f->registry->visible($f->id('phone')), true), 'Future right cannot authorize v1');
$f->sql("INSERT INTO allowed_operation VALUES (?, 'messages.send', 1)", [$f->id('phone')]);
$f->sql("DELETE FROM allowed_operation WHERE context_id = ? AND operation = 'messages.send' AND major = 2", [$f->id('phone')]);
$f->check(!$f->sql('SELECT count(*) FROM message')->fetchColumn(), 'Unknown versions have no effects');
try {
    Contract::output(Operation::Devices, ['result' => ['items' => [['id' => $f->id('mobile')]]]]);
    throw new LogicException('Expected an invalid result to fail.');
} catch (UnexpectedValueException) {
    $f->check(true, 'Invalid output rejected');
}

$future = ['result' => ['items' => [[
    'id' => $f->id('mobile'), 'revision' => 1, 'name' => 'Mobile', 'owner_kind' => 'person',
    'description' => 'Optional future metadata',
]], 'description' => 'Optional list metadata']];
Contract::received(Operation::Devices, $future);
try {
    Contract::output(Operation::Devices, $future);
    throw new LogicException('Producer emitted an undeclared field.');
} catch (UnexpectedValueException) {
    $f->check(true, 'Separate consumer and producer compatibility checks');
}
$future['result']['items'][0]['owner_kind'] = 'unknown';
try {
    Contract::received(Operation::Devices, $future);
    throw new LogicException('Client silently reinterpreted an unknown owner kind.');
} catch (UnexpectedValueException) {
    $f->check(true, 'Unknown discriminators are not metadata');
}
try {
    Contract::received(Operation::Poll, json_decode('{"result":{"items":{}}}', flags: JSON_THROW_ON_ERROR));
    throw new LogicException('A JSON object was interpreted as a list.');
} catch (UnexpectedValueException) {
    $f->check(true, 'Object and array remain distinct on the wire');
}
