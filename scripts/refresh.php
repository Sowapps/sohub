<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Infrastructure\{CurrentAccess, Database};
use Sowapps\SoHub\Link\TmuxEditor;
use Sowapps\SoHub\Protocol\{Fault, Operation};

// Trusted local maintenance only. Never expose this as a web operation.
// Replacing a driver must preserve the issuer, lifetime, instance and active turn.
function refreshDriver(Database $db, array $pin, bool $apply): array
{
    if (PHP_SAPI !== 'cli' || !getenv('SOHUB_IMAGE_DIR')) {
        throw Fault::denied();
    }
    return $db->transaction(function () use ($db, $pin, $apply) {
        $completed = isset($pin['completed_thread']);
        $queued = isset($pin['queued_thread']);
        $active = isset($pin['active_thread']);
        if ((int)$active + (int)$completed + (int)$queued > 1) throw Fault::denied();
        $thread = $pin['queued_thread'] ?? $pin['completed_thread'] ?? $pin['active_thread'] ?? null;
        $row = $db->run(<<<'SQL'
            SELECT h.id AS host, s.id AS session, o.id AS owner, o.source_id AS recipient,
                m.content->>'text' AS body, m.id, p.id AS contact, b.instance_id AS instance
            FROM host_binding b
            JOIN access_context h ON h.id=b.context_id AND h.channel='host'
            JOIN managed_credential kh ON kh.context_id=h.id AND kh.kind='host' AND kh.audience='api'
            JOIN access_context o ON o.id=kh.issuer_id
            JOIN contact_point hp ON hp.id=h.source_id
            JOIN allowed_device g ON g.context_id=o.id AND g.device_id=hp.device_id
            JOIN contact_point p ON p.id=b.target_id AND p.instance_id=b.instance_id AND p.device_id=hp.device_id
            JOIN session_sharing ss ON ss.contact_id=p.id
            JOIN managed_credential ks ON ks.issuer_id=h.id AND ks.kind='session' AND ks.audience='mcp'
            JOIN access_context s ON s.id=ks.context_id AND s.source_id=p.id AND s.channel='session'
            JOIN message m ON m.target_id=p.id AND m.target_instance_id=b.instance_id AND m.source_id=o.source_id
            JOIN message_audit a ON a.message_id=m.id AND a.context_id=o.id
            JOIN delivery d ON d.message_id=m.id AND d.state IN ('transmitted','received','read')
            JOIN delivery_attempt t ON t.delivery_id=d.id AND t.context_id=h.id AND t.instance_id=b.instance_id
            WHERE o.actor_id=? AND o.organization_id=? AND o.organization_id=b.organization_id
                AND p.name=? AND p.id=? AND b.instance_id=? AND b.revoked_at IS NULL
                AND h.expires_at=?::timestamptz AND s.expires_at=h.expires_at
                AND s.expires_at > clock_timestamp()+interval '60 seconds'
                AND ((?::text IS NULL AND d.state='transmitted'
                        AND p.capabilities='["text.receive.v1","text.reply.v1","sync.session.v1"]'::jsonb)
                    OR (EXISTS (SELECT FROM session_thread st WHERE st.contact_id=p.id AND st.thread_key=?)
                        AND jsonb_array_length(p.capabilities)=6
                        AND p.capabilities @> '["text.receive.v1","text.reply.v1","turn.steer.v1","image.receive.v1","sync.session.v1","send.device.v1"]'::jsonb))
                AND m.id=? AND m.content->>'type'='text' AND NOT jsonb_exists(m.content,'images')
                AND t.id=? AND t.outcome='transmitted'
                AND NOT EXISTS (SELECT 1 FROM host_binding x WHERE x.context_id=h.id AND x.target_id<>p.id)
                AND NOT EXISTS (SELECT 1 FROM delivery_attempt x WHERE x.context_id=h.id
                    AND (x.outcome IS NULL OR x.outcome='unknown' OR (x.created_at>t.created_at
                        AND (NOT ?::boolean OR x.outcome<>'deferred'))))
                AND (NOT ?::boolean OR (d.state='transmitted' AND m.in_reply_to IS NULL
                    AND NOT jsonb_exists(m.content,'timing')))
                AND (?::boolean = EXISTS (SELECT FROM message x WHERE x.in_reply_to=m.id
                    AND x.source_id=p.id AND x.target_id=o.source_id AND x.channel='session'))
            FOR UPDATE OF b,h,s,kh,ks,p,d,t
            SQL, [$pin['actor'], $pin['org'], $pin['label'], $pin['contact'], $pin['instance'],
                $pin['deadline'], $thread, $thread,
                $pin['message'], $pin['attempt'], (int)$queued, (int)($queued || $active), (int)$completed])->fetch(PDO::FETCH_ASSOC);
        if (!$row) throw Fault::denied();
        $expected = TmuxEditor::bashLine($row['id'], $row['body']);
        if (!hash_equals(hash('sha256', $expected), $pin['literal'])
            && !hash_equals(hash('sha256', TmuxEditor::introduce($expected,true,$pin['guide']??'')), $pin['literal'])) {
            throw Fault::denied();
        }
        // Recheck after acquiring the binding and credential locks. Any new attempt
        // since the completed turn, uncertainty or unfinished queue prevents rotation.
        if ($completed && $db->run(<<<'SQL'
            SELECT 1 FROM message m JOIN delivery d ON d.message_id=m.id
            LEFT JOIN delivery_attempt a ON a.delivery_id=d.id
            WHERE m.target_id=? AND (
                d.state IN ('recorded','unknown') OR (a.id IS NOT NULL AND a.outcome IS NULL)
                OR a.created_at>(SELECT created_at FROM delivery_attempt WHERE id=?)
                OR (d.state='transmitted' AND m.id<>? AND NOT EXISTS (SELECT FROM message r WHERE r.in_reply_to=m.id)))
            SQL, [$row['contact'], $pin['attempt'], $pin['message']])->fetchColumn()) {
            throw Fault::denied();
        }
        // A single, confirmed native queue item can be observed through a new
        // driver. Later untouched or explicitly deferred messages remain in FIFO order.
        if ($queued && $db->run(<<<'SQL'
            SELECT 1 FROM message m JOIN delivery d ON d.message_id=m.id
            LEFT JOIN delivery_attempt a ON a.delivery_id=d.id
            WHERE m.target_id=? AND m.target_instance_id=? AND (
                d.state='unknown' OR (a.id IS NOT NULL AND (a.outcome IS NULL OR a.outcome='unknown'))
                OR (a.created_at>(SELECT created_at FROM delivery_attempt WHERE id=?) AND a.outcome<>'deferred')
                OR (d.state='transmitted' AND m.id<>? AND NOT EXISTS (SELECT FROM message r WHERE r.in_reply_to=m.id)))
            SQL, [$row['contact'], $row['instance'], $pin['attempt'], $pin['message']])->fetchColumn()) {
            throw Fault::denied();
        }
        // The active receipt must be the sole current remote turn. Never replay
        // an old unanswered turn. An intervening confirmed answer proves the
        // serial relay had already advanced past it before this turn started.
        if ($active && $db->run(<<<'SQL'
            SELECT 1 FROM message m JOIN delivery d ON d.message_id=m.id
            LEFT JOIN delivery_attempt a ON a.delivery_id=d.id
            JOIN delivery_attempt current_attempt ON current_attempt.id=?
            WHERE m.target_id=? AND m.target_instance_id=? AND (
                d.state IN ('recorded','unknown') OR (a.id IS NOT NULL AND a.outcome IS NULL)
                OR a.created_at>current_attempt.created_at
                OR (d.state='transmitted' AND m.id<>? AND NOT EXISTS (
                    SELECT FROM message prior JOIN delivery sent ON sent.message_id=prior.id
                    JOIN delivery_attempt past ON past.delivery_id=sent.id AND past.outcome='transmitted'
                    JOIN message reply ON reply.in_reply_to=prior.id AND reply.source_id=prior.target_id
                        AND reply.target_id=prior.source_id AND reply.channel='session'
                    WHERE prior.target_id=m.target_id AND prior.target_instance_id=m.target_instance_id
                        AND past.created_at>a.created_at AND reply.created_at<current_attempt.created_at)))
            SQL, [$pin['attempt'],$row['contact'],$row['instance'],$pin['message']])->fetchColumn()) {
            throw Fault::denied();
        }
        $access = new CurrentAccess($db);
        $owner = $access->current($row['owner']);
        $host = $access->current($row['host']);
        $session = $access->current($row['session']);
        $access->target($owner, $row['contact']);
        $access->target($session, $row['recipient']);
        if (!in_array(Operation::Enroll, $owner->operations, true) || !in_array(Operation::Send, $owner->operations, true)
            || !in_array(Operation::Send, $session->operations, true)
            || !in_array(Operation::Observe, $host->operations, true) || !in_array(Operation::Publish, $host->operations, true)
            || !in_array(Operation::Dispatch, $host->operations, true)) {
            throw Fault::denied();
        }
        if (!$apply) {
            return ['ready' => true];
        }
        $output = ['recipient' => $row['recipient']];
        foreach (['host', 'session'] as $name) {
            $output[$name] = 'sh_'.bin2hex(random_bytes(32));
            $db->run('UPDATE managed_credential SET fingerprint=? WHERE context_id=?',
                [hash('sha256', $output[$name]), $row[$name]]);
        }
        if ($completed || $queued || $active) {
            return $output;
        }
        $db->run(<<<'SQL'
            UPDATE contact_point SET capabilities=capabilities || '["turn.steer.v1","image.receive.v1","send.device.v1"]'::jsonb
            WHERE id=?
            SQL, [$row['contact']]);
        return $output;
    });
}

if (realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    require dirname(__DIR__).'/vendor/autoload.php';
    try {
        if (PHP_SAPI !== 'cli' || stream_isatty(STDOUT) || stream_isatty(STDIN)
            || !getenv('SOHUB_ENROLLMENT_DIR') || !in_array($argv[1] ?? '', ['check', 'apply'], true)) {
            throw Fault::denied();
        }
        $pin = json_decode(fgets(STDIN, 2048), true, 8, JSON_THROW_ON_ERROR);
        $db = new Database(new PDO(getenv('SOHUB_DSN'), getenv('PGUSER'), getenv('PGPASSWORD')));
        echo json_encode(refreshDriver($db, $pin, $argv[1] === 'apply'), JSON_THROW_ON_ERROR)."\n";
    } catch (Throwable) {
        fwrite(STDERR, "Driver handover refused.\n");
        exit(1);
    }
}
