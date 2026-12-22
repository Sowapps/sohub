<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Infrastructure;

use PDO;
use Sowapps\SoHub\Application\Context;
use Sowapps\SoHub\Application\Directory;
use Sowapps\SoHub\Protocol\Fault;
use Sowapps\SoHub\Protocol\Operation;
use stdClass;

final readonly class DirectoryQuery implements Directory
{
    public function __construct(private Database $db) {}

    public function page(Context $caller, Operation $operation, stdClass $filter): array
    {
        $limit = $filter->limit ?? 25;
        $scope = ['context' => $caller->id, 'operation' => $operation->value, 'query' => $filter->query ?? ''];
        $params = ['context' => $caller->id, 'query' => $scope['query'], 'organization' => $caller->organization];
        $sql = match ($operation) {
            Operation::Devices => <<<'SQL'
                SELECT r.id, r.revision, r.name,
                    CASE WHEN r.owner_id IS NULL THEN 'organization' ELSE 'person' END AS owner_kind
                FROM device r JOIN allowed_device g ON g.device_id = r.id
                WHERE r.revoked_at IS NULL AND (r.owner_id IS NULL OR r.owner_id = :person)
                SQL,
            Operation::Contacts => <<<'SQL'
                SELECT r.id, r.revision, r.name, r.capabilities, r.availability,
                    to_char(r.observed_at, 'YYYY-MM-DD"T"HH24:MI:SS"Z"') AS observed_at
                FROM contact_point r JOIN allowed_contact g ON g.contact_id = r.id
                JOIN membership m ON m.organization_id = r.organization_id AND m.actor_id = r.actor_id AND m.enabled
                LEFT JOIN device d ON d.id = r.device_id
                WHERE r.ended_at IS NULL AND d.revoked_at IS NULL
                SQL,
        };
        if ($operation === Operation::Devices) {
            $params['person'] = $caller->represented ?? $caller->actor;
        }
        $sql .= ' AND g.context_id = :context AND r.organization_id = :organization'
            .' AND strpos(lower(r.name), lower(:query)) > 0';
        if (isset($filter->cursor)) {
            $last = $this->db->run(<<<'SQL'
                SELECT last_id FROM list_cursor
                WHERE id = :cursor AND context_id = :context AND operation = :operation
                    AND major = 1 AND query = :query AND expires_at > clock_timestamp()
                SQL, $scope + ['cursor' => $filter->cursor])->fetchColumn();
            if (!$last) {
                throw Fault::invalid();
            }
            $params['last'] = $last;
            $sql .= ' AND r.id > :last';
        }
        $params['size'] = $limit + 1;
        $items = $this->db->run($sql.' ORDER BY r.id LIMIT :size', $params)->fetchAll(PDO::FETCH_ASSOC);
        $result = [];
        if (count($items) > $limit) {
            array_pop($items);
            $result['next_cursor'] = $this->db->insert(<<<'SQL'
                INSERT INTO list_cursor (id, context_id, operation, major, query, last_id, expires_at)
                VALUES (:id, :context, :operation, 1, :query, :last, clock_timestamp() + interval '10 minutes')
                SQL, $scope + ['last' => end($items)['id']]);
        }
        foreach ($items as $index => $item) {
            if (isset($item['capabilities'])) {
                $items[$index]['capabilities'] = json_decode($item['capabilities'], flags: JSON_THROW_ON_ERROR);
                if ($item['observed_at'] === null) {
                    unset($items[$index]['observed_at']);
                }
            }
        }
        return ['items' => $items] + $result;
    }
}
