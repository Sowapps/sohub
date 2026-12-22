<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Protocol\Fault;

require __DIR__.'/Enrollment.php';
$adapter = new Enrollment($f);
$pair = $adapter->service();
$context = $f->id('phone');
$candidate = $f->id('test-candidate');
$denied = static function (callable $work, int $status) use ($f) {
    try {
        $work();
        throw new LogicException('Expected pairing refusal');
    } catch (Fault $error) {
        $f->check($error->status === $status, 'Expected pairing refusal '.$status);
    }
};
$denied(fn () => $pair->issue($f->id('host')), 403);
$bad = $pair->issue($context);
for ($i = 0; $i < 3; ++$i) {
    $f->check(!$pair->prove($bad['id'], 'wrong', $candidate, 'Test phone'), 'Bad proof rejected');
}
$f->check(!$pair->prove($bad['id'], $bad['code'], $candidate, 'Test phone'), 'Attempts exhausted');
$expired = $pair->issue($context);
$f->sql("UPDATE device_challenge SET expires_at = now() WHERE id = ?", [$expired['id']]);
$f->check(!$pair->prove($expired['id'], $expired['code'], $candidate, 'Test phone'), 'Expired proof refused');
$pending = $pair->issue($context);
$id = $pending['id'];
$denied(fn () => $pair->preview($context, $id), 404);
$f->check(!$pair->prove($id, $pending['code'], $candidate, "Test\nphone"), 'Invalid candidate name');
$f->check($pair->prove($id, strtoupper($pending['code']), $candidate, 'Test phone'), 'Manual association code');
$f->check(!$pair->prove($id, $pending['code'], $f->id('other-candidate'), 'Another phone'), 'No reassignment');
$f->check($f->sql('SELECT code_digest IS NULL FROM device_challenge WHERE id = ?', [$id])->fetchColumn(),
    'Proof no longer present');
$denied(fn () => $pair->preview($f->id('outsider'), $id), 403);
$preview = $pair->preview($context, $id);
$f->check($preview === ['organization_id' => $f->id('home'),
    'source' => ['id' => $f->id('mobile'), 'name' => 'Mobile'],
    'candidate' => ['id' => $candidate, 'name' => 'Test phone']], 'Both devices and organization available for review');
$denied(fn () => $pair->consume($context, $id, $f->id('other-candidate')), 404);
$f->sql('UPDATE installation SET device_addition_closed = true');
$denied(fn () => $pair->issue($context), 403);
$denied(fn () => $pair->consume($context, $id, $candidate), 403);
$f->sql('UPDATE installation SET device_addition_closed = false');
$f->sql('UPDATE access_context SET client_id = ? WHERE id = ?', [$f->id('switched'), $context]);
$denied(fn () => $pair->consume($context, $id, $candidate), 404);
$f->sql('UPDATE access_context SET client_id = ? WHERE id = ?', [$f->id('phone.client'), $context]);
$adapter->allowed = false;
$denied(fn () => $pair->consume($context, $id, $candidate), 403);
$adapter->allowed = true;
$adapter->fail = true;
$denied(fn () => $pair->consume($context, $id, $candidate), 503);
$f->check(!$f->sql("SELECT count(*) FROM device WHERE name = 'Test phone'")->fetchColumn(), 'No partial device');
$adapter->fail = false;
$statuses = array_column(compete($f, $schema, array_fill(0, 5, ['id' => $id]), 'pair'), 0);
sort($statuses);
$f->check($statuses === [200, 404, 404, 404, 404], 'One concurrent pairing only');
$denied(fn () => $pair->consume($context, $id, $candidate), 404);
$f->check($f->sql("SELECT count(*) FROM device d JOIN contact_point p ON p.device_id = d.id
    WHERE d.name = 'Test phone' AND d.owner_id = ? AND p.instance_id = ?", [$f->id('person'), $candidate])
    ->fetchColumn() === 1, 'One device with a single contact');
$f->check(!$pair->prove($id, $pending['code'], $candidate, 'Test phone'), 'Consumed association code refused');
