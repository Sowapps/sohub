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

    public function __construct(private Database $db) {}

    public function allow(array $user, string $org, string $client, string $resource, array $tools): string
    {
        $registration = new AssistantRegistration($this->db);
        $chat = $registration->offer($client, $user['actor_id']);
        if (!$tools || array_diff($tools, $chat ? ['chat', 'peer', 'events'] : array_keys(self::TOOLS)) || !Uuid::isValid($org)
            || ($chat && ($chat['organization_id'] !== $org || !in_array('chat', $tools, true)))) {
            throw Fault::invalid();
        }
        $owner = $this->db->run('SELECT c.* FROM web_login w JOIN access_context c ON c.id = w.context_id
            WHERE w.login_id = ? AND c.actor_id = ? AND c.organization_id = ? AND c.revoked_at IS NULL
            AND c.expires_at > clock_timestamp() AND c.source_id = coalesce(?::uuid, c.source_id)
            ORDER BY c.expires_at DESC LIMIT 1 FOR SHARE',
            [$user['id'], $user['actor_id'], $org, $chat['phone_id'] ?? null])->fetch(PDO::FETCH_ASSOC);
        if (!$owner) {
            throw Fault::denied();
        }
        $person = (new CurrentAccess($this->db))->current($owner['id']);
        $actor = (string) Uuid::v7();
        $id = (string) Uuid::v7();
        $this->db->run('INSERT INTO membership (organization_id, actor_id) VALUES (?,?)', [$org,$actor]);
        $context = $this->db->insert("INSERT INTO access_context (id, organization_id, actor_id, represented_id,
            client_id, session_id, delegation_id, channel, expires_at, budget_id)
            VALUES (:id,:org,:actor,:person,:client,:session,:consent,'assistant',:deadline,:budget)",
            compact('org','actor','client') + ['person' => $person->actor, 'session' => (string) Uuid::v7(),
                'consent' => $id, 'deadline' => $owner['expires_at'], 'budget' => $owner['budget_id']]);
        $this->db->run('INSERT INTO assistant_consent (id, owner_id, context_id, resource) VALUES (?,?,?,?)',
            [$id, $person->id, $context, $resource]);
        if ($chat) {
            $registration->reserve($chat, $person, $id, $context, $actor,
                in_array('peer', $tools, true), in_array('events', $tools, true));
        }
        foreach ($chat ? [] : array_unique($tools) as $tool) {
            $op = self::TOOLS[$tool];
            if (!in_array($op, $person->operations, true)) {
                throw Fault::denied();
            }
            $this->db->run('INSERT INTO allowed_operation VALUES (?,?,?)', [$context, $op->operation(), $op->major()]);
            [$table,$field] = $op === Operation::Devices ? ['allowed_device','device_id'] : ['allowed_contact','contact_id'];
            $this->db->run("INSERT INTO $table SELECT organization_id, ?, $field FROM $table WHERE context_id = ?",
                [$context, $person->id]);
        }
        (new Accounts($this->db))->event($person->actor, 'assistant_allowed', $id);
        return $id;
    }

    public function check(string $id, string $session, string $client, string $org, string $resource): array
    {
        $row = $this->db->run("SELECT c.id, c.expires_at AS deadline, r.redirect_uri, r.kind
            FROM assistant_consent a JOIN access_context c ON c.id = a.context_id AND c.delegation_id = a.id
            JOIN access_context owner ON owner.id = a.owner_id AND owner.actor_id = c.represented_id
            JOIN web_login w ON w.context_id = owner.id
            JOIN login_session l ON l.id = w.login_id AND l.actor_id = owner.actor_id
                AND l.revoked_at IS NULL AND l.deadline > clock_timestamp()
            JOIN relying_party r ON r.id = c.client_id AND r.enabled AND r.kind = 'assistant'
            WHERE a.id = ? AND w.login_id = ? AND c.client_id = ? AND c.organization_id = ? AND a.resource = ?
            AND owner.organization_id = c.organization_id AND owner.expires_at > clock_timestamp()
            AND owner.revoked_at IS NULL FOR SHARE", [$id, $session, $client, $org, $resource])->fetch(PDO::FETCH_ASSOC);
        if (!$row || !(new CurrentAccess($this->db))->current($row['id'])->operations) {
            throw Fault::denied();
        }
        return $row;
    }

    public function listing(string $actor): array
    {
        return $this->db->run("SELECT a.id, r.name, coalesce(n.name,c.organization_id::text) AS organization,
                a.last_used_at, ch.peer_allowed, string_agg(o.operation, ', ' ORDER BY o.operation) AS tools
            FROM assistant_consent a JOIN access_context c ON c.id = a.context_id
            LEFT JOIN assistant_channel ch ON ch.consent_id=a.id
            JOIN relying_party r ON c.client_id = r.id JOIN allowed_operation o ON o.context_id = c.id
            LEFT JOIN organization_name n ON n.organization_id = c.organization_id
            WHERE c.represented_id = ? AND c.revoked_at IS NULL AND c.expires_at > clock_timestamp()
            GROUP BY a.id, r.name, n.name, c.organization_id, ch.peer_allowed ORDER BY organization, r.name", [$actor])->fetchAll(PDO::FETCH_ASSOC);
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
