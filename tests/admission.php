<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Symfony\Component\HttpFoundation\Request;

$budget = $f->id('budget');
$f->sql("INSERT INTO request_budget (id, capacity, window_seconds) VALUES (?, 2, 60)", [$budget]);
$f->sql('UPDATE access_context SET budget_id = ? WHERE id IN (?, ?)', [$budget, $f->id('phone'), $f->id('other')]);
$f->api('phone', 'devices.list.v1', 200);
$f->api('other', 'devices.list.v1', 200);
$throttled = $f->api('phone', 'messages.send.v1', 429, $f->write('throttled'), 'rate_limited');
$f->check($throttled['error']['retryable'], 'Temporary refusal');
$f->check(!$f->sql('SELECT count(*) FROM message')->fetchColumn(), 'Budget refusal before effects');
$request = Request::create('/api/v1/devices.list.v1', server: ['HTTP_AUTHORIZATION' => 'Bearer test-api-phone']);
$delay = (int) $f->api->handle($request)->headers->get('Retry-After');
$f->check($delay >= 1 && $delay <= 60, 'Retry interval');
$f->api('outsider', 'devices.list.v1', 200);
$f->sql("UPDATE request_budget SET resets_at = now() - interval '1 second'");
$f->api('phone', 'devices.list.v1', 200);
$f->check($f->sql('SELECT used FROM request_budget')->fetchColumn() === 1, 'New time window');
$f->sql('UPDATE access_context SET budget_id = NULL WHERE budget_id = ?', [$budget]);
