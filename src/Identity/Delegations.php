<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Identity;

use PDO;
use Sowapps\SoHub\Infrastructure\CurrentAccess;
use Sowapps\SoHub\Infrastructure\Database;
use Sowapps\SoHub\Protocol\Fault;
use Sowapps\SoHub\Protocol\Operation;
use Symfony\Component\Uid\Uuid;

final readonly class Delegations
{
    public const array TOOLS = ['devices' => Operation::Devices, 'contacts' => Operation::Contacts];
    private const string CHAT_LIFETIME = "clock_timestamp() + interval '30 days'";

    public function __construct(private Database $db) {}

    public function allow(array $user, string $org, string $client, string $resource, array $tools, ?string $peer): string
    {
        $registration = new AssistantRegistration($this->db);
        $chat = $registration->offer($client, $user['actor_id']);
        if (!$tools || array_diff($tools, $chat ? ['chat', 'peer', 'events'] : array_keys(self::TOOLS)) || !Uuid::isValid($org)
            || ($chat && ($chat['organization_id'] !== $org || !in_array('chat', $tools, true)))) {
            throw Fault::invalid();
        }
        if ($chat) {
            if (in_array('peer', $tools, true) && $peer !== $chat['peer_id']) throw Fault::denied();
            $owner = ['id'=>$chat['phone_context'], 'budget_id'=>$chat['budget_id'],
                'expires_at'=>$this->db->run('SELECT '.self::CHAT_LIFETIME)->fetchColumn()];
        } else {
            $owner = $this->db->run('SELECT c.* FROM web_login w JOIN access_context c ON c.id = w.context_id
                WHERE w.login_id = ? AND c.actor_id = ? AND c.organization_id = ? AND c.revoked_at IS NULL
                AND c.expires_at > clock_timestamp() AND c.source_id IS NOT NULL
                ORDER BY c.expires_at DESC LIMIT 1 FOR SHARE',
                [$user['id'], $user['actor_id'], $org])->fetch(PDO::FETCH_ASSOC) ?: throw Fault::denied();
        }
        $actor = (string) Uuid::v7();
        $id = (string) Uuid::v7();
        $this->db->run('INSERT INTO membership (organization_id, actor_id) VALUES (?,?)', [$org,$actor]);
        $context = $this->db->insert("INSERT INTO access_context (id, organization_id, actor_id, represented_id,
            client_id, session_id, delegation_id, channel, expires_at, budget_id)
            VALUES (:id,:org,:actor,:person,:client,:session,:consent,'assistant',:deadline,:budget)",
            compact('org','actor','client') + ['person' => $user['actor_id'], 'session' => (string) Uuid::v7(),
                'consent' => $id, 'deadline' => $owner['expires_at'], 'budget' => $owner['budget_id']]);
        $this->db->run('INSERT INTO assistant_consent (id, owner_id, context_id, resource, account_login_id) VALUES (?,?,?,?,?)',
            [$id, $owner['id'], $context, $resource, $chat ? $user['id'] : null]);
        if ($chat) {
            $registration->reserve($chat, $id, $context, $actor,
                in_array('peer', $tools, true), in_array('events', $tools, true));
        } else {
            $person = (new CurrentAccess($this->db))->current($owner['id']);
            foreach (array_unique($tools) as $tool) {
                $op = self::TOOLS[$tool];
                if (!in_array($op, $person->operations, true)) {
                    throw Fault::denied();
                }
                $this->db->run('INSERT INTO allowed_operation VALUES (?,?,?)', [$context, $op->operation(), $op->major()]);
                [$table,$field] = $op === Operation::Devices ? ['allowed_device','device_id'] : ['allowed_contact','contact_id'];
                $this->db->run("INSERT INTO $table SELECT organization_id, ?, $field FROM $table WHERE context_id = ?",
                    [$context, $person->id]);
            }
        }
        (new Accounts($this->db))->event($user['actor_id'], 'assistant_allowed', $id);
        return $id;
    }

    public function check(string $id, string $session, string $client, string $org, string $resource, bool $refresh = false): array
    {
        $row = $this->db->run("SELECT c.id, c.expires_at AS deadline, r.redirect_uri, r.kind, a.account_login_id
            FROM assistant_consent a JOIN access_context c ON c.id = a.context_id AND c.delegation_id = a.id
            JOIN access_context owner ON owner.id = a.owner_id AND owner.actor_id = c.represented_id
            JOIN web_login w ON w.context_id = owner.id
            JOIN login_session l ON l.id = coalesce(a.account_login_id,w.login_id) AND l.actor_id = owner.actor_id
                AND l.revoked_at IS NULL AND (l.deadline > clock_timestamp() OR (a.account_login_id IS NOT NULL AND ?::boolean))
            JOIN relying_party r ON r.id = c.client_id AND r.enabled AND r.kind = 'assistant'
            WHERE a.id = ? AND l.id = ? AND c.client_id = ? AND c.organization_id = ? AND a.resource = ?
            AND owner.organization_id = c.organization_id AND (a.account_login_id IS NOT NULL OR owner.expires_at > clock_timestamp())
            AND owner.revoked_at IS NULL FOR SHARE",
            [$refresh ? 'true' : 'false', $id, $session, $client, $org, $resource])->fetch(PDO::FETCH_ASSOC);
        if (!$row || !(new CurrentAccess($this->db))->current($row['id'])->operations) {
            throw Fault::denied();
        }
        if ($refresh && $row['account_login_id']) {
            $row['deadline'] = $this->db->run('UPDATE access_context SET expires_at='.self::CHAT_LIFETIME.'
                WHERE id=? AND revoked_at IS NULL AND expires_at>clock_timestamp() RETURNING expires_at',
                [$row['id']])->fetchColumn() ?: throw Fault::denied();
        }
        return $row;
    }

    public function listing(string $actor): array
    {
        return $this->db->run("SELECT a.id, r.name, coalesce(n.name,c.organization_id::text) AS organization,
                a.last_used_at, CASE WHEN ch.contact_id IS NOT NULL THEN EXISTS
                    (SELECT FROM active_assistant_dialogue d WHERE d.consent_id=a.id) END AS peer_allowed,
                ch.events_allowed, ch.declared_name, ch.forms_allowed, ch.documents_allowed, ch.content_revision,
                (SELECT s.expires_at>statement_timestamp() FROM assistant_subscription s
                    WHERE s.consent_id=a.id AND s.stream='personal') AS subscribed,
                EXISTS (SELECT FROM app_grant g WHERE g.consent_id=a.id AND g.revoked_at IS NULL)
                    AND NOT EXISTS (SELECT FROM unavailable_session u WHERE u.contact_id=ch.contact_id) AS connected,
                string_agg(o.operation, ', ' ORDER BY o.operation) AS tools
            FROM assistant_consent a JOIN access_context c ON c.id = a.context_id
            LEFT JOIN assistant_channel ch ON ch.consent_id=a.id
            JOIN relying_party r ON c.client_id = r.id JOIN allowed_operation o ON o.context_id = c.id
            LEFT JOIN organization_name n ON n.organization_id = c.organization_id
            WHERE c.represented_id = ? AND c.revoked_at IS NULL AND c.expires_at > clock_timestamp()
            GROUP BY a.id, r.name, n.name, c.organization_id, ch.peer_allowed, ch.events_allowed, ch.contact_id, ch.declared_name
                , ch.forms_allowed, ch.documents_allowed, ch.content_revision
            ORDER BY organization, r.name", [$actor])->fetchAll(PDO::FETCH_ASSOC);
    }

    public function setContent(string $login, string $id, string $feature, bool $enabled, string $revision): void
    {
        if (!Uuid::isValid($id) || !Uuid::isValid($revision)) throw Fault::hidden();
        $column = match ($feature) {
            'forms'=>'forms_allowed', 'documents'=>'documents_allowed',
            default=>throw Fault::invalid(),
        };
        $this->db->transaction(function () use ($login,$id,$feature,$column,$enabled,$revision) {
            $accounts = new Accounts($this->db);
            $actor = $accounts->person($login)['actor_id'];
            $row = $this->db->run(<<<'SQL'
                SELECT ch.* FROM assistant_channel ch
                JOIN assistant_consent a ON a.id=ch.consent_id
                JOIN access_context c ON c.id=a.context_id AND c.delegation_id=a.id
                    AND c.source_id=ch.contact_id AND c.client_id=ch.client_id
                WHERE a.id=? AND c.represented_id=? AND c.revoked_at IS NULL
                    AND c.expires_at>clock_timestamp() FOR UPDATE OF ch FOR SHARE OF c
                SQL, [$id,$actor])->fetch(PDO::FETCH_ASSOC) ?: throw Fault::hidden();
            if ($revision!==$row['content_revision'] || $row[$column]===$enabled) {
                throw new Fault('revision_conflict',409,'Review current permissions before changing them.');
            }
            if ($enabled && !$this->db->run('SELECT 1 FROM app_grant g
                WHERE g.consent_id=? AND g.client_id=? AND g.revoked_at IS NULL
                    AND NOT EXISTS (SELECT FROM unavailable_session WHERE contact_id=?)
                FOR SHARE',[$id,$row['client_id'],$row['contact_id']])->fetchColumn()) throw Fault::denied();
            $this->db->run("UPDATE assistant_channel SET $column=?::boolean,content_revision=gen_random_uuid()
                WHERE consent_id=?",[$enabled?'true':'false',$id]);
            $accounts->event($actor,'assistant_'.$feature.($enabled?'_enabled':'_disabled'),$id);
        });
    }

    /** A fresh owner decision changes only event delivery for this connection. */
    public function setEvents(string $login, string $id, bool $enabled): void
    {
        if (!Uuid::isValid($id)) throw Fault::hidden();
        $this->db->transaction(function () use ($login, $id, $enabled) {
            $accounts = new Accounts($this->db);
            $actor = $accounts->person($login)['actor_id'];
            $result = $this->db->run(<<<'SQL'
                UPDATE assistant_channel ch SET events_allowed = ?::boolean
                FROM assistant_consent a JOIN access_context c ON c.id=a.context_id
                WHERE ch.consent_id=a.id AND a.id=? AND c.represented_id=?
                  AND c.revoked_at IS NULL AND c.expires_at>clock_timestamp()
                  AND (NOT ?::boolean OR (
                    EXISTS (SELECT FROM app_grant g WHERE g.consent_id=a.id AND g.revoked_at IS NULL)
                    AND NOT EXISTS (SELECT FROM unavailable_session WHERE contact_id=ch.contact_id)
                  ))
                RETURNING ch.consent_id
                SQL, [$enabled?'true':'false',$id,$actor,$enabled?'true':'false']);
            if (!$result->fetchColumn()) throw Fault::hidden();
            if (!$enabled) {
                // Cascades to the retry queue. Enabling again needs a new subscription.
                $this->db->run('DELETE FROM assistant_subscription WHERE consent_id=?', [$id]);
            }
            $accounts->event($actor, $enabled ? 'assistant_events_enabled' : 'assistant_events_disabled', $id);
        });
    }

    public function withdraw(string $login, string $id): void
    {
        $this->db->transaction(function () use ($login, $id) {
            $accounts = new Accounts($this->db);
            $person = $accounts->person($login);
            if (!Uuid::isValid($id) || !$this->db->run('UPDATE access_context SET revoked_at = now()
                WHERE delegation_id = ? AND represented_id = ? AND revoked_at IS NULL
                AND id = (SELECT context_id FROM assistant_consent WHERE id = ?) RETURNING id',
                [$id, $person['actor_id'], $id])->fetchColumn()) {
                throw Fault::hidden();
            }
            $this->db->run('UPDATE app_grant SET revoked_at = now() WHERE consent_id = ?', [$id]);
            $accounts->event($person['actor_id'], 'assistant_removed', $id);
        });
    }
}
