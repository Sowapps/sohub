<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

// Standalone: classification of transmitted messages without a direct reply in scripts/dev/receipts.sql.
use Sowapps\SoHub\Infrastructure\Migrations;
use Symfony\Component\Uid\Uuid;

require dirname(__DIR__, 2).'/vendor/autoload.php';
require dirname(__DIR__).'/Fixture.php';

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

    $script = preg_replace('/^--.*$/m', '', file_get_contents(dirname(__DIR__, 2).'/scripts/dev/receipts.sql'));
    $statements = array_values(array_filter(array_map('trim', explode(";\n", $script))));
    $matches = array_values(array_filter($statements, fn (string $s) => str_contains($s, 'Transmitted without direct reply')));
    $f->check(count($matches) === 1, 'One breakdown statement');
    $report = function () use ($f, $matches): array {
        $counts = [];
        foreach ($f->sql($matches[0])->fetchAll(PDO::FETCH_NUM) as $row) {
            $counts[$row[1]] = (int) $row[2];
        }
        return $counts;
    };

    foreach (['home', 'away'] as $org) {
        $f->sql('INSERT INTO conversation (id, organization_id) VALUES (?, ?)', [$f->id("$org.thread"), $f->id($org)]);
    }
    $at = fn (int $ago): string => $f->sql('SELECT clock_timestamp() - make_interval(secs => ?)', [$ago])->fetchColumn();
    // Synthetic rows only. Ages are seconds before now.
    $message = function (int $ago, string $from = 'phone', string $to = 'agent', ?string $parent = null,
        string $state = 'received', bool $silent = false, string $org = 'home') use ($f, $at): array {
        $id = (string) Uuid::v7();
        $delivery = (string) Uuid::v7();
        $f->sql(<<<'SQL'
            INSERT INTO message (id, organization_id, conversation_id, request_id, actor_id, client_id, source_id,
                target_id, target_instance_id, in_reply_to, channel, operation, major, content, created_at,
                expires_at, observed_as, silent)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'messages.send', 1, '{"type":"text","version":1,"text":"Synthetic"}',
                ?, clock_timestamp() + interval '1 hour', ?, ?)
            SQL, [$id, $f->id($org), $f->id("$org.thread"), (string) Uuid::v7(), (string) Uuid::v7(), (string) Uuid::v7(),
                $f->id("$from.point"), $f->id("$to.point"), $f->id("$to.run"), $parent,
                in_array($from, ['agent', 'outsider.agent'], true) ? 'session' : 'web', $at($ago),
                $silent ? 'progress' : null, $silent ? 'true' : 'false']);
        $f->sql('INSERT INTO delivery (id, organization_id, message_id, state) VALUES (?, ?, ?, ?)',
            [$delivery, $f->id($org), $id, $state]);
        return ['id' => $id, 'delivery' => $delivery];
    };
    $sent = function (int $created, int $ago, string $from = 'phone', string $to = 'agent', string $org = 'home',
        string $host = 'host') use ($f, $at, $message): array {
        $input = $message($created, $from, $to, state: 'transmitted', org: $org);
        $attempt = (string) Uuid::v7();
        $f->sql(<<<'SQL'
            INSERT INTO delivery_attempt (id, organization_id, context_id, delivery_id, instance_id, request_id,
                request_expires_at, expected_revision, submit_before, outcome)
            VALUES (?, ?, ?, ?, ?, ?, clock_timestamp(), 1, clock_timestamp(), 'transmitted')
            SQL, [$attempt, $f->id($org), $f->id($host), $input['delivery'], $f->id("$to.run"), (string) Uuid::v7()]);
        $f->sql(<<<'SQL'
            INSERT INTO delivery_evidence (context_id, request_id, attempt_id, expected_revision, expires_at, evidence, observed_at)
            VALUES (?, ?, ?, 2, clock_timestamp(), 'transmitted', ?)
            SQL, [$f->id($host), (string) Uuid::v7(), $attempt, $at($ago)]);
        return $input;
    };
    $activity = function (string $state, int $ago, string $point = 'agent', ?string $instance = null) use ($f, $at): void {
        $f->sql(<<<'SQL'
            INSERT INTO session_activity (contact_id, instance_id, request_id, state, client, observed_at)
            VALUES (?, ?, ?, ?, 'test', ?)
            SQL, [$f->id("$point.point"), $f->id($instance ?? "$point.run"), (string) Uuid::v7(), $state, $at($ago)]);
    };
    $case = function (string $name, array $expected, Closure $arrange) use ($db, $f, $report): void {
        $db->beginTransaction();
        $arrange();
        $actual = $report();
        $db->rollBack();
        ksort($expected);
        ksort($actual);
        $f->check($actual === $expected, "$name: ".json_encode($actual));
    };
    $none = ['No later evidence' => 1];
    $other = ['Uncorrelated session activity' => 1];

    $case('Reply withheld despite activity', ['Reply withheld'=>1], function () use ($f, $sent, $activity) {
        $delivery = $sent(60,50)['delivery'];
        $f->sql('UPDATE delivery SET withheld_at=clock_timestamp() WHERE id=?', [$delivery]);
        $activity('working', 20);
    });
    $case('Nothing later', $none, fn () => $sent(60, 50));
    $case('Direct reply', [], function () use ($sent, $message) {
        $input = $sent(60, 50);
        $message(40, 'agent', 'phone', $input['id']);
    });
    $case('Reply to later input', ['Reply to a later input' => 1], function () use ($sent, $message) {
        $sent(60, 50);
        $later = $message(40);
        $message(30, 'agent', 'phone', $later['id']);
    });
    $case('Reply before transmission', $none, function () use ($sent, $message) {
        $sent(60, 20);
        $later = $message(50);
        $message(40, 'agent', 'phone', $later['id']);
    });
    $case('Reply to earlier input', $other, function () use ($sent, $message) {
        $earlier = $message(70);
        $sent(60, 50);
        $message(40, 'agent', 'phone', $earlier['id']);
    });
    $case('Another source stream', $none, function () use ($sent, $message) {
        $sent(60, 50);
        $foreign = $message(40, 'other');
        $message(30, 'agent', 'other', $foreign['id']);
    });
    $case('Independent message', $other, function () use ($sent, $message) {
        $sent(60, 50);
        $message(40, 'agent', 'phone');
    });
    $case('Silent observation', $none, function () use ($sent, $message) {
        $sent(60, 50);
        $message(40, 'agent', 'phone', silent: true);
    });
    foreach (['working' => $other, 'idle' => $none] as $state => $expected) {
        $case("Activity $state", $expected, function () use ($sent, $activity, $state) {
            $sent(60, 50);
            $activity($state, 40);
        });
    }
    $case('Activity before transmission', $none, function () use ($sent, $activity) {
        $sent(60, 30);
        $activity('working', 40);
    });
    $case('Activity of another instance', $none, function () use ($sent, $activity) {
        $sent(60, 50);
        $activity('working', 40, instance: 'replaced.run');
    });
    $case('Activity of another session', $none, function () use ($sent, $activity) {
        $sent(60, 50);
        $activity('working', 40, 'other');
    });
    $case('No transmission time', ['No transmission time' => 1], fn () => $message(60, state: 'transmitted'));
    $case('Withdrawn binding', [], function () use ($sent, $f) {
        $sent(60, 50);
        $f->sql('UPDATE host_binding SET revoked_at = now() WHERE target_id = ?', [$f->id('agent.point')]);
    });
    $case('Organizations stay separate', ['No later evidence' => 1, 'Reply to a later input' => 1],
        function () use ($sent, $message, $f) {
            // Second session and binding in the other organization.
            $f->sql(<<<'SQL'
                INSERT INTO contact_point (id, organization_id, actor_id, device_id, instance_id, name, capabilities)
                VALUES (?, ?, ?, ?, ?, 'Assistant', '[]')
                SQL, [$f->id('outsider.agent.point'), $f->id('away'), $f->id('foreign'), $f->id('remote'),
                    $f->id('outsider.agent.run')]);
            $f->sql('INSERT INTO host_binding (organization_id, context_id, target_id, instance_id) VALUES (?, ?, ?, ?)',
                [$f->id('away'), $f->id('outsider'), $f->id('outsider.agent.point'), $f->id('outsider.agent.run')]);
            $sent(60, 50);
            $sent(60, 50, 'outsider', 'outsider.agent', 'away', 'outsider');
            $later = $message(40, 'outsider', 'outsider.agent', org: 'away');
            $message(30, 'outsider.agent', 'outsider', $later['id'], org: 'away');
        });

    // The whole report runs in its own read-only transaction and returns aggregates only.
    $sent(60, 50);
    $snapshot = fn () => $f->sql(<<<'SQL'
        SELECT (SELECT string_agg(state||revision, ',' ORDER BY id) FROM delivery),
               (SELECT count(*) FROM delivery_attempt), (SELECT count(*) FROM message)
        SQL)->fetch(PDO::FETCH_NUM);
    $before = $snapshot();
    $output = [];
    foreach ($statements as $statement) {
        $result = $db->query($statement);
        foreach ($result->columnCount() ? $result->fetchAll(PDO::FETCH_NUM) : [] as $row) {
            $output[] = implode('|', $row);
        }
    }
    $f->check(str_contains(implode("\n", $output), 'No later evidence|1|'), 'Full report');
    $f->check(!preg_match('/[0-9a-f]{8}-[0-9a-f]{4}-|Synthetic|Assistant|Mobile/', implode("\n", $output)),
        'No identifiers, names or content');
    $f->check($snapshot() === $before, 'Nothing changed or replayed');
    echo "Receipt report checks passed: $f->checks\n";
} finally {
    if ($db->inTransaction()) {
        $db->rollBack();
    }
    $db->exec("DROP SCHEMA $schema CASCADE");
}
