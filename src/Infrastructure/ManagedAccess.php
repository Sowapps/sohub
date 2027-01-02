<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Infrastructure;

use PDO;
use Sowapps\SoHub\Application\Context;
use Sowapps\SoHub\Application\ImageStorage;
use Sowapps\SoHub\Application\Management;
use Sowapps\SoHub\Application\Outcome;
use Sowapps\SoHub\Protocol\Fault;
use Sowapps\SoHub\Protocol\Operation;
use stdClass;

final readonly class ManagedAccess implements Management
{
    private Credentials $credentials;

    public function __construct(private Database $db, private DirectMessages $messages, private ImageStorage $images)
    {
        $this->credentials = new Credentials($db);
    }

    // Runs inside Registry's transaction, after a fresh authorization check.
    public function change(Context $caller, Operation $operation, stdClass $input): Outcome
    {
        $sharing = new SessionSharing($this->db, $this->messages);
        if ($operation === Operation::Preferences || $operation === Operation::Observe) {
            return new Outcome($sharing->policy($caller, $input));
        }
        if ($operation === Operation::Inbox) {
            $inbox = new WebInbox($this->db);
            // A consumer drains the oldest unacknowledged envelope first.
            // The browser keeps its newest-first preview.
            if ($caller->channel === 'assistant') {
                $page = $inbox->pending($caller, $input->contact_point_id ?? null);
                $size = AssistantPage::count(array_column($page['items'], 'text'));
                $items = array_slice($page['items'], 0, $size);
                // Only the returned page counts. Background checks of pending work
                // never pass here. A lost response must still be recoverable.
                if ($items) {
                    $this->db->run('UPDATE delivery SET assistant_requested_at=clock_timestamp()
                        WHERE assistant_requested_at IS NULL AND state=\'recorded\' AND id=ANY(?::uuid[])',
                        ['{'.implode(',',array_column($items,'id')).'}']);
                }
                return new Outcome(['items'=>$items]);
            }
            $result = $inbox->pending($caller, $input->contact_point_id ?? null, newest:isset($input->scope));
            if (isset($input->scope)) {
                $result['unopened'] = $inbox->hasUnopened($caller);
                $result['receipt_limit'] = 5;
            }
            return new Outcome($result);
        }
        if ($operation === Operation::PairReview) {
            return new Outcome((new WebEnrollment($this->db))->challenge()->preview($caller->id, $input->challenge_id));
        }
        if ($operation === Operation::Tokens) {
            return new Outcome((new PersonalTokens($this->db))->listing($caller, $input));
        }
        if (!$operation->writes()) {
            return new Outcome((new Administration($this->db))->read($caller, $operation, $input));
        }
        $deadline = strtotime($input->expires_at);
        if ($deadline <= time() || $deadline > time() + 86400) {
            throw new Fault('expired', 410, 'A current write deadline is required.');
        }
        if ($operation === Operation::Activity) {
            return SessionActivity::record($this->db,$caller,$input);
        }
        $request = $input->request_id;
        $semantic = clone $input;
        if ($operation === Operation::Publish) {
            // The management ledger must never duplicate conversation content.
            $semantic->input = hash('sha256', json_encode($input->input, JSON_THROW_ON_ERROR));
        }
        if ($operation === Operation::PairOffer) {
            $semantic->input = clone $input->input;
            $semantic->input->code = hash('sha256', $input->input->code);
        }
        $intent = json_encode($semantic, JSON_THROW_ON_ERROR);
        $this->db->run('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', [$caller->id.$request]);
        $old = $this->db->run('SELECT result, operation = ? AND intent = ?::jsonb AS identical
            FROM management_receipt WHERE context_id = ? AND request_id = ?',
            [$operation->value, $intent, $caller->id, $request])->fetch(PDO::FETCH_ASSOC);
        if ($old) {
            if (!$old['identical']) {
                throw new Fault('request_conflict', 409, 'This request already has a different intent.');
            }
            return new Outcome(json_decode($old['result'], true, flags: JSON_THROW_ON_ERROR), $request);
        }
        $result = match ($operation) {
            Operation::Configure, Operation::Publish => $sharing->update($caller, $input),
            Operation::Receive => (new WebInbox($this->db))->receive($caller, $input->input->delivery_id,
                $input->expected_revision, $input->input->presentation ?? null, $input->input->following ?? []),
            Operation::PairStart, Operation::PairOffer, Operation::PairConfirm =>
                (new WebEnrollment($this->db))->change($caller, $operation, $input->input),
            Operation::IssueToken => (new PersonalTokens($this->db))->issue($caller, $input->input),
            Operation::WithdrawToken => (new PersonalTokens($this->db))->withdraw($caller, $input->input->token_id),
            Operation::Membership, Operation::Role, Operation::SetLocks =>
                (new Administration($this->db))->update($caller, $operation, $input),
            Operation::RemoveDevice => $this->removeDevice($caller, $input),
            Operation::Register => (new SessionAccess($this->db))->register($caller, $input->input, $this->images->enabled()),
            Operation::End => (new SessionAccess($this->db))->end($caller, $input->input),
            Operation::Enroll => $this->enroll($caller, $input->input),
        };
        $receipt = $result;
        unset($receipt['credential'], $receipt['code']);
        $this->db->run('INSERT INTO management_receipt VALUES (?, ?, ?, ?, ?)',
            [$caller->id, $request, $operation->value, $intent, json_encode($receipt, JSON_THROW_ON_ERROR)]);
        return new Outcome($result, $request);
    }

    public function chooseSharing(Context $caller, string $host, string $choice, ?string $prior): void
    {
        // Renewing an earlier session keeps the settings already in use there.
        $kept = $choice === 'default' && $prior ? $this->db->run(<<<'SQL'
            SELECT s.mode, s.detail, s.catch_up FROM session_sharing s
            JOIN allowed_contact g ON g.contact_id = s.contact_id AND g.context_id = ? WHERE s.contact_id = ?
            SQL, [$caller->id, $prior])->fetch(PDO::FETCH_ASSOC) : null;
        // Automatic continuation stores no positive decision. Registration
        // will read the last policy only after checking the actual thread.
        $resume = $choice === 'resume';
        $mode = $resume ? 'explicit' : ($choice === 'default' ? 'continuous' : $choice);
        $policy = $kept ?: ['mode' => $mode, 'detail' => $mode === 'explicit' ? 'dialogue' : 'progress', 'catch_up' => 5];
        if ($this->db->run(<<<'SQL'
            INSERT INTO sharing_choice (context_id, mode, detail, catch_up, predecessor)
            SELECT k.context_id, ?, ?, ?, ? FROM managed_credential k
            WHERE k.context_id = ? AND k.kind = 'host' AND k.issuer_id = ?
            SQL, [$policy['mode'], $policy['detail'], $policy['catch_up'], $resume ? $prior : null,
                $host, $caller->id])->rowCount() !== 1) {
            throw Fault::denied();
        }
    }

    public function session(Context $caller, string $contact, string $action): void
    {
        if (!$caller->source || $caller->represented || $caller->delegation || !in_array($caller->channel, ['web', 'phone'], true)) {
            throw Fault::denied();
        }
        $row = $this->db->run('WITH owned AS ('.SessionWindow::OWNED.') '.<<<'SQL'
            SELECT o.closed, coalesce(t.thread_key, o.contact::text) AS thread FROM owned o
            JOIN allowed_contact g ON g.contact_id=o.contact AND g.context_id=?
            LEFT JOIN session_thread t ON t.contact_id=o.contact
            WHERE o.contact=? AND o.actor_id=? AND o.source_id=? AND o.organization_id=?
            SQL, [$caller->id, $contact, $caller->actor, $caller->source, $caller->organization])->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            throw Fault::hidden();
        }
        match ($action) {
            'file' => $this->db->run('INSERT INTO session_filed (actor_id, organization_id, thread) VALUES (?, ?, ?) ON CONFLICT DO NOTHING',
                [$caller->actor, $caller->organization, $row['thread']]),
            'unfile' => $this->db->run('DELETE FROM session_filed WHERE actor_id = ? AND organization_id = ? AND thread = ?',
                [$caller->actor, $caller->organization, $row['thread']]),
            // The retirement trigger ends the host binding and its access at the same instant.
            'close' => $row['closed'] !== null ?: $this->db->run('UPDATE contact_point SET ended_at = clock_timestamp()
                WHERE id = ? AND ended_at IS NULL', [$contact]),
            'reopen' => $row['closed'] === null ?: LocalEnrollment::ask($caller, $row['thread']),
            default => throw Fault::invalid(),
        };
    }

    public function withdraw(Context $caller, string $message): void
    {
        // Same lock as a host dispatch. Whichever comes first decides, and the other sees the result.
        $row = $this->db->run(<<<'SQL'
            SELECT d.id, d.state, m.withdrawn_at, jsonb_exists(m.content, 'answers') AS answer FROM delivery d
            JOIN message m ON m.id = d.message_id
            WHERE m.id = ? AND m.organization_id = ? AND m.source_id = ? AND m.actor_id = ?
                AND m.channel IN ('web', 'phone') FOR UPDATE OF d, m
            SQL, [$message, $caller->organization, $caller->source, $caller->actor])->fetch(PDO::FETCH_ASSOC);
        if (!$row || $caller->represented || $caller->delegation) {
            throw Fault::hidden();
        }
        if ($row['withdrawn_at'] !== null) {
            return;
        }
        if ($row['answer'] || $row['state'] !== 'recorded' || $this->db->run(
            "SELECT 1 FROM delivery_attempt WHERE delivery_id = ? AND outcome IS DISTINCT FROM 'deferred'", [$row['id']])->fetchColumn()) {
            throw new Fault('already_sent', 409, 'The session may already have this message.');
        }
        $this->db->run('UPDATE message SET withdrawn_at = clock_timestamp(), requested_until = coalesce(requested_until, expires_at),
            expires_at = least(expires_at, clock_timestamp()) WHERE id = ?', [$message]);
        $this->db->run("UPDATE delivery SET state = 'expired', revision = revision + 1, changed_at = clock_timestamp() WHERE id = ?", [$row['id']]);
    }

    /** Hand a waiting message over now, during work if needed, together with every earlier one still waiting. */
    public function force(Context $caller, string $message): void
    {
        $row = $this->db->run(<<<'SQL'
            SELECT m.target_id, m.created_at FROM message m WHERE m.id = ? AND m.organization_id = ? AND m.source_id = ? AND m.actor_id = ?
                AND m.channel IN ('web', 'phone')
            SQL, [$message, $caller->organization, $caller->source, $caller->actor])->fetch(PDO::FETCH_ASSOC);
        if (!$row || $caller->represented || $caller->delegation) {
            throw Fault::hidden();
        }
        if (!CurrentAccess::canGuide($this->db, $caller, $row['target_id']) || !$this->db->run(
            'SELECT 1 FROM contact_point WHERE id = ? AND ended_at IS NULL AND capabilities @> \'["turn.steer.v1"]\'::jsonb', [$row['target_id']])->fetchColumn()) {
            throw Fault::denied();
        }
        $forced = new ForcedSeries($this->db);
        $free = $forced->through($caller, $row['target_id'], $message);
        // Only a pending input or an acknowledged native queue entry can be signalled.
        if (!in_array($message, $free, true)) {
            throw new Fault('already_sent', 409, 'The session may already have this message.');
        }
        $forced->force($free);
    }

    public function openedThrough(Context $caller, string $contact, string $message): void
    {
        (new WebInbox($this->db))->openedThrough($caller, $contact, $message);
    }

    public function quota(Context $caller): array
    {
        return (new Quota($this->db))->view($caller->actor);
    }

    public function dictation(Context $caller, ?bool $live): ?bool
    {
        if ($live !== null) {
            $this->db->run('INSERT INTO dictation_choice (actor_id, live) VALUES (?, ?)
                ON CONFLICT (actor_id) DO UPDATE SET live = excluded.live, changed_at = clock_timestamp()', [$caller->actor, $live ? 'true' : 'false']);
        }
        $row = $this->db->run('SELECT live FROM dictation_choice WHERE actor_id = ?', [$caller->actor])->fetch(PDO::FETCH_ASSOC);
        return $row ? $row['live'] : null;
    }

    public function timing(Context $caller, ?string $contact, ?stdClass $change): array
    {
        if ($contact && !CurrentAccess::canGuide($this->db, $caller, $contact)) {
            throw Fault::denied();
        }
        $key = [$caller->actor, $contact];
        if (!$change) {
            $row = $this->db->run('SELECT mode, revision FROM message_timing
                WHERE actor_id = ? AND contact_id IS NOT DISTINCT FROM ?', $key)->fetch(PDO::FETCH_ASSOC);
            return $row ?: ['mode' => $contact ? 'inherit' : 'queue', 'revision' => 0];
        }
        if ($change->mode === 'native' && (!$contact || !CurrentAccess::nativeQueue($this->db, $contact))) {
            throw new Fault('unsupported_capability', 409, 'Separate client queue unavailable.');
        }
        // Separate creation and compare-and-swap. A stale nonzero revision
        // must never insert a new row after removal.
        if ($change->expected_revision === 0) {
            $row = $this->db->run('INSERT INTO message_timing (actor_id, contact_id, organization_id, mode, revision)
                VALUES (?, ?, ?, ?, 1) ON CONFLICT DO NOTHING RETURNING mode, revision',
                [...$key, $contact ? $caller->organization : null, $change->mode]);
        } else {
            $row = $this->db->run('UPDATE message_timing SET mode = ?, revision = revision + 1
                WHERE actor_id = ? AND contact_id IS NOT DISTINCT FROM ? AND revision = ?
                RETURNING mode, revision', [$change->mode, ...$key, $change->expected_revision]);
        }
        return $row->fetch(PDO::FETCH_ASSOC) ?: throw new Fault('revision_conflict', 409, 'Preference has changed.');
    }

    private function removeDevice(Context $caller, stdClass $write): array
    {
        $device = $this->db->run(<<<'SQL'
            SELECT d.id, d.revision, d.owner_id,
                EXISTS (SELECT 1 FROM contact_point p WHERE p.id = ? AND p.device_id = d.id) AS current_device
            FROM device d JOIN allowed_device g ON g.device_id = d.id
            WHERE g.context_id = ? AND d.organization_id = ? AND d.id = ? AND d.revoked_at IS NULL
                AND (d.owner_id = ? OR d.owner_id IS NULL) FOR UPDATE OF d FOR SHARE OF g
            SQL, [$caller->source, $caller->id, $caller->organization, $write->input->device_id, $caller->actor])
            ->fetch(PDO::FETCH_ASSOC);
        if (!$device) {
            throw Fault::hidden();
        }
        if ($device['owner_id'] === null && !$this->db->run('SELECT 1 FROM organization_administrator
            WHERE organization_id = ? AND actor_id = ? FOR SHARE', [$caller->organization, $caller->actor])->fetchColumn()) {
            throw Fault::denied();
        }
        if ($device['revision'] !== $write->expected_revision) {
            throw new Fault('stale_revision', 409, 'Review the current device before removing it.');
        }
        $this->db->run('UPDATE device SET revoked_at = clock_timestamp() WHERE id = ?', [$device['id']]);
        return ['id' => $device['id'], 'disconnected' => $device['current_device']];
    }

    private function enroll(Context $caller, stdClass $data): array
    {
        if (isset($data->resume_contact)) {
            if (!isset($data->device_id) || !$caller->source || !$this->db->run(
                'WITH owned AS ('.SessionWindow::OWNED.') '.<<<'SQL'
                    SELECT 1 FROM owned o JOIN allowed_contact g ON g.contact_id=o.contact
                    WHERE o.contact=? AND o.device_id=? AND o.actor_id=? AND o.source_id=?
                        AND o.organization_id=? AND g.context_id=? AND o.closed IS NOT NULL AND o.name=?
                    SQL, [$data->resume_contact, $data->device_id, $caller->actor, $caller->source,
                        $caller->organization, $caller->id, $data->name])->fetchColumn()) {
                throw Fault::hidden();
            }
        }
        if ($data->create_device ?? false) {
            if (!$caller->source || !$caller->administrator || !$this->db->run(
                'SELECT 1 FROM installation WHERE NOT device_addition_closed FOR SHARE')->fetchColumn()) {
                throw Fault::denied();
            }
            $device = $this->db->insert('INSERT INTO device (id, organization_id, name) VALUES (:id,:org,:name)',
                ['org' => $caller->organization, 'name' => $data->name]);
            $this->db->run('INSERT INTO allowed_device VALUES (?,?,?)', [$caller->organization, $caller->id, $device]);
        } else {
            $device = $this->db->run(<<<'SQL'
                SELECT d.id FROM device d JOIN allowed_device g ON g.device_id = d.id
                WHERE g.context_id = ? AND d.organization_id = ? AND d.id = ?
                    AND d.revoked_at IS NULL AND d.owner_id IS NULL FOR SHARE OF d,g
                SQL, [$caller->id, $caller->organization, $data->device_id])->fetchColumn();
            if (!$device) {
                throw Fault::hidden();
            }
        }
        [$actor, $point] = $this->credentials->point($caller->organization, $device, $data->name);
        return $this->credentials->issue($caller, 'host', 'api', $data->name, $data->valid_until, $actor, $point,
            [Operation::Register, Operation::End, Operation::Poll, Operation::Dispatch, Operation::Acknowledge,
                Operation::Activity, Operation::Observe, Operation::Publish]);
    }
}
