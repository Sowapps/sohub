<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Http\Api;
use Sowapps\SoHub\Http\Web;
use Sowapps\SoHub\Infrastructure\BearerIdentity;
use Sowapps\SoHub\Infrastructure\Database;
use Sowapps\SoHub\Infrastructure\Migrations;
use Sowapps\SoHub\Infrastructure\Realtime;
use Sowapps\SoHub\Protocol\Operation;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Uid\Uuid;

require dirname(__DIR__).'/vendor/autoload.php';
require __DIR__.'/Fixture.php';

$dsn = getenv('SOHUB_TEST_DSN');
if (!$dsn || !str_starts_with($dsn, 'pgsql:')) {
    throw new RuntimeException('Use a dedicated PostgreSQL test database.');
}
$db = PDO::connect($dsn, getenv('PGUSER') ?: null, getenv('PGPASSWORD') ?: null);
$schema = 'test_'.bin2hex(random_bytes(12));
$db->exec("CREATE SCHEMA $schema");
try {
    $db->exec("SET search_path TO $schema");
    (new Migrations($db))->apply();
    $f = new Fixture($db);
    $f->seed();
    $origin = 'https://hub.test';
    $web = new Web($f->registry, $f, $origin, live: Realtime::subscriptions(),
        enrollment: new \Sowapps\SoHub\Infrastructure\LocalEnrollment($f->registry));
    if (in_array('--guides', $argv, true)) {
        require __DIR__.'/access/guides.php';
        echo "Device guide checks passed: $f->checks\n";
        return;
    }
    $identity = new BearerIdentity(new Database($db));
    $api = new Api($f->registry, $identity);
    $call = function (Operation $op, array $data, int $status = 200, string $actor = 'phone',
        ?string $bearer = null, ?string $request = null, ?int $revision = null) use ($f, $web, $api, $origin): array {
        $headers = ['CONTENT_TYPE' => 'application/json', 'HTTP_ORIGIN' => $origin,
            'HTTP_X_SOHUB_VIEW' => $f->id($actor), 'HTTP_AUTHORIZATION' => 'Bearer '.($bearer ?? 'test-web-'.$actor)];
        $path = $bearer ? $op->path() : '/app/v1/'.$op->value;
        $body = $op->writes() ? json_encode(['request_id' => $request ?? (string) Uuid::v7(),
            'expires_at' => $f->ids['write_time'] ??= gmdate('Y-m-d\TH:i:s\Z', time() + 300),
            'input' => (object) $data] + ($revision === null ? [] : ['expected_revision' => $revision]), JSON_THROW_ON_ERROR) : null;
        if (!$body && $data) {
            $path .= '?'.http_build_query($data);
        }
        $response = ($bearer ? $api : $web)->handle(Request::create($origin.$path, $body ? 'POST' : 'GET',
            server: $headers, content: $body));
        $f->check($response->getStatusCode() === $status,
            $op->value." expected $status, received ".$response->getStatusCode());
        return json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR)['result'] ?? [];
    };
    $grant = function (string $actor, Operation $op) use ($f): void {
        $f->sql('INSERT INTO allowed_operation VALUES (?, ?, ?)', [$f->id($actor), $op->operation(), $op->major()]);
    };
    if (in_array('--launches', $argv, true)) {
        require __DIR__.'/access/launches.php';
        echo "Folder inspection checks passed: $f->checks\n";
        return;
    }
    if (in_array('--mobile', $argv, true)) {
        require __DIR__.'/access/mobile.php';
        echo "Mobile checks passed: $f->checks\n";
        return;
    }
    $until = gmdate('Y-m-d\TH:i:s\Z', time() + 3600);
    $enroll = ['name' => 'Test host', 'device_id' => $f->id('shared'), 'valid_until' => $until];
    $call(Operation::Enroll, $enroll, 403);
    $grant('phone', Operation::Enroll);
    $grant('other', Operation::Enroll);
    $call(Operation::Enroll, $enroll, 403, 'other');
    $call(Operation::Enroll, ['device_id' => $f->id('remote')] + $enroll, 404);
    $call(Operation::Enroll, ['device_id' => $f->id('mobile')] + $enroll, 404);
    $call(Operation::Enroll, ['name' => '  '] + $enroll, 400);
    $host = $call(Operation::Enroll, $enroll, request: $f->id('enroll'));
    $copy = $call(Operation::Enroll, $enroll, request: $f->id('enroll'));
    $f->check($copy['id'] === $host['id'] && !isset($copy['credential']), 'Secret returned once');
    $call(Operation::Enroll, ['name' => 'Other'] + $enroll, 409, request: $f->id('enroll'));
    $key = $host['credential'];
    $call(Operation::Poll, [], bearer: $key);
    $call(Operation::Poll, [], 401, bearer: $key.'0');
    $call(Operation::Devices, [], 403, bearer: $key);
    $call(Operation::Enroll, $enroll, 404, bearer: $key);
    $request = Request::create('/', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$key]);
    $f->check(!$identity->authenticate($request, 'mcp') && !$identity->authenticate($request, 'web'), 'Audience enforced');
    $f->check(!$f->sql("SELECT 1 FROM audit_event WHERE metadata::text LIKE ?", ['%'.$key.'%'])->fetchColumn(), 'No raw credential');
    if (in_array('--assistant-journey', $argv, true)) {
        require __DIR__.'/assistant-journey/fixture.php';
        return;
    }
    if (in_array('--assistant', $argv, true)) {
        require __DIR__.'/access/assistant.php';
        echo "Assistant checks passed: $f->checks\n";
        return;
    }
    require __DIR__.'/access/sessions.php';
    if (in_array('--folders', $argv, true)) {
        require __DIR__.'/access/folders.php';
        echo "Agent directory checks passed: $f->checks\n";
        return;
    }
    if (in_array('--agents', $argv, true)) {
        require __DIR__.'/access/agents.php';
        echo "Agent dialogue checks passed: $f->checks\n";
        return;
    }
    require __DIR__.'/access/replies.php';
    if (in_array('--reception', $argv, true)) {
        require __DIR__.'/access/reception.php';
        echo "Reception checks passed: $f->checks\n";
        return;
    }
    if (in_array('--actions', $argv, true)) {
        require __DIR__.'/access/actions.php';
        echo "Agent action checks passed: $f->checks\n";
        return;
    }
    if (in_array('--batch', $argv, true)) {
        require __DIR__.'/access/batch.php';
        echo "Batch checks passed: $f->checks\n";
        return;
    }
    if (in_array('--pressure', $argv, true)) {
        require __DIR__.'/access/pressure.php';
        return;
    }
    if (in_array('--offers', $argv, true)) {
        require __DIR__.'/offers.php';
        require __DIR__.'/access/workstation.php';
        echo "Offer checks passed.\n";
        return;
    }
    if (in_array('--alerts', $argv, true)) {
        require __DIR__.'/access/alerts.php';
        echo "Alert checks passed.\n";
        return;
    }
    if (in_array('--activity', $argv, true)) {
        require __DIR__.'/access/activity.php';
        require __DIR__.'/access/held.php';
        require __DIR__.'/access/lifecycle.php';
        require __DIR__.'/access/busy.php';
        require __DIR__.'/access/quota.php';
        require __DIR__.'/access/spoken.php';
        echo "Activity passed.\n";
        return;
    }
    if (in_array('--window', $argv, true)) {
        require __DIR__.'/access/window.php';
        echo "Session lifetime checks passed.\n";
        return;
    }
    if (in_array('--quote', $argv, true)) {
        require __DIR__.'/access/quote.php';
        echo "Reply context checks passed.\n";
        return;
    }
    if (in_array('--refresh', $argv, true)) {
        require __DIR__.'/access/refresh.php';
        echo "Driver handover checks passed.\n";
        return;
    }
    if (in_array('--late', $argv, true)) {
        require __DIR__.'/access/late.php';
        echo "Late receipt checks passed.\n";
        return;
    }
    if (in_array('--images', $argv, true)) {
        require __DIR__.'/access/images.php';
        echo "Image checks passed.\n";
        return;
    }
    if (in_array('--sharing', $argv, true)) {
        require __DIR__.'/access/sharing.php';
        require __DIR__.'/access/choice.php';
        require __DIR__.'/access/filing.php';
        echo "Sharing checks passed.\n";
        return;
    }
    if (in_array('--forms', $argv, true)) {
        require __DIR__.'/access/sharing.php';
        require __DIR__.'/access/choice.php';
        require __DIR__.'/access/filing.php';
        require __DIR__.'/access/forms.php';
        echo "Form checks passed.\n";
        return;
    }
    $f->sql("UPDATE access_context SET channel = 'web' WHERE id = ?", [$f->id('other')]);
    require __DIR__.'/access/tokens.php';
    require __DIR__.'/access/administration.php';
    if (in_array('--browser', $argv, true)) {
        $grant('phone', Operation::RemoveDevice);
        $grant('phone', Operation::Preferences);
        $grant('phone', Operation::Configure);
        $accessBrowser = true;
        require __DIR__.'/http/run.php';
    } else {
        require __DIR__.'/access/devices.php';
    }
    echo "Access checks passed: $f->checks\n";
} finally {
    if ($db->inTransaction()) {
        $db->rollBack();
    }
    $db->exec("DROP SCHEMA $schema CASCADE");
}
