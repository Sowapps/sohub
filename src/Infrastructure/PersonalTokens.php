<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Infrastructure;

use PDO;
use Sowapps\SoHub\Application\Context;
use Sowapps\SoHub\Protocol\Fault;
use Sowapps\SoHub\Protocol\Operation;
use stdClass;
use Symfony\Component\Uid\Uuid;

final readonly class PersonalTokens
{
    public function __construct(private Database $db) {}

    public function issue(Context $owner, stdClass $data): array
    {
        $op = Operation::from($data->operation);
        if (!in_array($op, $owner->operations, true)) {
            throw Fault::denied();
        }
        if (count(array_unique($data->targets)) !== count($data->targets)) {
            throw Fault::invalid();
        }
        $access = new CurrentAccess($this->db);
        foreach ($data->targets as $id) {
            if ($op === Operation::Contacts) {
                $access->target($owner, $id);
            } elseif (!$this->db->run(<<<'SQL'
                SELECT 1 FROM allowed_device g JOIN device d ON d.id = g.device_id
                WHERE g.context_id = ? AND d.organization_id = ? AND d.id = ? AND d.revoked_at IS NULL
                    AND (d.owner_id IS NULL OR d.owner_id = ?) FOR SHARE
                SQL, [$owner->id, $owner->organization, $id, $owner->actor])->fetchColumn()) {
                throw Fault::hidden();
            }
        }
        $actor = (string) Uuid::v7();
        $this->db->run('INSERT INTO membership (organization_id, actor_id) VALUES (?, ?)', [$owner->organization, $actor]);
        $result = (new Credentials($this->db))->issue($owner, 'personal', $data->audience, $data->name,
            $data->valid_until, $actor, null, [$op], $owner->actor);
        $id = $result['id'];
        $this->db->run('INSERT INTO personal_scope VALUES (?, ?, ?::uuid[])',
            [$id, $op->value, '{'.implode(',', $data->targets).'}']);
        $table = $op === Operation::Devices ? 'allowed_device' : 'allowed_contact';
        $this->db->run("INSERT INTO $table SELECT ?, context_id, unnest(targets) FROM personal_scope WHERE context_id = ?",
            [$owner->organization, $id]);
        return $result;
    }

    public function permission(string $contextId): Operation
    {
        $value = $this->db->run(<<<'SQL'
            SELECT s.operation FROM personal_scope s
            JOIN managed_credential k ON k.context_id = s.context_id
            JOIN access_context c ON c.id = s.context_id AND c.channel = 'personal'
            JOIN access_context owner ON owner.id = k.issuer_id AND owner.actor_id = c.represented_id
            JOIN person_access p ON p.actor_id = owner.actor_id AND p.usable
            JOIN allowed_operation a ON a.context_id = k.issuer_id AND (a.operation || '.v' || a.major) = s.operation
            WHERE s.context_id = ? FOR SHARE OF s, a, p
            SQL, [$contextId])->fetchColumn();
        return $value ? Operation::from($value) : throw Fault::denied();
    }

    public function listing(Context $owner, stdClass $filter): array
    {
        $cursor = new PageCursor($this->db, $owner, Operation::Tokens, $filter);
        $after = $cursor->after()['last_id'] ?? null;
        $items = $this->db->run(<<<'SQL'
            SELECT c.id, k.label AS name, k.audience, s.operation, to_json(s.targets) AS targets,
                to_char(c.expires_at, 'YYYY-MM-DD"T"HH24:MI:SS"Z"') AS valid_until,
                to_char(k.last_used_at, 'YYYY-MM-DD"T"HH24:MI:SS"Z"') AS last_used_at
            FROM access_context c JOIN managed_credential k ON k.context_id = c.id
            JOIN personal_scope s ON s.context_id = c.id
            WHERE k.kind = 'personal' AND c.organization_id = ? AND c.represented_id = ?
                AND c.revoked_at IS NULL AND (?::uuid IS NULL OR c.id > ?)
            ORDER BY c.id LIMIT ?
            SQL, [$owner->organization, $owner->actor, $after, $after, $cursor->limit + 1])->fetchAll(PDO::FETCH_ASSOC);
        $page = $cursor->finish($items);
        foreach ($items as $index => $item) {
            $items[$index]['targets'] = json_decode($item['targets'], true, flags: JSON_THROW_ON_ERROR);
            if ($item['last_used_at'] === null) {
                unset($items[$index]['last_used_at']);
            }
        }
        return ['items' => $items] + $page;
    }

    public function withdraw(Context $owner, string $id): array
    {
        $removed = $this->db->run(<<<'SQL'
            UPDATE access_context c SET revoked_at = clock_timestamp()
            FROM managed_credential k WHERE k.context_id = c.id AND k.kind = 'personal'
                AND c.organization_id = ? AND c.represented_id = ? AND c.id = ? AND c.revoked_at IS NULL
            RETURNING c.id
            SQL, [$owner->organization, $owner->actor, $id])->fetchColumn();
        return ['id' => $removed ?: throw Fault::hidden()];
    }
}
