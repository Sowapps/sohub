<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Infrastructure;

use PDO;
use Sowapps\SoHub\Infrastructure\Queue\Deliver;
use Symfony\Component\Messenger\MessageBusInterface;
use Sowapps\SoHub\Application\Access;
use Sowapps\SoHub\Application\Context;
use Sowapps\SoHub\Application\Link;
use Sowapps\SoHub\Application\Outcome;
use Sowapps\SoHub\Protocol\Fault;
use Sowapps\SoHub\Protocol\Operation;
use stdClass;
use Symfony\Component\Uid\Uuid;

final readonly class HostLink implements Link
{
    private const string DELIVERY = <<<'SQL'
        FROM delivery d
        JOIN message m ON m.id = d.message_id AND m.organization_id = d.organization_id
        JOIN message_audit audit ON audit.message_id = m.id
        JOIN host_binding h ON h.target_id = m.target_id AND h.organization_id = m.organization_id
        JOIN contact_point p ON p.id = h.target_id AND p.instance_id = h.instance_id
        JOIN membership member ON member.actor_id = p.actor_id AND member.organization_id = p.organization_id
        SQL;
    private const string BOUND = <<<'SQL'
        WHERE h.context_id = :context AND h.organization_id = :org AND h.revoked_at IS NULL
            AND m.target_instance_id = h.instance_id AND p.ended_at IS NULL AND member.enabled
            AND NOT EXISTS (SELECT 1 FROM device WHERE id = p.device_id AND revoked_at IS NOT NULL)
        SQL;
    private const string ASSIGNMENT = self::DELIVERY.' '.self::BOUND;

    // Each new top-level message can have a different conversation_id. Order the
    // originating device's stream to this exact instance, even across replies.
    // Include heads that have been claimed or deferred and have no work row.
    private const string PRECEDED = <<<'SQL'
        NOT EXISTS (
            SELECT 1 FROM message earlier JOIN delivery prior ON prior.message_id = earlier.id
            JOIN message_audit origin ON origin.message_id = earlier.id
            JOIN access_context owner ON owner.id = origin.context_id
            WHERE earlier.organization_id = m.organization_id AND earlier.source_id = m.source_id
                AND earlier.target_id = m.target_id AND earlier.target_instance_id = m.target_instance_id
                AND (earlier.created_at, earlier.id) < (m.created_at, m.id)
                -- An uncertain message is never sent again. A person can still pass over it for the next ones, a forced message does.
                AND (prior.state = 'recorded' OR (prior.state = 'unknown'
                    AND coalesce(earlier.requested_until, earlier.expires_at) > statement_timestamp()
                    AND m.forced_at IS NULL AND m.content->>'timing' IS DISTINCT FROM 'steer')) AND earlier.expires_at > statement_timestamp()
                AND (OWNER_ALIVE
                    OR EXISTS (SELECT 1 FROM delivery_attempt a WHERE a.delivery_id=prior.id
                        AND a.outcome IS NULL AND a.submit_before > statement_timestamp()))
        )
        SQL;

    public function __construct(private Database $db, private Access $access, private MessageBusInterface $bus,
        private \Sowapps\SoHub\Application\ReceptionSettings $reception) {}

    private static function first(): string
    {
        return str_replace('OWNER_ALIVE', CurrentAccess::alive('owner', 'earlier'), self::PRECEDED);
    }

    public static function authorizeImage(Database $db, Context $host, string $attempt, string $message): void
    {
        $row = $db->run('SELECT m.*, audit.context_id, audit.session_id, audit.delegation_id '
            .self::ASSIGNMENT.' AND m.id = :message AND EXISTS (
                SELECT 1 FROM delivery_attempt a WHERE a.delivery_id = d.id AND a.id = :attempt
                AND a.context_id = h.context_id AND a.instance_id = h.instance_id
                AND a.submit_before > clock_timestamp() AND a.outcome IS NULL FOR SHARE)
                FOR SHARE OF d, h, p, member, m',
            ['org' => $host->organization, 'context' => $host->id, 'message' => $message,
                'attempt' => $attempt])->fetch(PDO::FETCH_ASSOC);
        if (!$row || !in_array(Operation::Dispatch, $host->operations, true)) {
            throw Fault::hidden();
        }
        CurrentAccess::checkSender(new CurrentAccess($db), $row);
    }

    // Both text and photo reads require the original, successful handoff and
    // the same live outbound pair. An expired submission deadline is irrelevant.
    private static function delivered(Database $db, Context $host, string $message, ?string $attempt = null): array
    {
        if (!in_array(Operation::Original, $host->operations, true)) throw Fault::hidden();
        $params = ['org'=>$host->organization,'context'=>$host->id,'message'=>$message];
        if ($attempt !== null) {
            $match = "m.id=:message AND a.id=:attempt AND jsonb_exists(p.capabilities, 'image.receive.v1')";
            $params['attempt'] = $attempt;
        } else {
            $match = '((m.id=:message AND a.batch_head IS NULL) OR d.id IN (
                SELECT member_delivery FROM ('.SessionActivity::BATCH_MEMBERS.') b WHERE b.head_message=:message))';
        }
        $rows = $db->run(self::FIELDS.',
            a.id AS attempt_id, a.batch_position,
            (SELECT count(*) FROM delivery_attempt child WHERE child.batch_head=a.id) AS following '
            .self::DELIVERY.' JOIN delivery_attempt a ON a.delivery_id=d.id '.self::BOUND."
            AND a.organization_id=d.organization_id AND a.context_id=h.context_id AND a.instance_id=h.instance_id
            AND a.outcome='transmitted' AND d.state IN ('transmitted','received','read')
            AND m.channel IN ('web','phone') AND m.observed_as IS NULL
            AND m.withdrawn_at IS NULL
            AND NOT EXISTS (SELECT 1 FROM unavailable_session WHERE contact_id = p.id)
            AND jsonb_exists(p.capabilities, 'send.device.v1') AND $match
            ORDER BY a.batch_position NULLS FIRST FOR SHARE OF d,h,p,member,m,a",
            $params)->fetchAll(PDO::FETCH_ASSOC);
        $head = $rows[0] ?? null;
        if (!$head || $head['message_id'] !== $message
            || ($attempt === null && count($rows) !== $head['following'] + 1)) throw Fault::hidden();
        $recipient = SessionSharing::recipient($db,$host,$head['target_id'],$head['instance_id']);
        $access = new CurrentAccess($db);
        foreach ($rows as $row) {
            if ($row['source_id'] !== $recipient) throw Fault::hidden();
            CurrentAccess::checkSender($access,$row);
        }
        return $rows;
    }

    public static function authorizeOriginalImage(Database $db, Context $host, string $attempt, string $message): void
    {
        self::delivered($db,$host,$message,$attempt);
    }

    public function original(Context $host, stdClass $lookup): array
    {
        $rows = self::delivered($this->db,$host,$lookup->message_id);
        $head = $rows[0];
        if ($head['target_id'] !== $lookup->contact_point_id || $head['instance_id'] !== $lookup->instance) {
            throw Fault::hidden();
        }
        $messages = [];
        foreach ($rows as $row) {
            $messages[] = [
                'message_id'=>$row['message_id'], 'attempt_id'=>$row['attempt_id'], 'channel'=>$row['channel'],
                'content'=>json_decode($row['content'],flags:JSON_THROW_ON_ERROR),
            ] + $this->replyContext($host,$row);
        }
        return ['contact_point_id'=>$head['target_id'], 'instance'=>$head['instance_id'],
            'recipient_id'=>$head['source_id'], 'messages'=>$messages];
    }

    public function poll(Context $host, stdClass $filter): array
    {
        $cursor = new PageCursor($this->db, $host, Operation::Poll, $filter);
        $params = ['org' => $host->organization, 'context' => $host->id, 'size' => $cursor->limit + 1];
        $sql = <<<'SQL'
            SELECT d.id, d.revision, h.instance_id AS instance, p.id AS contact_point_id, m.id AS steer_message,
                (m.content->>'timing' = 'native' AND m.forced_at IS NULL) AS native_queue,
                -- A held guide joins the work running now, not only the one it was written for.
                CASE WHEN m.content->>'timing' = 'steer' OR m.forced_at IS NOT NULL
                    THEN to_char(clock_timestamp(), 'YYYY-MM-DD"T"HH24:MI:SS"Z"') END AS guide_at,
                -- Older relays need a finite upper bound for this dispatch request.
                to_char(least(m.expires_at, (SELECT expires_at FROM access_context WHERE id=h.context_id)),
                    'YYYY-MM-DD"T"HH24:MI:SS"Z"') AS expires_at
            SQL;
        $sql .= ' '.self::ASSIGNMENT.' '.<<<'SQL'
            AND d.state = 'recorded'
            AND NOT EXISTS (SELECT 1 FROM unavailable_session WHERE contact_id = p.id) AND m.expires_at > clock_timestamp()
            AND p.capabilities @> '["text.receive.v1"]'::jsonb
            AND NOT EXISTS (SELECT 1 FROM person_access WHERE actor_id = p.actor_id AND NOT usable)
            AND EXISTS (SELECT 1 FROM delivery_work q WHERE q.delivery_id = d.id)
            AND NOT EXISTS (SELECT 1 FROM access_context own JOIN managed_credential k ON k.context_id = own.id AND k.kind = 'session'
                WHERE own.source_id = p.id AND own.expires_at <= clock_timestamp() + interval '35 seconds')
            AND NOT EXISTS (
                SELECT 1 FROM delivery_attempt a WHERE a.delivery_id = d.id AND a.outcome IS DISTINCT FROM 'deferred'
            )
            AND EXISTS (
                SELECT 1 FROM access_context sender
                JOIN allowed_operation op ON op.context_id = sender.id
                JOIN allowed_contact g ON g.context_id = sender.id AND g.contact_id = m.target_id
                JOIN membership sm ON sm.organization_id = sender.organization_id AND sm.actor_id = sender.actor_id
                JOIN contact_point sp ON sp.id = sender.source_id AND sp.actor_id = sender.actor_id
                LEFT JOIN membership represented ON represented.organization_id = sender.organization_id
                    AND represented.actor_id = sender.represented_id
                LEFT JOIN device sd ON sd.id = sp.device_id
                WHERE sender.id = audit.context_id AND SENDER_ALIVE
                    AND (sender.channel IN ('web', 'phone') OR sender.expires_at > clock_timestamp() + interval '35 seconds')
                    AND NOT EXISTS (SELECT 1 FROM unavailable_session WHERE contact_id = sender.source_id)
                    AND sender.actor_id = m.actor_id AND sender.client_id = m.client_id AND sender.source_id = m.source_id
                    AND sender.represented_id IS NOT DISTINCT FROM m.represented_id
                    AND sender.session_id = audit.session_id AND sender.delegation_id IS NOT DISTINCT FROM audit.delegation_id
                    AND sender.channel = m.channel AND (sender.represented_id IS NULL OR represented.enabled)
                    AND NOT EXISTS (SELECT 1 FROM person_access pa
                        WHERE pa.actor_id IN (sender.actor_id, sender.represented_id) AND NOT pa.usable)
                    AND NOT EXISTS (SELECT 1 FROM host_binding b WHERE b.context_id = sender.id AND b.revoked_at IS NULL)
                    AND op.operation = m.operation AND op.major = m.major AND sm.enabled
                    AND sp.ended_at IS NULL AND sd.revoked_at IS NULL
            )
            SQL;
        $sql = str_replace('SENDER_ALIVE', CurrentAccess::alive('sender'), $sql).' AND '.self::first();
        if ($last = $cursor->after()) {
            $params['last'] = $last['last_id'];
            $sql .= ' AND d.id > :last';
        }
        $items = $this->db->run($sql.' ORDER BY d.id LIMIT :size', $params)->fetchAll(PDO::FETCH_ASSOC);
        $next = $cursor->finish($items);
        foreach ($items as $index => $item) {
            $items[$index]['batch_limit'] = 5;
            $items[$index]['batch_replies'] = true;
            $items[$index]['documents'] = true;
            if (!$item['native_queue']) unset($items[$index]['native_queue']);
            elseif (($filter->native_queue ?? null) !== $item['contact_point_id']) {
                // Older clients cannot interpret a native offer. Preserve head-of-line order.
                unset($items[$index]);
                continue;
            }
            if (($filter->hub_queue??null)!==$item['contact_point_id'] || $item['guide_at'] === null) unset($items[$index]['steer_message']);
            if ($item['guide_at'] === null) {
                unset($items[$index]['guide_at']);
            }
        }
        $items = array_values($items);
        // A previous client may already hold this input. Never open another attempt.
        if (!empty($filter->hub_queue)) {
            $queued = $this->db->run(<<<'SQL'
                SELECT m.id FROM host_binding b
                JOIN message m ON m.target_id=b.target_id AND m.target_instance_id=b.instance_id AND m.organization_id=b.organization_id
                JOIN delivery d ON d.message_id=m.id
                JOIN delivery_attempt a ON a.delivery_id=d.id AND a.context_id=b.context_id AND a.instance_id=b.instance_id
                WHERE b.organization_id=? AND b.context_id=? AND b.target_id=? AND b.revoked_at IS NULL
                    AND d.state='transmitted' AND d.queued_at IS NOT NULL AND d.started_at IS NULL AND d.withheld_at IS NULL
                    AND a.outcome='transmitted' AND a.batch_head IS NULL AND m.forced_at IS NOT NULL
                    AND m.channel IN ('web','phone') AND m.expires_at>statement_timestamp()
                ORDER BY m.created_at,m.id LIMIT 1
                SQL, [$host->organization,$host->id,$filter->hub_queue])->fetchColumn();
            if ($queued) $next['steer_message']=$queued;
        }
        if (isset($filter->reception) && ($policy = $this->reception->forHost($host, $filter->reception))) {
            $next['reception'] = $policy;
        }
        return ['items' => $items] + $next;
    }

    public function dispatch(Context $host, stdClass $write): Outcome
    {
        $input = $write->input;
        $row = $this->lockDelivery($host, $write);
        if ($row['instance_id'] !== $input->instance) {
            throw Fault::hidden();
        }
        CurrentAccess::checkSender($this->access, $row);
        $prior = $this->existing($host, $write, true);
        if ($prior) {
            return $this->status($row, $prior, $write);
        }
        // A text-only relay must never accept a document and silently drop its reference.
        if (isset(self::content($row)->documents) && !isset($input->documents)) throw self::stale();
        if (((self::content($row)->timing ?? null) === 'native') !== isset($input->native_queue)) {
            throw self::stale();
        }
        if (!$row['first_in_stream'] || $row['state'] !== 'recorded' || $row['revision'] !== $write->expected_revision
            || $this->db->run("SELECT 1 FROM delivery_attempt WHERE delivery_id = ? AND outcome IS DISTINCT FROM 'deferred'",
                [$row['id']])->fetchColumn()) {
            throw self::stale();
        }
        $this->deadline($write, $row['deadline']);
        // checkSender() has already accepted a browser whose sign-in ended after it sent this message.
        if (!$this->db->run(<<<'SQL'
            SELECT count(*) = 2 FROM access_context
            WHERE id IN (?, ?) AND revoked_at IS NULL
                AND (expires_at >= ?::timestamptz OR (id = ? AND channel IN ('web', 'phone')))
            SQL, [$host->id, $row['context_id'], $write->expires_at, $row['context_id']])->fetchColumn()) {
            throw Fault::denied();
        }
        // A host may outlive its registered session. Never grant a submission
        // window beyond the target session's actual authority.
        if ($this->db->run(<<<'SQL'
            SELECT 1 FROM access_context c JOIN managed_credential k ON k.context_id = c.id
            WHERE k.kind = 'session' AND c.source_id = ? AND (c.revoked_at IS NOT NULL OR c.expires_at < ?::timestamptz)
            SQL, [$row['target_id'], $write->expires_at])->fetchColumn()) {
            throw Fault::denied();
        }
        $following = $this->following($host, $write, $row);
        $result = $this->claim($host, $write, $row);
        // Only identify the directly paired human on request. The stored source,
        // sender context and registering device must agree. Text and quotes have no role.
        if (($input->paired_author ?? false) && in_array($row['channel'], ['web','phone'], true)
            && !$row['represented_id'] && !$row['delegation_id']) {
            $author = $this->db->run('SELECT p.id,p.name FROM contact_point p
                JOIN person_access a ON a.actor_id=p.actor_id AND a.usable
                WHERE p.id=:source AND p.actor_id=:actor AND p.organization_id=:org AND p.ended_at IS NULL
                    AND :target IN ('.CurrentAccess::GUIDANCE_TARGETS.')
                    AND NOT EXISTS (SELECT FROM managed_credential WHERE context_id=:sender) FOR SHARE OF p,a',
                ['source'=>$row['source_id'],'actor'=>$row['actor_id'],'org'=>$host->organization,
                 'target'=>$row['target_id'],'guide_source'=>$row['source_id'],'guide_actor'=>$row['actor_id'],
                 'sender'=>$row['context_id']])->fetch(PDO::FETCH_ASSOC);
            if ($author) $result['paired_author'] = $author;
        }
        foreach ($following as $index => $next) {
            $result['following'][] = $this->claim($host, $write, $next, $result['attempt_id'], $index + 1);
        }
        return new Outcome($result, $write->request_id, true);
    }

    private const string FIELDS = <<<'SQL'
            SELECT d.id, d.revision, d.state, d.message_id, m.source_id, m.target_id, m.channel, m.operation, m.major,
                m.content, m.forced_at, m.in_reply_to, m.conversation_id, m.actor_id, m.client_id, m.represented_id, audit.session_id, audit.delegation_id, m.created_at,
                h.instance_id, audit.context_id,
                CASE WHEN isfinite(m.expires_at) THEN to_char(m.expires_at, 'YYYY-MM-DD"T"HH24:MI:SS"Z"') END AS deadline
            SQL;

    private function following(Context $host, stdClass $write, array $first): array
    {
        $limit = $write->input->batch_limit ?? 1;
        if ($limit === 1 || !in_array($first['channel'], ['web','phone'], true)
            || $this->db->run('SELECT 1 FROM delivery_attempt WHERE delivery_id=?', [$first['id']])->fetchColumn()) {
            return [];
        }
        // Never skip an incompatible, unready, held or locked predecessor.
        $rows = $this->db->run(self::FIELDS.',
            EXISTS (SELECT 1 FROM delivery_work WHERE delivery_id=d.id) AS ready,
            EXISTS (SELECT 1 FROM delivery_attempt WHERE delivery_id=d.id) AS attempted '
            .self::ASSIGNMENT.<<<'SQL'

                AND m.source_id=:source AND m.target_id=:target
                AND (m.created_at,m.id) > (:created,:message)
                AND d.state IN ('recorded','unknown')
                ORDER BY m.created_at,m.id LIMIT :size FOR UPDATE OF d FOR SHARE OF m
            SQL, ['org'=>$host->organization,'context'=>$host->id,'source'=>$first['source_id'],
                'target'=>$first['target_id'],'created'=>$first['created_at'],'message'=>$first['message_id'],
                'size'=>$limit-1])->fetchAll(PDO::FETCH_ASSOC);
        $timing = self::content($first)->timing ?? null;
        $images = $bytes = 0;
        $following = [];
        foreach ([$first, ...$rows] as $i => $item) {
            $content = self::content($item);
            if (isset($content->documents) && !isset($write->input->documents)) break;
            $images += count($content->images ?? []) + count($content->documents ?? []);
            $bytes += strlen($content->text);
            if (($i && (!$item['ready'] || $item['attempted'])) || $item['state'] !== 'recorded'
                || $item['context_id'] !== $first['context_id'] || $item['channel'] !== $first['channel']
                || ($item['deadline'] !== null && $item['deadline'] < $write->expires_at)
                || ($content->timing ?? null) !== $timing
                || ($item['in_reply_to'] && !isset($write->input->batch_replies))
                || isset($content->form) || isset($content->answers)
                || preg_match('/\bgo\b/iu', $content->text) || $images > 4 || $bytes > 16384) {
                break;
            }
            if ($i) {
                CurrentAccess::checkSender($this->access, $item);
                $following[] = $item;
            }
        }
        return $following;
    }

    private function claim(Context $host, stdClass $write, array $row, ?string $head = null, ?int $position = null): array
    {
        if (!$this->db->run('DELETE FROM delivery_work WHERE delivery_id = ? RETURNING delivery_id',
            [$row['id']])->fetchColumn()) {
            throw Fault::unavailable();
        }
        $attempt = $this->db->insert(<<<'SQL'
            INSERT INTO delivery_attempt (id, organization_id, context_id, delivery_id, instance_id, request_id,
                request_expires_at, expected_revision, submit_before, batch_head, batch_position, batch_limit, batch_replies)
            VALUES (:id, :org, :host, :delivery, :instance, :request, :expires, :revision, :deadline, :head, :position, :batch, :replies)
            SQL, [
                'org' => $host->organization, 'host' => $host->id, 'delivery' => $row['id'],
                'instance' => $row['instance_id'], 'request' => $head ? (string) Uuid::v7() : $write->request_id,
                'head'=>$head,'position'=>$position,'batch'=>$head ? 1 : ($write->input->batch_limit ?? 1),
                'replies'=>(!$head && isset($write->input->batch_replies)) ? 'true' : 'false',
                'expires' => $write->expires_at, 'revision' => $row['revision'], 'deadline' => $write->expires_at,
            ]);
        $revision = $this->advance($row['id'], 'recorded');
        // Only this first response may contain actionable content.
        return [
            'id' => $row['id'], 'revision' => $revision, 'attempt_id' => $attempt,
            'instance' => $row['instance_id'], 'contact_point_id' => $row['target_id'],
            'message_id' => $row['message_id'], 'channel' => $row['channel'],
            'operation' => $row['operation'], 'version' => $row['major'],
            'submit_before' => $write->expires_at,
            'content' => self::content($row),
        ] + $this->replyContext($host, $row);
    }

    // Guidance changes delivery timing only. Preserve the accepted answer and its original text.
    private static function content(array $row): stdClass
    {
        $content = json_decode($row['content'], flags: JSON_THROW_ON_ERROR);
        if ($row['forced_at'] !== null) {
            $content->timing = 'steer';
        }
        return $content;
    }

    private function replyContext(Context $host, array $row): array
    {
        if (!$row['in_reply_to']) {
            return [];
        }
        // Only a previously delivered message from this exact peer pair. The
        // device supplies an ID, never a quote, a second target or an image.
        $parent = $this->db->run(<<<'SQL'
            SELECT m.*, a.context_id, a.delegation_id, a.session_id
            FROM message m JOIN message_audit a ON a.message_id=m.id
            JOIN delivery d ON d.message_id=m.id
            WHERE m.id=? AND m.organization_id=? AND m.conversation_id=?
                AND ((m.source_id=? AND m.target_id=?) OR (m.target_id=? AND m.source_id=?)) AND d.state IN ('transmitted','received','read')
                AND m.observed_as IS DISTINCT FROM 'local' FOR SHARE OF m,d
            SQL, [$row['in_reply_to'], $host->organization, $row['conversation_id'],
                $row['target_id'], $row['source_id'], $row['target_id'], $row['source_id']])->fetch(PDO::FETCH_ASSOC);
        $reference = ['id'=>$row['in_reply_to']];
        if ($parent) {
            try {
                CurrentAccess::checkSender($this->access, $parent);
                $text = json_decode($parent['content'], flags: JSON_THROW_ON_ERROR)->text;
                $text = trim(preg_replace('/[\s\p{C}\p{Z}]+/u', ' ', $text));
                if ($text !== '') {
                    $reference['excerpt'] = mb_substr($text, 0, 72).(mb_strlen($text) > 72 ? '…' : '');
                }
            } catch (Fault $error) {
                if (!in_array($error->status, [403,404,409], true)) {
                    throw $error;
                }
            }
        }
        return ['reply_context'=>$reference];
    }

    public function acknowledge(Context $host, stdClass $write): Outcome
    {
        $input = $write->input;
        $row = $this->lockDelivery($host, $write);
        $prior = $this->existing($host, $write, false);
        if ($prior) {
            return $this->status($row, $prior, $write);
        }
        $attempt = $this->db->run(<<<'SQL'
            SELECT id, outcome, submit_before > clock_timestamp() AS current
            FROM delivery_attempt
            WHERE id = ? AND context_id = ? AND delivery_id = ? AND instance_id = ? AND batch_head IS NULL FOR UPDATE
            SQL, [$input->attempt_id, $host->id, $row['id'], $row['instance_id']])->fetch(PDO::FETCH_ASSOC);
        if (!$attempt) {
            throw Fault::hidden();
        }
        $this->record($host, $write, $row, $attempt);
        $children = $this->db->run(<<<'SQL'
            SELECT d.id,d.revision,a.id AS attempt_id,a.outcome,a.submit_before > clock_timestamp() AS current,
                CASE WHEN isfinite(m.expires_at) THEN to_char(m.expires_at,'YYYY-MM-DD"T"HH24:MI:SS"Z"') END AS deadline
            FROM delivery_attempt a JOIN delivery d ON d.id=a.delivery_id JOIN message m ON m.id=d.message_id
            WHERE a.batch_head=? AND a.context_id=? AND a.instance_id=? AND a.organization_id=?
            ORDER BY a.batch_position FOR UPDATE OF d,a
            SQL, [$attempt['id'],$host->id,$row['instance_id'],$host->organization])->fetchAll(PDO::FETCH_ASSOC);
        foreach ($children as $child) {
            $proof = clone $write;
            $proof->request_id = (string) Uuid::v7();
            $proof->expected_revision = $child['revision'];
            $this->record($host, $proof, $child, ['id'=>$child['attempt_id']] + $child);
        }
        return $this->status($row, $attempt['id'], $write);
    }

    private function record(Context $host, stdClass $write, array &$row, array $attempt): void
    {
        $input = $write->input;
        // Late terminal evidence from the original executor cannot authorize another dispatch.
        $lateProof = in_array($input->evidence, ['transmitted','failed','deferred'], true) && $attempt['outcome'] === 'unknown';
        $late = $input->evidence === 'deferred' && ($lateProof || !$attempt['current']);
        if ($row['revision'] !== $write->expected_revision || ($attempt['outcome'] !== null && !$lateProof)) {
            throw self::stale();
        }
        $this->deadline($write);
        $this->db->run(<<<'SQL'
            INSERT INTO delivery_evidence (context_id, request_id, attempt_id, expected_revision, expires_at, evidence)
            VALUES (?, ?, ?, ?, ?, ?)
            SQL, [$host->id, $write->request_id, $attempt['id'], $row['revision'], $write->expires_at, $input->evidence]);
        // A late deferral proves that the client never had the text. The message returns to its place in the queue
        // while it is still expected, three times at most so that it can never hold the next ones for ever.
        $again = $late && ($row['deadline'] === null || strtotime($row['deadline']) > time()) && $this->db->run(<<<'SQL'
            SELECT count(*) FROM delivery_evidence e JOIN delivery_attempt a ON a.id = e.attempt_id
            WHERE a.delivery_id = ? AND e.evidence = 'deferred' AND (e.observed_at > a.submit_before
                OR EXISTS (SELECT 1 FROM delivery_evidence u WHERE u.attempt_id = a.id AND u.evidence = 'unknown'))
            SQL, [$row['id']])->fetchColumn() <= 3;
        $outcome = $late && !$again ? 'failed' : $input->evidence;
        $this->db->run('UPDATE delivery_attempt SET outcome = ? WHERE id = ?', [$outcome, $attempt['id']]);
        $row['state'] = $outcome === 'deferred' ? 'recorded' : $outcome;
        $row['revision'] = $this->advance($row['id'], $row['state']);
        if ($outcome === 'deferred') {
            $this->bus->dispatch(new Deliver($row['id']));
        }
    }

    private function lockDelivery(Context $host, stdClass $write): array
    {
        $this->db->run('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', [$host->id.$write->request_id]);
        $select = self::FIELDS;
        $row = $this->db->run($select.', '.self::first().' AS first_in_stream '.self::ASSIGNMENT.' AND d.id = :id FOR UPDATE OF d FOR SHARE OF h, p, member, m',
            ['org' => $host->organization, 'context' => $host->id, 'id' => $write->input->delivery_id])->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            throw Fault::hidden();
        }
        return $row;
    }

    private function existing(Context $host, stdClass $write, bool $dispatch): ?string
    {
        $seen = $this->db->run(<<<'SQL'
            SELECT id, delivery_id, expected_revision, request_expires_at AS deadline, NULL AS evidence, batch_limit, batch_replies
            FROM delivery_attempt WHERE context_id = ? AND request_id = ?
            UNION ALL
            SELECT a.id, a.delivery_id, e.expected_revision, e.expires_at, e.evidence, NULL, NULL
            FROM delivery_evidence e JOIN delivery_attempt a ON a.id = e.attempt_id
            WHERE e.context_id = ? AND e.request_id = ?
            SQL, [$host->id, $write->request_id, $host->id, $write->request_id])->fetch(PDO::FETCH_ASSOC);
        if (!$seen) {
            return null;
        }
        if ($dispatch !== ($seen['evidence'] === null) || $seen['delivery_id'] !== $write->input->delivery_id
            || ($dispatch && $seen['batch_limit'] !== ($write->input->batch_limit ?? 1))
            || ($dispatch && $seen['batch_replies'] !== isset($write->input->batch_replies))
            || $seen['expected_revision'] !== $write->expected_revision
            || strtotime($seen['deadline']) !== strtotime($write->expires_at)
            || (!$dispatch && ($seen['evidence'] !== $write->input->evidence || $seen['id'] !== $write->input->attempt_id))) {
            throw new Fault('request_conflict', 409, 'This request already has a different intent.');
        }
        return $seen['id'];
    }

    private function deadline(stdClass $write, ?string $parent = null): void
    {
        $now = (int) $this->db->run('SELECT floor(extract(epoch FROM clock_timestamp()))')->fetchColumn();
        $deadline = strtotime($write->expires_at);
        if ($deadline <= $now || ($parent && strtotime($parent) <= $now)) {
            throw new Fault('expired', 410, 'The delivery window has closed.');
        }
        if ($deadline > $now + 86400 || ($parent && $write->expires_at > $parent)) {
            throw Fault::invalid();
        }
    }

    private function advance(string $id, string $state): int
    {
        return $this->db->run(<<<'SQL'
            UPDATE delivery SET revision = revision + 1, state = ?, changed_at = clock_timestamp()
            WHERE id = ? RETURNING revision
            SQL, [$state, $id])->fetchColumn();
    }

    private function status(array $row, string $attempt, stdClass $write): Outcome
    {
        $state = $this->db->run('SELECT state FROM delivery_status WHERE id = ?', [$row['id']])->fetchColumn();
        return new Outcome([
            'id' => $row['id'], 'revision' => $row['revision'], 'attempt_id' => $attempt, 'state' => $state,
        ], $write->request_id);
    }

    private static function stale(): Fault
    {
        return new Fault('stale_revision', 409, 'Check the current delivery state.');
    }
}
