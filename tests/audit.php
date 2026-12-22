<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Application\Outcome;
use Sowapps\SoHub\Infrastructure\AuditKeys;
use Sowapps\SoHub\Infrastructure\CurrentAccess;
use Sowapps\SoHub\Infrastructure\Database;
use Sowapps\SoHub\Infrastructure\OrganizationAudit;
use Sowapps\SoHub\Protocol\Operation;
use Symfony\Component\Clock\MockClock;

$database = new Database($db);
$home = $f->id('home');
$away = $f->id('away');
$log = new OrganizationAudit($database, $f);
$verify = static function (string $org) use ($log) {
    $count = 0;
    $after = null;
    do {
        $page = $log->verify($org, $after);
        $count += $page['verified'];
        $after = $page['next'];
    } while ($after !== null);
    return $count;
};
$count = $verify($home);
$f->check($count > 10 && $verify($away) > 0, 'Both streams verified including concurrent operations');
$f->check($count === $f->sql('SELECT count(*) FROM audit_event WHERE organization_id = ?', [$home])->fetchColumn(),
    'Verification covers every retained record');
$f->check($log->expire($home, 30) === 0, 'Current events retained');
$f->api('outsider', 'messages.list.v1?query=private-search-marker', 200);
$json = $db->query("SELECT string_agg(metadata, ' ') FROM audit_event")->fetchColumn();
foreach (['private-search-marker', 'test-api-phone', 'another-contact', 'Test sample', 'Done', $f->id('person')] as $value) {
    $f->check(!str_contains($json, $value), 'Audit excludes contents and personal identifiers');
}
$f->check(str_contains($json, '"result":"forbidden"') && str_contains($json, '"result":"request_conflict"')
    && str_contains($json, '"result":"accepted"'), 'Success and refusal metadata');
$refused = static function (callable $work) use ($f) {
    try {
        $work();
        throw new LogicException('Expected an integrity refusal.');
    } catch (UnexpectedValueException) {
        $f->check(true, 'Integrity refusal');
    }
};
$wrong = new OrganizationAudit($database, new class implements AuditKeys {
    public function forOrganization(string $organization): string { return str_repeat('x', 32); }
});
$refused(fn () => $wrong->verify($home));
$last = $f->sql('SELECT * FROM audit_event WHERE organization_id = ? ORDER BY sequence DESC LIMIT 1', [$home])
    ->fetch(PDO::FETCH_ASSOC);
$f->sql("UPDATE audit_event SET metadata = '{}' WHERE organization_id = ? AND sequence = ?", [$home, $last['sequence']]);
$refused(fn () => $verify($home));
$before = $verify($away);
$f->sql('DELETE FROM audit_event WHERE organization_id = ? AND sequence = ?', [$home, $last['sequence']]);
$refused(fn () => $verify($home));
$f->check($verify($away) === $before, 'Other organization unaffected');
$f->sql('INSERT INTO audit_event VALUES (?, ?, ?, ?, ?)', array_values($last));
$f->check($verify($home) === $count, 'Original event verified');
$f->sql('UPDATE organization_audit SET retired = 1 WHERE organization_id = ?', [$home]);
$refused(fn () => $verify($home));
$f->sql('UPDATE organization_audit SET retired = 0 WHERE organization_id = ?', [$home]);
$f->sql('DELETE FROM person_access WHERE actor_id = ?', [$f->id('second')]);
$f->check(!$f->sql('SELECT count(*) FROM audit_identity WHERE actor_id = ?', [$f->id('second')])->fetchColumn()
    && $verify($home) === $count, 'Erasing a person removes the link without rewriting signed history');

// Generate an independent stream spanning two retention periods.
$org = $f->id('audit-org');
$owner = $f->id('foreign');
$db->beginTransaction();
$f->sql('INSERT INTO organization (id) VALUES (?)', [$org]);
$f->sql('INSERT INTO membership VALUES (?, ?, true)', [$org, $owner]);
$f->sql('INSERT INTO organization_administrator VALUES (?, ?)', [$org, $owner]);
$db->commit();
$f->sql("INSERT INTO access_context (id, organization_id, actor_id, client_id, session_id, channel, expires_at)
    VALUES (?, ?, ?, ?, ?, 'web', now() + interval '1 hour')",
    [$f->id('audit-context'), $org, $owner, $f->id('audit-client'), $f->id('audit-session')]);
$caller = $database->transaction(fn () => (new CurrentAccess($database))->current($f->id('audit-context')));
$clock = new MockClock('-60 days');
$test = new OrganizationAudit($database, $f, $clock);
$database->transaction(function () use ($test, $caller, $clock) {
    for ($i = 0; $i < 501; ++$i) {
        $test->record($caller, Operation::Devices, new Outcome(['items' => []]));
    }
    $clock->sleep(55 * 86400);
    $test->record($caller, Operation::Contacts, new Outcome(['items' => []]));
});
$f->check($verify($org) === 502 && $test->verify($org)['next'] === 500, 'Bounded integrity pages');
$f->check($test->expire($org, 30) === 500 && $test->expire($org, 30) === 1 && $test->expire($org, 30) === 0,
    'Only the expired prefix is removed, with bounded passes');
$f->check($verify($org) === 1 && $verify($home) === $count, 'Retained events and other scopes still verify');
$refused(fn () => $log->verify($org, 500));
