<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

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
$f->sql("UPDATE list_cursor SET expires_at = now() WHERE id = ?", [$cursor]);
$f->api('phone', 'devices.list.v1?cursor='.$cursor, 400, code: 'invalid_input');
