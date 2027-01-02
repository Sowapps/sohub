<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Infrastructure;

use PDO;
use Sowapps\SoHub\Infrastructure\Queue\Deliver;
use Symfony\Component\Messenger\MessageBusInterface;
use Sowapps\SoHub\Application\Access;
use Sowapps\SoHub\Application\Context;
use Sowapps\SoHub\Application\Mailbox;
use Sowapps\SoHub\Application\MessageLifetime;
use Sowapps\SoHub\Application\Outcome;
use Sowapps\SoHub\Protocol\Fault;
use Sowapps\SoHub\Protocol\Form;
use Sowapps\SoHub\Protocol\Operation;
use stdClass;

// All calls run inside the same transaction as the authorization check.
final readonly class DirectMessages implements Mailbox
{
    public function __construct(private Database $db, private Access $access, private MessageBusInterface $bus,
        private ImageStore $images) {}

    public function send(Context $caller, stdClass $write, bool $taskNotice = false): Outcome
    {
        return $this->record($caller, $write, taskNotice:$taskNotice);
    }

    public function record(Context $caller, stdClass $write, ?string $category = null, bool $silent = false,
        bool $taskNotice = false): Outcome
    {
        $input = $write->input;
        $assistantForm = $caller->channel === 'assistant' && in_array(Operation::Resolve,$caller->operations,true);
        if ($caller->channel === 'assistant') {
            $allowed = ['type','version','text'];
            if ($assistantForm) array_push($allowed,'form','parts','caption');
            if (array_diff(array_keys((array)$input->content),$allowed)) throw Fault::denied();
            foreach ($input->content->form ?? [] as $field) {
                if (isset($field->action) || $field->kind==='file') throw Fault::denied();
            }
        }
        $session = $category === null && $this->db->run(
            "SELECT 1 FROM managed_credential WHERE context_id = ? AND kind = 'session'", [$caller->id],
        )->fetchColumn();
        // Only a personal recipient can decide. An assistant can ask after separate consent.
        if ((isset($input->content->form) && !$session && !$assistantForm)
            || ((isset($input->content->actions) || isset($input->content->tree)) && !$session)
            || ((isset($input->content->answers) || isset($input->content->dictation) || isset($input->content->documents))
                && !in_array($caller->channel, ['web', 'phone'], true))) {
            throw Fault::denied();
        }
        if ($session && !isset($input->in_reply_to)) {
            $this->checkInitiative($caller, $input->target->id);
        }
        $request = $write->request_id;
        // Concurrent submissions for one intent must observe the committed
        // result before creating a conversation. The unique constraint is final.
        $this->db->run('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', [
            $caller->organization.$caller->source.$request,
        ]);
        $existing = $this->byRequest($caller, $request);
        if ($existing) {
            $this->access->target($caller, $existing['target_id']);
            if ($existing['observed_as'] !== $category || $existing['operation'] !== Operation::Send->operation() || $existing['major'] !== Operation::Send->major()
                || ($category === null && $existing['deadline'] !== $write->expires_at)
                || $existing['sender_deadline'] !== ($input->message_expires_at ?? null)
                || $existing['in_reply_to'] !== ($input->in_reply_to ?? null)
                || (isset($input->target) && $existing['target_id'] !== $input->target->id)
                || $input->content->type !== $existing['body']->type
                || $input->content->version !== $existing['body']->version
                || ($input->content->timing ?? null) !== ($existing['body']->timing ?? null)
                || ($input->content->dictation ?? null) !== ($existing['body']->dictation ?? null)
                || ($input->content->images ?? []) !== ($existing['body']->images ?? [])
                || Form::canon($input->content->documents ?? null) !== Form::canon($existing['body']->documents ?? null)
                || ($input->content->parts ?? null) !== ($existing['body']->parts ?? null)
                || ($input->content->caption ?? null) !== ($existing['body']->caption ?? null)
                || Form::canon($input->content->actions ?? null) !== Form::canon($existing['body']->actions ?? null)
                || Form::canon($input->content->tree ?? null) !== Form::canon($existing['body']->tree ?? null)
                || Form::canon($input->content->operation ?? null) !== Form::canon($existing['body']->operation ?? null)
                || Form::canon($input->content->form ?? null) !== Form::canon($existing['body']->form ?? null)
                || Form::canon($input->content->answers ?? null) !== Form::canon($existing['body']->answers ?? null)
                || $input->content->text !== $existing['body']->text) {
                throw new Fault('request_conflict', 409, 'This request already has a different intent.');
            }
            return new Outcome($this->receipt($existing), $request);
        }

        // A forced message never waits behind an ordinary one: those still waiting leave with it, in order. They are locked
        // before the parent, as a host dispatch does.
        $forced = new ForcedSeries($this->db);
        $waiting = [];
        if (($input->content->timing ?? null) === 'steer') {
            $peer = $input->target->id ?? $this->byId($caller, $input->in_reply_to);
            if (is_array($peer)) {
                $peer = $peer['source_id'] === $caller->source ? $peer['target_id'] : $peer['source_id'];
            }
            $waiting = $peer ? $forced->through($caller, $peer) : [];
        }
        $parent = null;
        if (isset($input->in_reply_to)) {
            $parent = $this->byId($caller, $input->in_reply_to, true);
            // People and sessions also continue one of their own messages. It goes to the same contact.
            $own = $parent && $parent['source_id'] === $caller->source;
            if (!$parent || (!$own && $parent['target_id'] !== $caller->source)
                || ($own && ($parent['observed_as'] !== null || isset($input->content->answers)))
                || !in_array($parent['state'], ['transmitted', 'received', 'read'], true)) {
                throw Fault::hidden();
            }
            $target = $own ? $parent['target_id'] : $parent['source_id'];
            if (isset($input->content->parts) && ($own || !in_array($parent['channel'], ['web','phone'], true)
                || $this->db->run('SELECT 1 FROM ('.SessionActivity::BATCH_MEMBERS.') b WHERE b.member_message=?',
                    [$parent['id']])->fetchColumn())) {
                // Only the native input's first ID correlates the automatic return.
                throw Fault::hidden();
            }
            if ($own && $session) {
                $this->checkInitiative($caller, $target);
            }
        } else {
            $target = $input->target->id;
        }
        $point = $this->access->target($caller, $target);
        if (!in_array('text.receive.v1', $point['capabilities'], true)) {
            throw new Fault('unsupported_capability', 409, 'The contact does not accept plain text.');
        }
        if (isset($input->content->timing) && (!in_array('turn.steer.v1', $point['capabilities'], true)
            || !CurrentAccess::canGuide($this->db, $caller, $target)
            || ($input->content->timing === 'native' && !CurrentAccess::nativeQueue($this->db, $target)))) {
            throw new Fault('unsupported_capability', 409, 'The requested send mode is unavailable for this sender or session.');
        }
        if (isset($input->content->answers)) {
            $form = $this->openForm($parent);
            // The terminal only reads text: it must be exactly the canonical rendering.
            if ($input->content->text !== Form::render($form, $input->content->answers)) {
                throw Fault::invalid();
            }
        }
        $action = $input->content->form[0]->action ?? null;
        $plan = $input->content->form[0]->plan ?? null;
        if ($plan || $action) {
            // Publishing a preview also retires a live decision on any device of this person.
            $this->lockDecisions($caller->source, $target);
            if ($action) $this->requireCurrentAction($caller->source, $target, $action, true);
        }
        if (isset($plan->preview)) $silent = true;
        $report = $input->content->operation ?? null;
        if ($report || ($plan && !isset($plan->preview)) || isset($form[0]->plan)) {
            if ($report && ($category !== null || $caller->source === $target || $caller->represented
                || $caller->delegation || (!$session && !in_array($caller->channel,['web','phone','mcp'],true)))) {
                throw Fault::denied();
            }
            $work = (new OperationHistory($this->db))->forWrite($caller,$target);
            if (($report->short ?? null)==='start') {
                if (!$session || !$parent || $own || !in_array($parent['channel'],['web','phone'],true)
                    || isset($parent['body']->answers) || isset($parent['body']->operation)
                    || $parent['observed_as']!==null) throw Fault::hidden();
                $work?->checkOpening();
                // The locked input may only be taken on once, even after another operation.
                if ($this->db->run("SELECT 1 FROM message WHERE in_reply_to=? AND source_id=?
                    AND content #>> '{operation,short}'='start'",[$parent['id'],$caller->source])->fetchColumn()) {
                    throw new Fault('operation_closed',409,'This input was already taken on.');
                }
            } elseif ($report && $parent) {
                if (!$work) throw Fault::hidden();
                $work->checkReport($caller->source,$session,$parent['id'],$report);
            } else {
                $work?->checkOpening();
                if ($report) \Sowapps\SoHub\Application\LotProgress::check($report, [], null);
            }
        }
        $this->checkDeadline($write->expires_at);
        $deadline = MessageLifetime::deadline($write, $taskNotice);
        if (isset($input->message_expires_at) && $this->db->run(
            'SELECT ?::timestamptz <= clock_timestamp()', [$deadline])->fetchColumn()) {
            throw new Fault('expired', 410, 'The message has expired.');
        }
        $conversation = $parent['conversation_id'] ?? $this->db->insert(
            'INSERT INTO conversation (id, organization_id) VALUES (:id, :org)',
            ['org' => $caller->organization],
        );
        $id = $this->db->insert(<<<'SQL'
            INSERT INTO message (id, organization_id, conversation_id, request_id, actor_id, represented_id,
                client_id, source_id, target_id, target_instance_id, in_reply_to, channel, operation, major, content,
                requested_until, message_expires_at, expires_at, observed_as, silent)
            VALUES (:id, :org, :conversation, :request, :actor, :represented, :client, :source, :target, :instance,
                :parent, :channel, :operation, :major, :content, :requested, :choice, :expires, :category, :silent)
            SQL, [
                'category' => $category, 'silent' => $silent ? 'true' : 'false',
                'instance' => $point['instance_id'], 'org' => $caller->organization, 'conversation' => $conversation, 'request' => $request,
                'actor' => $caller->actor, 'represented' => $caller->represented, 'client' => $caller->client,
                'source' => $caller->source, 'target' => $target, 'parent' => $parent['id'] ?? null,
                'channel' => $caller->channel, 'operation' => Operation::Send->operation(), 'major' => Operation::Send->major(),
                'content' => json_encode($input->content, JSON_THROW_ON_ERROR), 'requested' => $write->expires_at,
                'choice' => $input->message_expires_at ?? null, 'expires' => $deadline ?? 'infinity',
            ]);
        if (isset($input->content->answers)) {
            FormFiles::claim($this->db, $caller, $target, $point['instance_id'], $form, $input->content->answers, $id);
            $this->db->run("DELETE FROM form_draft WHERE resource_type='message' AND resource_id=?", [$parent['id']]);
        }
        if (isset($input->content->documents)) {
            FormFiles::claimDocuments($this->db,$caller,$target,$point['instance_id'],$input->content->documents,$id);
        }
        foreach ($input->content->images ?? [] as $image) {
            if (isset($input->content->parts)) {
                if (!$session || !$parent || $own) throw Fault::hidden();
                $this->images->reference($caller, $target, $image, $parent['id']);
            } else {
                $this->images->bind($caller, $point, $target, $image, $id);
            }
        }
        $delivery = $this->db->insert(
            'INSERT INTO delivery (id, organization_id, message_id) VALUES (:id, :org, :message)',
            ['org' => $caller->organization, 'message' => $id],
        );
        $this->db->run(<<<'SQL'
            INSERT INTO message_audit (organization_id, message_id, context_id, session_id, delegation_id)
            VALUES (?, ?, ?, ?, ?)
            SQL, [$caller->organization, $id, $caller->id, $caller->session, $caller->delegation]);
        $this->bus->dispatch(new Deliver($delivery));
        $forced->force($waiting);
        if ($parent && !$own && $parent['state'] === 'transmitted') {
            $this->db->run(<<<'SQL'
                UPDATE delivery SET state = 'received', revision = revision + 1, changed_at = clock_timestamp()
                WHERE organization_id = ? AND message_id = ?
                SQL, [$caller->organization, $parent['id']]);
        }
        if ($session && $parent && !$own) {
            // The one native reply proves receipt of all inputs in the same handoff.
            $members = SessionActivity::BATCH_MEMBERS;
            $this->db->run(<<<SQL
                UPDATE delivery d SET state='received', revision=d.revision+1, changed_at=clock_timestamp()
                FROM ($members) b WHERE b.head_delivery=? AND b.organization_id=?
                    AND b.member_delivery=d.id AND d.state='transmitted'
                SQL, [$parent['delivery_id'], $caller->organization]);
        }
        return new Outcome($this->receipt($this->byId($caller, $id)), $request, true);
    }

    // Only a new, explicitly enabled binding can initiate a message.
    // Resolve the original receiving device again for every call and retry.
    private function checkInitiative(Context $caller, string $target): void
    {
        $recipient = $this->db->run(<<<'SQL'
            SELECT owner.id FROM managed_credential k
            JOIN host_binding b ON b.context_id=k.issuer_id AND b.target_id=? AND b.revoked_at IS NULL
            JOIN contact_point p ON p.id=b.target_id AND p.instance_id=b.instance_id
            JOIN managed_credential h ON h.context_id=b.context_id AND h.kind='host'
            JOIN access_context owner ON owner.id=h.issuer_id
            JOIN allowed_contact g ON g.context_id=owner.id AND g.contact_id=b.target_id
            WHERE k.context_id=? AND k.kind='session' AND p.capabilities @> '["send.device.v1"]'::jsonb
                AND owner.revoked_at IS NULL FOR SHARE
            SQL, [$caller->source, $caller->id])->fetchColumn();
        if (!$recipient || $this->access->current(SessionWindow::viewer($this->db, $recipient, $caller->source))->source !== $target) {
            throw Fault::denied();
        }
    }

    private function checkDeadline(string $deadline): void
    {
        $seconds = $this->db->run('SELECT EXTRACT(epoch FROM (?::timestamptz - clock_timestamp()))', [$deadline])->fetchColumn();
        if ($seconds <= 0) throw new Fault('expired', 410, 'The request has expired.');
        if ($seconds > 86400) throw Fault::invalid();
    }

    public function resolve(Context $caller, stdClass $write): Outcome
    {
        $input = $write->input;
        $request = $write->request_id;
        $this->db->run('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', [$caller->source.$request]);
        // The same delivery lock protects answers, even when the phone still has an old page open.
        $parent = $this->byId($caller, $input->message_id, true);
        if (!$parent || $parent['source_id'] !== $caller->source || $parent['observed_as'] !== null
            || !isset($parent['body']->form)) {
            throw Fault::hidden();
        }
        $this->access->target($caller, $parent['target_id']);
        if (!in_array(Operation::Send, $caller->operations, true)) throw Fault::denied();
        if (!$parent['in_reply_to'] && $caller->channel!=='assistant') $this->checkInitiative($caller, $parent['target_id']);
        $result = ['id' => $parent['id'], 'resolution' => $input->resolution];
        $old = $this->db->run(<<<'SQL'
            SELECT message_id = ? AND resolution = ? AND expires_at = ?::timestamptz AS identical
            FROM form_resolution WHERE source_id = ? AND request_id = ?
            SQL, [$parent['id'], $input->resolution, $write->expires_at, $caller->source, $request])->fetch(PDO::FETCH_ASSOC);
        if ($old) {
            if (!$old['identical']) throw new Fault('request_conflict', 409, 'This request already has a different intent.');
            return new Outcome($result, $request);
        }
        if (!in_array($parent['state'], ['recorded','transmitted','received','read'], true)) throw Fault::hidden();
        $this->openForm($parent);
        $this->checkDeadline($write->expires_at);
        $this->db->run(<<<'SQL'
            INSERT INTO form_resolution (message_id, organization_id, source_id, request_id, expires_at, resolution)
            VALUES (?, ?, ?, ?, ?, ?)
            SQL, [$parent['id'], $caller->organization, $caller->source, $request, $write->expires_at, $input->resolution]);
        return new Outcome($result, $request, true);
    }

    // Both answering and resolving read the current state after acquiring the parent delivery lock.
    public function draftTarget(Context $caller, string $id): array
    {
        if (!$caller->canChooseTiming() || !in_array(Operation::History, $caller->operations, true)) throw Fault::hidden();
        $parent = $this->byId($caller, $id, true);
        if (!$parent || $parent['target_id'] !== $caller->source
            || !in_array($parent['state'], ['transmitted', 'received', 'read'], true)) throw Fault::hidden();
        $this->access->target($caller, $parent['source_id']);
        $form = $this->openForm($parent);
        if (isset($form[0]->plan) || isset($form[0]->action)) array_shift($form);
        if (!$form) throw Fault::hidden();
        return [$form, $parent['expires_at']];
    }

    private function openForm(array $parent): array
    {
        $form = $parent['body']->form ?? null;
        if (!is_array($form)) {
            // Not a question, or erased.
            throw Fault::hidden();
        }
        if ($parent['channel']==='assistant' && !$this->db->run(
            'SELECT 1 FROM assistant_channel WHERE contact_id=? AND forms_allowed FOR SHARE',
            [$parent['source_id']])->fetchColumn()) throw new Fault('interaction_closed',409,'Permission withdrawn.');
        if ($parent['answered_by'] !== null) {
            throw new Fault('already_answered', 409, 'This question already has an answer.');
        }
        if (isset($form[0]->plan->preview) || $parent['resolution'] !== null) {
            throw new Fault('interaction_closed', 409, 'The sender has closed this question.');
        }
        $action = $form[0]->action ?? null;
        $plan = $form[0]->plan ?? null;
        if ($plan || $action) $this->lockDecisions($parent['source_id'], $parent['target_id']);
        if ($action) $this->requireCurrentAction($parent['source_id'], $parent['target_id'], $action, false);
        if ($this->db->run('SELECT ?::timestamptz <= clock_timestamp()', [$parent['expires_at']])->fetchColumn()) {
            throw new Fault('expired', 410, 'The question is closed.');
        }
        // Only a newer card for the same plan replaces this approval. The person can keep writing meanwhile.
        if ($plan) {
            if ($form[0]->label !== 'Plan '.$plan->key.' · version '.$plan->version) throw Fault::invalid();
        }
        // A publication may have committed while this answer waited for the decision lock.
        if ($plan && $this->db->run('SELECT '.InteractionState::SUPERSEDED.' FROM message m WHERE m.id=?',
            [$parent['id']])->fetchColumn()) {
            throw new Fault('plan_set_aside', 409, 'A newer version replaces this approval request.');
        }
        return $form;
    }

    // The request-id replay check has already handled an exact retry. A new
    // publication must advance the revision, even if the previous one expired.
    private function requireCurrentAction(string $session, string $person, stdClass $action, bool $publishing): void
    {
        $latest = $this->db->run(<<<'SQL'
            SELECT max((m.content #>> '{form,0,action,version}')::int)
            FROM message m JOIN contact_point recipient ON recipient.id=m.target_id
            JOIN contact_point owner ON owner.id=? AND owner.actor_id=recipient.actor_id
            WHERE m.source_id=? AND m.content #>> '{form,0,action,key}'=?
            SQL, [$person, $session, $action->key])->fetchColumn();
        if ($publishing ? $action->version <= (int) $latest : $action->version !== (int) $latest) {
            throw new Fault('action_set_aside', 409, 'This action revision is no longer available.');
        }
    }

    private function lockDecisions(string $session, string $person): void
    {
        // One lock for all the devices of this person: a revision can reach another one than the first card.
        $this->db->run('SELECT pg_advisory_xact_lock(hashtextextended(? || actor_id::text, 1)) FROM contact_point WHERE id = ?', [$session, $person]);
    }

    public function react(Context $caller, stdClass $write): Outcome
    {
        return (new MessageReactions($this->db, $this->access))->replace($caller, $write);
    }

    public function reactions(Context $caller, stdClass $lookup): array
    {
        return (new MessageReactions($this->db, $this->access))->read($caller, $lookup->message_id);
    }

    private function reactionViews(Context $caller, array $rows): array
    {
        // A delivery may have advanced since the page was selected. Never
        // attach a reaction to a row that was still pending on this page.
        $visible = array_filter($rows, static fn (array $row) => in_array($row['state'], ['transmitted','received','read'], true));
        return (new MessageReactions($this->db, $this->access))->project($caller, array_column($visible, 'id'));
    }

    public function history(Context $caller, stdClass $filter): array
    {
        $cursor = new PageCursor($this->db, $caller, Operation::History, $filter);
        $window = [];
        if (SessionWindow::requested($caller, $filter)) {
            if (!isset($filter->contact_point_id)) {
                throw Fault::invalid();
            }
            $window = SessionWindow::describe($this->db, $caller, $filter->contact_point_id);
        }
        // Keep bodies and search matches out of a pending recipient's view.
        $continuous = $window && ($filter->sessions ?? null) === 'continuous';
        $family = $continuous ? 'family AS ('.SessionWindow::continuous().'), ' : '';
        // A closed address cannot become writable again. Name the live peer
        // only for an unambiguous continuous thread in this authenticated view.
        if ($continuous && isset($window['archived_at'])
            && in_array(Operation::Contacts,$caller->operations,true)) {
            $head = $this->db->run('WITH family AS ('.SessionWindow::continuous().') '.<<<'SQL'
                SELECT live.contact FROM family past JOIN family live ON live.contact=past.head
                WHERE past.contact=:peer AND past.closed IS NOT NULL AND live.closed IS NULL
                SQL, ['context'=>$caller->id,'actor'=>$caller->actor,'source'=>$caller->source,
                    'organization'=>$caller->organization,'peer'=>$filter->contact_point_id])->fetchColumn();
            if ($head) $window['successor_id'] = $head;
        }
        $archive = $continuous
            ? 'EXISTS (SELECT 1 FROM family WHERE head=:peer AND contact=p.id AND closed IS NOT NULL)'
            : ':archived::boolean';
        $stamp = $continuous
            ? '(SELECT string_agg(contact::text, \',\' ORDER BY contact) FROM family WHERE head=:peer)'
            : 'NULL';
        // The newest N rows can only come from the newest N in each
        // direction of each segment. Apply the cursor before those limits.
        // All visibility rules still run on the resulting keys. Filtered
        // searches need their own predicates before any limit.
        $candidates = '';
        $source = 'message m';
        $last = $cursor->after();
        $boundary = $last ? ' AND (coalesce(m.history_at,m.created_at), m.id) < (:time, :last)' : '';
        if ($continuous && !isset($filter->message_id) && !isset($filter->conversation_id)
            && !isset($filter->category) && ($filter->query ?? '') === '') {
            $candidates = <<<SQL
                , candidates AS MATERIALIZED (
                    SELECT DISTINCT recent.id
                    FROM (SELECT :peer::uuid AS contact UNION
                        SELECT contact FROM family WHERE head=:peer AND closed IS NOT NULL) peers
                    CROSS JOIN LATERAL (
                        VALUES (:source::uuid,peers.contact), (peers.contact,:source::uuid)
                    ) pair(sender,recipient)
                    CROSS JOIN LATERAL (
                        SELECT m.id FROM message m
                        WHERE m.organization_id=:org AND m.source_id=pair.sender AND m.target_id=pair.recipient
                            $boundary
                            AND EXISTS (SELECT FROM delivery e WHERE e.organization_id=:org AND e.message_id=m.id)
                        ORDER BY coalesce(m.history_at,m.created_at) DESC, m.id DESC LIMIT :size
                    ) recent
                )
                SQL;
            $source = 'candidates k JOIN message m ON m.id=k.id';
        }
        $members = SessionActivity::BATCH_MEMBERS;
        $retry = in_array($caller->channel,['web','phone'],true) && in_array(Operation::Inbox, $caller->operations, true)
            && in_array(Operation::Receive, $caller->operations, true) ? PendingReceipt::retryHint() : 'false';
        $superseded = InteractionState::SUPERSEDED;
        $sql = <<<SQL
            WITH {$family}scope AS (SELECT CAST(:source AS uuid) AS source) $candidates
            SELECT $stamp AS segments, m.id, m.revision, m.conversation_id, m.in_reply_to, coalesce(m.history_at,m.created_at) AS created_at,
                to_char(m.created_at, 'YYYY-MM-DD"T"HH24:MI:SS"Z"') AS accepted,
                to_char(coalesce(m.requested_until, m.expires_at), 'YYYY-MM-DD"T"HH24:MI:SS"Z"') AS deadline,
                to_char(m.message_expires_at, 'YYYY-MM-DD"T"HH24:MI:SS"Z"') AS sender_deadline,
                d.id AS delivery_id, d.revision AS delivery_revision, d.state,
                p.id AS peer, m.channel, m.observed_as,
                CASE WHEN m.source_id=s.source AND d.state IN ('recorded','transmitted') AND proof.started_at IS NULL
                    AND proof.withheld_at IS NULL THEN (SELECT a.steer_reason FROM session_activity a
                     WHERE a.contact_id=m.target_id AND a.instance_id=m.target_instance_id AND a.steer_blocked_message=m.id
                        AND a.observed_at>statement_timestamp()-interval '15 seconds') END AS steer_reason,
                to_char(proof.queued_at, 'YYYY-MM-DD"T"HH24:MI:SS"Z"') AS queued_at,
                to_char(proof.referenced_at, 'YYYY-MM-DD"T"HH24:MI:SS"Z"') AS referenced_at,
                to_char(proof.retrieved_at, 'YYYY-MM-DD"T"HH24:MI:SS"Z"') AS retrieved_at,
                CASE WHEN m.source_id=s.source AND proof.referenced_at IS NOT NULL THEN (
                    SELECT b.head_message FROM ($members) b WHERE b.member_delivery=d.id
                ) END AS group_reference,
                to_char(proof.withheld_at, 'YYYY-MM-DD"T"HH24:MI:SS"Z"') AS withheld_at,
                to_char(proof.started_at, 'YYYY-MM-DD"T"HH24:MI:SS"Z"') AS started_at,
                to_char(m.withdrawn_at, 'YYYY-MM-DD"T"HH24:MI:SS"Z"') AS withdrawn_at,
                to_char(m.forced_at, 'YYYY-MM-DD"T"HH24:MI:SS"Z"') AS forced_at,
                to_char(m.history_at, 'YYYY-MM-DD"T"HH24:MI:SS"Z"') AS placed_at,
                (m.source_id=s.source AND m.observed_as IS NULL AND d.state IN ('received','read')
                    AND EXISTS (SELECT FROM message r JOIN delivery reply ON reply.message_id=r.id
                        WHERE r.in_reply_to=m.id AND reply.state IN ('received','read')
                        AND r.source_id=m.target_id AND r.target_id=s.source AND r.channel='session')) AS answered,
                CASE WHEN m.source_id=s.source AND m.channel IN ('web','phone')
                    AND d.state IN ('received','read') THEN EXISTS (
                        SELECT FROM ($members) b
                        JOIN message r ON r.in_reply_to=b.head_message AND r.organization_id=b.organization_id
                            AND r.source_id=b.target_id AND r.target_id=b.source_id AND r.channel='session'
                        JOIN delivery reply ON reply.message_id=r.id AND reply.state IN ('received','read')
                        WHERE b.member_delivery=d.id
                    ) END AS batch_answered,
                CASE WHEN m.channel='session' AND m.in_reply_to IS NOT NULL
                    AND (m.source_id=s.source OR d.state IN ('transmitted','received','read')) THEN (
                        SELECT json_agg(b.member_message ORDER BY b.batch_position) FROM ($members) b
                        WHERE b.head_message=m.in_reply_to AND b.organization_id=m.organization_id
                            AND b.source_id=m.target_id AND b.target_id=m.source_id
                    ) END AS followers,
                (SELECT to_char(e.observed_at, 'YYYY-MM-DD"T"HH24:MI:SS"Z"')
                    FROM delivery_attempt a JOIN delivery_evidence e ON e.attempt_id=a.id
                    WHERE a.delivery_id=d.id AND e.evidence='transmitted' LIMIT 1) AS transmitted_at,
                (SELECT to_char(actual.changed_at, 'YYYY-MM-DD"T"HH24:MI:SS"Z"')
                    FROM delivery actual WHERE actual.id=d.id AND actual.state='received') AS received_at,
                CASE WHEN m.source_id=s.source AND m.channel='web' THEN m.request_id END AS original_request_id,
                CASE WHEN jsonb_exists(m.content, 'form') THEN to_char(m.expires_at, 'YYYY-MM-DD"T"HH24:MI:SS"Z"') END AS question_until,
                (SELECT a.id FROM message a WHERE a.in_reply_to = m.id AND jsonb_exists(a.content, 'answers')) AS answered_by,
                CASE WHEN jsonb_exists(m.content, 'form') THEN
                    (SELECT r.resolution FROM form_resolution r WHERE r.message_id = m.id) END AS resolution,
                $superseded AS superseded,
                ($retry) AS recoverable,
                (m.target_id=s.source AND m.channel IN ('session','assistant') AND d.state='received'
                    AND EXISTS (SELECT 1 FROM delivery actual WHERE actual.id=d.id
                        AND actual.changed_at>=m.expires_at)) AS recovered,
                (m.target_id=s.source AND proof.unopened) AS unopened,
                CASE WHEN m.source_id = s.source THEN 'outgoing' ELSE 'incoming' END AS direction,
                (SELECT json_build_object('id',t.id,'title',t.data->>'title','version',t.version,'state',n.state,
                    'expires_at',to_char(t.expires_at,'YYYY-MM-DD"T"HH24:MI:SS"Z"'))
                    FROM agent_task_notice n JOIN agent_task t ON t.id=n.task_id
                    WHERE n.message_id=m.id AND t.source_id=s.source AND t.organization_id=m.organization_id) AS task,
                CASE WHEN m.source_id = s.source OR d.state IN ('transmitted','received','read')
                    THEN m.content END AS body
            FROM $source CROSS JOIN scope s
            JOIN delivery_status d ON d.message_id = m.id AND d.organization_id = m.organization_id
            JOIN delivery proof ON proof.id=d.id
            JOIN contact_point p ON p.organization_id = m.organization_id
                AND p.id = CASE WHEN m.source_id = s.source THEN m.target_id ELSE m.source_id END
            JOIN allowed_contact a ON a.contact_id = p.id AND a.context_id = :context
            JOIN membership member ON member.organization_id = p.organization_id AND member.actor_id = p.actor_id
            LEFT JOIN device host ON host.id = p.device_id
            WHERE m.organization_id = :org AND (m.source_id = s.source OR m.target_id = s.source)
                AND member.enabled AND host.revoked_at IS NULL
                AND ($archive OR (p.ended_at IS NULL
                    AND NOT EXISTS (SELECT 1 FROM unavailable_session WHERE contact_id = p.id)))
                AND NOT EXISTS (SELECT 1 FROM person_access WHERE actor_id = p.actor_id AND NOT usable)
            SQL;
        $params = ['org' => $caller->organization, 'source' => $caller->source,
            'context' => $caller->id, 'size' => $cursor->limit + 1];
        if ($continuous) {
            $params += ['actor'=>$caller->actor, 'organization'=>$caller->organization, 'peer'=>$filter->contact_point_id];
            $sql .= ' AND (p.id=:peer OR p.id IN (SELECT contact FROM family WHERE head=:peer AND closed IS NOT NULL))';
        } else {
            $params['archived'] = isset($window['archived_at']) ? 'true' : 'false';
            if (isset($filter->contact_point_id)) {
                $params['peer'] = $filter->contact_point_id;
                $sql .= ' AND p.id = :peer';
            }
        }
        if (isset($filter->conversation_id)) {
            $params['conversation'] = $filter->conversation_id;
            $sql .= ' AND m.conversation_id = :conversation';
        }
        // Filtering on private fields must not reveal that a hidden body matched.
        if (isset($filter->message_id)) {
            $params['message'] = $filter->message_id;
            $sql .= ' AND m.id = :message';
        }
        if (isset($filter->category) || ($filter->query ?? '') !== '') {
            $sql .= " AND (m.source_id = s.source OR d.state IN ('transmitted','received','read'))";
        }
        if (($filter->query ?? '') !== '') {
            $params['query'] = $filter->query;
            $sql .= " AND (strpos(lower(m.content->>'text'), lower(:query)) > 0 OR EXISTS (
                SELECT FROM jsonb_array_elements(m.content #> '{actions,items}') link
                WHERE strpos(lower(link->>'label'), lower(:query)) > 0))";
        }
        if (isset($filter->category)) {
            $sql .= match ($filter->category) {
                // Answers link back via answered_by. Keep the question, even after its decision deadline.
                'interactions' => " AND (jsonb_exists(m.content, 'form') OR jsonb_exists(m.content, 'actions')
                    OR EXISTS (SELECT 1 FROM agent_task_notice n WHERE n.message_id=m.id))",
                // Match ImageStore::authorized. An archived transcript grants no ticket for its images.
                'media' => <<<'SQL'
                     AND m.source_id=s.source AND p.ended_at IS NULL
                     AND NOT EXISTS (SELECT 1 FROM unavailable_session WHERE contact_id=p.id)
                     AND jsonb_exists(m.content, 'images')
                     AND EXISTS (SELECT 1 FROM message_image i
                         WHERE i.message_id=m.id AND i.organization_id=m.organization_id
                         AND i.source_id=s.source AND i.target_id=p.id AND jsonb_exists(m.content->'images', i.id::text))
                    SQL,
            };
        }
        if ($last) {
            $params['time'] = $last['last_at'];
            $params['last'] = $last['last_id'];
            $sql .= $boundary;
        }
        $sql .= ' ORDER BY coalesce(m.history_at,m.created_at) DESC, m.id DESC LIMIT :size';
        $rows = $this->db->run($sql, $params)->fetchAll(PDO::FETCH_ASSOC);
        $size = $caller->channel === 'assistant' ? AssistantPage::count(array_column($rows, 'body')) : null;
        $next = $cursor->finish($rows, $size);
        if ($continuous && isset($rows[0]['segments'])) {
            $window['history_scope'] = hash('sha256',$rows[0]['segments']);
        }
        $reactions = $this->reactionViews($caller, $rows);
        $items = [];
        foreach ($rows as $row) {
            $item = $this->receipt($row) + [
                'direction' => $row['direction'], 'contact_point_id' => $row['peer'], 'created_at' => $row['accepted'],
            ];
            if ($caller->channel === 'web' && isset($row['original_request_id'])) {
                $item['original_request_id'] = $row['original_request_id'];
            }
            if (isset($row['steer_reason'])) $item['steer_reason']=$row['steer_reason'];
            if ($row['answered'] || $row['batch_answered']) $item['answered'] = true;
            if (isset($row['group_reference'])) $item['group_reference']=$row['group_reference'];
            foreach (['transmitted_at','queued_at','referenced_at','retrieved_at','started_at','withheld_at','withdrawn_at','forced_at','placed_at','received_at'] as $timestamp) {
                if (isset($row[$timestamp])) $item[$timestamp] = $row[$timestamp];
            }
            if ($row['unopened']) $item['unopened'] = true;
            if ($row['recoverable']) $item['recoverable'] = true;
            if ($row['recovered']) {
                $item['recovered'] = true;
            }
            if ($row['body'] !== null) {
                $item['content'] = json_decode($row['body'], flags: JSON_THROW_ON_ERROR);
                if (isset($reactions[$row['id']])) $item['reactions'] = $reactions[$row['id']];
                if ($row['task'] && in_array(Operation::Actions,$caller->operations,true)) {
                    $item['task'] = json_decode($row['task'],flags:JSON_THROW_ON_ERROR);
                }
                if ($row['superseded']) $item['superseded'] = true;
                $item['channel'] = $row['channel'];
                if (isset($row['followers'])) {
                    $item['reply_sources'] = [$row['in_reply_to'], ...json_decode($row['followers'], true, flags: JSON_THROW_ON_ERROR)];
                }
                if ($row['observed_as']) {
                    $item['observed_as'] = $row['observed_as'];
                }
                $item += $this->questionView($row, $item['content']);
            }
            $items[] = $item;
        }
        if (isset($filter->contact_point_id)) {
            $window += (new OperationHistory($this->db))->summary($caller,$filter->contact_point_id);
        }
        return ['items' => $items] + $next + $window;
    }

    public function get(Context $caller, stdClass $lookup): array
    {
        $row = isset($lookup->message_id)
            ? $this->byId($caller, $lookup->message_id)
            : $this->byRequest($caller, $lookup->original_request_id);
        if (!$row) {
            throw Fault::hidden();
        }
        $sender = $caller->source === $row['source_id'];
        $this->access->target($caller, $sender ? $row['target_id'] : $row['source_id']);
        $view = $this->receipt($row);
        if ($sender || in_array($row['state'], ['transmitted', 'received', 'read'], true)) {
            $view['content'] = $row['body'];
            $reactions = $this->reactionViews($caller, [$row]);
            if (isset($reactions[$row['id']])) $view['reactions'] = $reactions[$row['id']];
            $view['channel'] = $row['channel'];
            if ($row['observed_as']) {
                $view['observed_as'] = $row['observed_as'];
            }
            $view += $this->questionView($row, $view['content']);
        }
        return $view;
    }

    private function questionView(array $row, stdClass $body): array
    {
        // Clients predating preview understand closure or at least an elapsed deadline.
        // Project both without manufacturing an answer or a sender resolution.
        if (isset($body->form[0]->plan->preview)) {
            return ['resolution'=>'closed', 'question_until'=>$row['accepted']];
        }
        $view = [];
        if ($row['question_until'] !== null) {
            $view['question_until'] = $row['question_until'];
            if ($row['answered_by'] !== null) {
                $view['answered_by'] = $row['answered_by'];
            }
            if ($row['resolution'] !== null) $view['resolution'] = $row['resolution'];
        }
        return $view;
    }

    private function byRequest(Context $caller, string $key): ?array
    {
        return $this->find(<<<'SQL'
            m.organization_id = ? AND m.actor_id = ? AND m.represented_id IS NOT DISTINCT FROM ?::uuid
            AND m.client_id = ? AND m.source_id = ? AND m.request_id = ?
            SQL, [$caller->organization, $caller->actor, $caller->represented, $caller->client, $caller->source, $key]);
    }

    private function byId(Context $caller, string $id, bool $lock = false): ?array
    {
        return $this->find(
            'm.organization_id = ? AND m.id = ? AND (m.source_id = ? OR m.target_id = ?)',
            [$caller->organization, $id, $caller->source, $caller->source],
            $lock,
        );
    }

    private function find(string $where, array $params, bool $lock = false): ?array
    {
        $query = <<<'SQL'
            SELECT m.*, to_char(m.created_at, 'YYYY-MM-DD"T"HH24:MI:SS"Z"') AS accepted, d.id AS delivery_id, d.revision AS delivery_revision, d.state,
                to_char(coalesce(m.requested_until, m.expires_at), 'YYYY-MM-DD"T"HH24:MI:SS"Z"') AS deadline,
                to_char(m.message_expires_at, 'YYYY-MM-DD"T"HH24:MI:SS"Z"') AS sender_deadline,
                CASE WHEN jsonb_exists(m.content, 'form') THEN to_char(m.expires_at, 'YYYY-MM-DD"T"HH24:MI:SS"Z"') END AS question_until,
                (SELECT a.id FROM message a WHERE a.in_reply_to = m.id AND jsonb_exists(a.content, 'answers')) AS answered_by,
                CASE WHEN jsonb_exists(m.content, 'form') THEN
                    (SELECT r.resolution FROM form_resolution r WHERE r.message_id = m.id) END AS resolution
            FROM message m JOIN delivery_status d ON d.message_id = m.id AND d.organization_id = m.organization_id
            SQL;
        if ($lock) {
            $this->db->run('SELECT d.id FROM delivery d JOIN message m ON m.id = d.message_id WHERE '
                .$where.' FOR UPDATE OF d', $params);
        }
        $row = $this->db->run($query.' WHERE '.$where, $params)
            ->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return null;
        }
        $row['body'] = json_decode($row['content'], flags: JSON_THROW_ON_ERROR);
        return $row;
    }

    private function receipt(array $row): array
    {
        $receipt = [
            'id' => $row['id'], 'revision' => $row['revision'], 'conversation_id' => $row['conversation_id'],
            'state' => 'recorded', 'expires_at' => $row['deadline'], 'created_at' => $row['accepted'],
            'deliveries' => [[
                'id' => $row['delivery_id'], 'revision' => $row['delivery_revision'], 'state' => $row['state'],
            ]],
        ];
        if ($row['in_reply_to'] !== null) {
            $receipt['in_reply_to'] = $row['in_reply_to'];
        }
        if ($row['sender_deadline'] !== null) {
            $receipt['message_expires_at'] = $row['sender_deadline'];
        }
        return $receipt;
    }
}
