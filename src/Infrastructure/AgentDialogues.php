<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Infrastructure;

use PDO;
use Sowapps\SoHub\Application\Access;
use Sowapps\SoHub\Application\Context;
use Sowapps\SoHub\Application\Outcome;
use Sowapps\SoHub\Application\Peers;
use Sowapps\SoHub\Protocol\Fault;
use stdClass;

// All calls run inside the same transaction as the authorization check.
// Nothing here creates a message or a delivery, so no text reaches a terminal or a phone conversation.
final readonly class AgentDialogues implements Peers
{
    public function __construct(private Database $db, private Access $access) {}

    public function peers(Context $session, stdClass $filter): array
    {
        if (isset($filter->dialogue_id)) {
            $dialogue = $this->joined($session, $filter->dialogue_id);
            $recipient = !empty($filter->receipts) ? $session->source : null;
            return ['items' => [$this->item($session, $dialogue)]]
                + $this->history($dialogue['id'], $recipient, $filter);
        }
        // Only the latest entry can ring. A subsequent outbound message settles an earlier burst.
        // Expiry on the write is its retry deadline, independent of this one-day catch-up window.
        $notice = !empty($filter->notices) ? <<<'SQL'
            , (SELECT CASE WHEN m.source_id <> :source AND NOT EXISTS (
                   SELECT 1 FROM agent_dialogue_message recent
                   WHERE recent.dialogue_id = d.id AND recent.created_at >= m.created_at - interval '5 minutes'
                       AND recent.created_at <= m.created_at
                   LIMIT 1 OFFSET 6
               ) THEN m.id END FROM agent_dialogue_message m
               WHERE m.dialogue_id = d.id AND m.created_at > now() - interval '1 day'
               ORDER BY m.created_at DESC, m.id DESC LIMIT 1) AS notice_id
            SQL : '';
        $rows = $this->db->run("SELECT d.* $notice FROM agent_dialogue d
            WHERE organization_id = :organization AND (first_id = :source OR second_id = :source)
                AND revoked_at IS NULL ORDER BY d.id FOR SHARE OF d",
            ['organization' => $session->organization, 'source' => $session->source])->fetchAll(PDO::FETCH_ASSOC);
        $items = [];
        foreach ($rows as $row) {
            if ($this->live($row)) {
                $items[] = $this->item($session, $row)
                    + (isset($row['notice_id']) ? ['notice_id' => $row['notice_id']] : []);
                if (count($items) === 100) break;
            }
        }
        return ['items' => array_slice($items, 0, 100), 'messages' => []];
    }

    public function send(Context $session, stdClass $write): Outcome
    {
        $input = $write->input;
        // Authorization precedes the retry key: a revoked pair learns nothing from an earlier request.
        $dialogue = $this->joined($session, $input->dialogue_id);
        $request = $write->request_id;
        $this->db->run('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', [$session->source.$request]);
        $old = $this->db->run(<<<'SQL'
            SELECT id, dialogue_id = ? AND text = ? AND in_reply_to IS NOT DISTINCT FROM ?::uuid
                AND expires_at = ?::timestamptz AS identical
            FROM agent_dialogue_message WHERE source_id = ? AND request_id = ?
            SQL, [$dialogue['id'], $input->text, $input->in_reply_to ?? null, $write->expires_at,
                $session->source, $request])->fetch(PDO::FETCH_ASSOC);
        if ($old) {
            if (!$old['identical']) {
                throw new Fault('request_conflict', 409, 'This request already has a different intent.');
            }
            return new Outcome(['id' => $old['id']], $request);
        }
        $seconds = $this->db->run('SELECT EXTRACT(epoch FROM (?::timestamptz - clock_timestamp()))',
            [$write->expires_at])->fetchColumn();
        if ($seconds <= 0) {
            throw new Fault('expired', 410, 'The request has expired.');
        }
        if ($seconds > 86400) {
            throw Fault::invalid();
        }
        if (isset($input->in_reply_to) && !$this->db->run(
            'SELECT 1 FROM agent_dialogue_message WHERE dialogue_id = ? AND id = ?',
            [$dialogue['id'], $input->in_reply_to])->fetchColumn()) {
            throw Fault::hidden();
        }
        $id = $this->db->insert(<<<'SQL'
            INSERT INTO agent_dialogue_message (id, dialogue_id, source_id, request_id, text, in_reply_to, expires_at)
            VALUES (:id, :dialogue, :source, :request, :text, :parent, :expires)
            SQL, ['dialogue' => $dialogue['id'], 'source' => $session->source, 'request' => $request,
                'text' => $input->text, 'parent' => $input->in_reply_to ?? null, 'expires' => $write->expires_at]);
        return new Outcome(['id' => $id], $request, true);
    }

    public function manage(Context $owner, ?stdClass $input): array
    {
        return match ($input?->action) {
            null => $this->granted($owner),
            'allow' => $this->allow($owner, $input->first, $input->second),
            'allow_assistant' => $this->allow($owner, $input->first, $input->second, $input->revision),
            'revoke' => $this->revoke($owner, $input->dialogue_id),
            'read' => $this->read($owner, $input),
        };
    }

    // Grants stay listed after an endpoint closes, so that the operator can still read and revoke them.
    private function granted(Context $owner): array
    {
        // The owner may review an old grant from its replacement conversation.
        // The actual participants never change. A replacement needs its own grant.
        // Resolve names only inside the current owner's authorized history.
        $items = $this->db->run('WITH family AS ('.SessionWindow::continuous().') '.<<<'SQL'
            , participant AS (
                SELECT f.contact, f.head, f.closed IS NOT NULL AS ended,
                    CASE WHEN a.client IN ('codex','claude') AND lower(f.name) !~ ('\m' || a.client || '$')
                        THEN f.name || ' ' || initcap(a.client) ELSE f.name END AS name,
                    CASE WHEN f.closed IS NULL AND p.capabilities @> '["send.device.v1"]'::jsonb
                        AND a.observed_at > statement_timestamp() - interval '15 seconds'
                        AND NOT EXISTS (SELECT FROM unavailable_session u WHERE u.contact_id=f.contact)
                        THEN to_char(least(f.deadline, a.observed_at + interval '15 seconds'),
                            'YYYY-MM-DD"T"HH24:MI:SS"Z"') END AS available_until
                FROM family f
                JOIN contact_point p ON p.id=f.contact
                LEFT JOIN session_activity a ON a.contact_id=f.contact AND a.instance_id=f.instance_id
                UNION ALL
                SELECT p.id, p.id, p.ended_at IS NOT NULL OR c.revoked_at IS NOT NULL
                    OR c.expires_at <= statement_timestamp(), p.name, NULL
                FROM assistant_channel ch JOIN assistant_consent a ON a.id=ch.consent_id
                JOIN access_context c ON c.id=a.context_id
                JOIN contact_point p ON p.id=ch.contact_id
                JOIN assistant_registration r ON r.client_id=ch.client_id
                WHERE r.owner_id=:actor AND r.phone_id=:source AND r.organization_id=:organization
            )
            SELECT d.id, d.first_id AS first, d.second_id AS second,
                a.head AS first_head, b.head AS second_head,
                a.name AS first_name, b.name AS second_name,
                a.ended AS first_ended, b.ended AS second_ended,
                a.available_until AS first_available_until, b.available_until AS second_available_until
            FROM agent_dialogue d
            LEFT JOIN participant a ON a.contact = d.first_id
            LEFT JOIN participant b ON b.contact = d.second_id
            WHERE d.organization_id = :organization AND owner_id = :actor AND phone_id = :source
                AND revoked_at IS NULL ORDER BY d.id
            SQL, ['context' => $owner->id, 'actor' => $owner->actor, 'organization' => $owner->organization,
                'source' => $owner->source])->fetchAll(PDO::FETCH_ASSOC);
        $assistants = (new AssistantPeers($this->db,$this->access))->choices($owner);
        return ['items' => $items, 'messages' => []] + ($assistants ? ['assistants'=>$assistants] : []);
    }

    private function allow(Context $owner, string $first, string $second, ?string $revision=null): array
    {
        if ($first === $second) {
            throw Fault::invalid();
        }
        $pair = [$first, $second];
        sort($pair, SORT_STRING);
        $this->db->run('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', [implode('', $pair)]);
        foreach ($pair as $contact) {
            $this->access->target($owner, $contact);
        }
        $grant = [
            'organization_id' => $owner->organization, 'owner_id' => $owner->actor, 'phone_id' => $owner->source,
            'first_id' => $first, 'second_id' => $second,
        ];
        if ($revision !== null) {
            $grant['assistant_id'] = (new AssistantPeers($this->db,$this->access))->authorize($owner,$first,$revision);
        }
        if (!$this->live($grant, $revision !== null)) {
            throw Fault::hidden();
        }
        // An active grant of this exact pair is kept. A revoked one is left closed.
        if (!$this->db->run(<<<'SQL'
            SELECT 1 FROM agent_dialogue WHERE least(first_id, second_id) = ? AND greatest(first_id, second_id) = ?
                AND revoked_at IS NULL
            SQL, $pair)->fetchColumn()) {
            $this->db->insert(<<<'SQL'
                INSERT INTO agent_dialogue (id, organization_id, owner_id, phone_id, first_id, second_id, assistant_id)
                VALUES (:id, :organization_id, :owner_id, :phone_id, :first_id, :second_id, :assistant_id)
                SQL, $grant + ['assistant_id'=>null]);
        }
        return $this->granted($owner);
    }

    // Closing access needs no live endpoint.
    private function revoke(Context $owner, string $id): array
    {
        $this->owned($owner, $id, 'FOR UPDATE');
        $this->db->run('UPDATE agent_dialogue SET revoked_at = clock_timestamp() WHERE id = ? AND revoked_at IS NULL', [$id]);
        return $this->granted($owner);
    }

    // The history stays the operator's own, after a revocation or the end of a session.
    private function read(Context $owner, stdClass $query): array
    {
        $row = $this->owned($owner, $query->dialogue_id, 'FOR SHARE');
        return ['items' => [['id' => $row['id'], 'first' => $row['first_id'], 'second' => $row['second_id']]]]
            + $this->history($row['id'], null, $query);
    }

    private function owned(Context $owner, string $id, string $lock): array
    {
        $row = $this->db->run(
            "SELECT * FROM agent_dialogue WHERE id = ? AND organization_id = ? AND owner_id = ? AND phone_id = ? $lock",
            [$id, $owner->organization, $owner->actor, $owner->source],
        )->fetch(PDO::FETCH_ASSOC);
        return $row ?: throw Fault::hidden();
    }

    // The active grant of the calling session, with both ends still live.
    private function joined(Context $session, string $id): array
    {
        $row = $this->db->run(<<<'SQL'
            SELECT * FROM agent_dialogue WHERE id = ? AND organization_id = ? AND (first_id = ? OR second_id = ?)
                AND revoked_at IS NULL FOR SHARE
            SQL, [$id, $session->organization, $session->source, $session->source])->fetch(PDO::FETCH_ASSOC);
        if (!$row || !$this->live($row)) {
            throw Fault::hidden();
        }
        return $row;
    }

    // Both endpoints are open sessions of this operator, or one exact
    // registered session and the separately consented cloud participant.
    private function live(array $grant, bool $authorizing=false): bool
    {
        $pair = [$grant['first_id'], $grant['second_id']];
        // A session cannot end between this check and the commit.
        $this->db->run('SELECT 1 FROM contact_point WHERE id IN (?, ?) ORDER BY id FOR SHARE', $pair);
        $required = isset($grant['assistant_id']) ? 1 : 2;
        if ($required===1 && !$authorizing) {
            $cloud = $this->db->run('SELECT a.context_id, ch.contact_id, d.peer_id
                FROM active_assistant_dialogue d JOIN assistant_channel ch USING (consent_id)
                JOIN assistant_consent a ON a.id=ch.consent_id
                JOIN app_grant g ON g.consent_id=a.id AND g.revoked_at IS NULL
                WHERE d.dialogue_id=? FOR SHARE', [$grant['id']])
                ->fetch(PDO::FETCH_ASSOC);
            if (!$cloud || $pair !== [$cloud['contact_id'], $cloud['peer_id']]) return false;
            try {
                $caller = $this->access->current($cloud['context_id']);
            } catch (Fault $error) {
                if ($error->status !== 403) throw $error;
                return false;
            }
            if ($caller->source !== $cloud['contact_id']
                || !in_array(\Sowapps\SoHub\Protocol\Operation::Peers, $caller->operations, true)) return false;
        }
        return (int) $this->db->run('WITH owned AS ('.SessionWindow::OWNED.') '.<<<'SQL'
            SELECT count(DISTINCT o.contact) FROM owned o
            JOIN contact_point endpoint ON endpoint.id = o.contact
                AND endpoint.capabilities @> '["send.device.v1"]'::jsonb
            JOIN membership om ON om.organization_id = o.organization_id AND om.actor_id = o.actor_id AND om.enabled
            JOIN contact_point phone ON phone.id = o.source_id AND phone.ended_at IS NULL
            WHERE o.organization_id = ? AND o.actor_id = ? AND o.source_id = ? AND o.contact IN (?, ?)
                AND o.closed IS NULL
                AND NOT EXISTS (SELECT 1 FROM unavailable_session u WHERE u.contact_id = o.contact)
                AND NOT EXISTS (SELECT 1 FROM person_access p WHERE p.actor_id = o.actor_id AND NOT p.usable)
            SQL, [$grant['organization_id'], $grant['owner_id'], $grant['phone_id'], ...$pair])->fetchColumn() === $required;
    }

    private function item(Context $session, array $row): array
    {
        $peer = $row['first_id'] === $session->source ? $row['second_id'] : $row['first_id'];
        $name = $this->db->run('SELECT name FROM contact_point WHERE id = ?', [$peer])->fetchColumn();
        return ['id' => $row['id'], 'peer_id' => $peer, 'name' => $name];
    }

    // A reply carries both JSON text and structuredContent. Bound the encoded window for the relay.
    // Always return a contiguous suffix, oldest first, and never split one message.
    private function history(string $dialogue, ?string $participant = null, ?stdClass $filter = null): array
    {
        $paged = isset($filter->paged) || isset($filter->before_id);
        $exact = isset($filter->message_id);
        $params = [$dialogue];
        $condition = '';
        if ($exact) {
            $condition = 'AND id = ?';
            $params[] = $filter->message_id;
        } elseif (isset($filter->before_id)) {
            // Use the stored timestamp at full precision. Only a member of this dialogue is an anchor.
            $time = $this->db->run('SELECT created_at FROM agent_dialogue_message WHERE dialogue_id = ? AND id = ?',
                [$dialogue, $filter->before_id])->fetchColumn() ?: throw Fault::hidden();
            $condition = 'AND (created_at, id) < (?, ?)';
            $params[] = $time;
            $params[] = $filter->before_id;
        }
        $rows = $this->db->run(<<<SQL
            SELECT id, source_id, text, to_char(created_at, 'YYYY-MM-DD"T"HH24:MI:SS"Z"') AS created_at, in_reply_to,
                to_char(requested_at, 'YYYY-MM-DD"T"HH24:MI:SS"Z"') AS requested_at
            FROM agent_dialogue_message WHERE dialogue_id = ? $condition
            ORDER BY agent_dialogue_message.created_at DESC, id DESC LIMIT 101
            SQL, $params)->fetchAll(PDO::FETCH_ASSOC);
        if ($exact && !$rows) throw Fault::hidden();
        $messages = [];
        $requested = [];
        $remaining = 39000;
        foreach ($rows as $row) {
            if (count($messages) === 100) break;
            if ($paged || $exact) $row['text_bytes'] = strlen($row['text']);
            $incoming = $participant && $row['source_id'] !== $participant;
            $track = $incoming && !$row['requested_at'];
            // The owner's paged view can inspect an existing request. Only a
            // recipient can create it. Keep the legacy read representation.
            if ((!$participant && !$paged) || $incoming) unset($row['requested_at']);
            $entry = array_filter($row, static fn ($value) => $value !== null);
            $remaining -= 1 + strlen(json_encode($entry, JSON_THROW_ON_ERROR));
            if ($remaining < 0) {
                break;
            }
            $messages[] = $entry;
            if ($track) $requested[] = $row['id'];
        }
        // Only a participant's explicit dialogue request counts. Neither a notice,
        // an owner inspection nor a message outside this bounded response qualifies.
        if ($requested) {
            $this->db->run(<<<'SQL'
                UPDATE agent_dialogue_message SET requested_at = clock_timestamp()
                WHERE dialogue_id = ? AND source_id <> ? AND requested_at IS NULL
                    AND id = ANY(ARRAY(SELECT jsonb_array_elements_text(?::jsonb)::uuid))
                SQL, [$dialogue, $participant, json_encode($requested, JSON_THROW_ON_ERROR)]);
        }
        $page = ['messages' => array_reverse($messages)];
        if ($paged) $page['has_more'] = count($messages) < count($rows);
        return $page;
    }
}
