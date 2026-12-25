<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Identity;

use PDO;
use Sowapps\SoHub\Infrastructure\Database;

final readonly class PersonalData
{
    public function __construct(private Database $db) {}

    /** Use explicit projections. Never serialize a credential, a contact graph or the other side of a conversation. */
    public function export(string $login): array
    {
        return $this->db->transaction(function () use ($login) {
            $person = (new Accounts($this->db))->person($login);
            $actor = $person['actor_id'];
            $query = fn (string $sql) => $this->db->run($sql, [$actor])->fetchAll(PDO::FETCH_ASSOC);
            $data = ['profile' => array_intersect_key($person, array_flip(['name','email','actor_id'])),
                'organizations' => $query('SELECT m.organization_id, n.name FROM membership m
                    JOIN organization o ON o.id = m.organization_id AND o.enabled
                    LEFT JOIN organization_name n ON n.organization_id = m.organization_id
                    WHERE m.actor_id = ? AND m.enabled ORDER BY m.organization_id'),
                'devices' => $query('SELECT d.organization_id, d.name, d.revoked_at FROM device d
                    JOIN membership m ON m.actor_id = d.owner_id AND m.organization_id = d.organization_id AND m.enabled
                    JOIN organization o ON o.id = d.organization_id AND o.enabled WHERE d.owner_id = ? ORDER BY d.id'),
                'messages' => $query('SELECT m.organization_id, m.created_at, m.content FROM message m
                    JOIN organization o ON o.id = m.organization_id AND o.enabled
                    JOIN membership a ON a.organization_id = o.id AND a.actor_id = m.actor_id AND a.enabled
                    WHERE m.actor_id = ? AND m.represented_id IS NULL ORDER BY m.created_at, m.id'),
                'timing' => $query('SELECT t.organization_id, t.mode, count(*) AS entries
                    FROM message_timing t LEFT JOIN membership m ON m.organization_id = t.organization_id AND m.actor_id = t.actor_id
                    LEFT JOIN organization o ON o.id = t.organization_id
                    WHERE t.actor_id = ? AND (t.organization_id IS NULL OR (o.enabled AND m.enabled))
                    GROUP BY t.organization_id, t.mode ORDER BY t.organization_id, t.mode'),
                'filed_sessions' => $query('SELECT organization_id, count(*) AS sessions FROM session_filed WHERE actor_id = ?
                    GROUP BY organization_id ORDER BY organization_id'),
                'quota' => $query('SELECT provider, account, window_minutes, used, renews_at, observed_at FROM quota_reading
                    WHERE actor_id = ? ORDER BY provider, account, window_minutes'),
                'sessions' => $query('SELECT created_at, deadline, revoked_at FROM login_session WHERE actor_id = ?
                    ORDER BY created_at'),
                'events' => $query('SELECT occurred_at, event FROM login_event WHERE actor_id = ? ORDER BY sequence'),
                'apps' => $query('SELECT r.name FROM app_permission p JOIN relying_party r ON p.client_id = r.id
                    WHERE p.actor_id = ? AND r.enabled ORDER BY r.name'),
                'assistants' => array_map(static fn ($g) => array_diff_key($g, ['id' => true]),
                    (new Delegations($this->db))->listing($actor)),
            ];
            foreach ($data['messages'] as &$message) {
                $message['content'] = json_decode($message['content'], true, flags: JSON_THROW_ON_ERROR);
            }
            (new Accounts($this->db))->event($actor, 'personal_export');
            return $data;
        });
    }
}
