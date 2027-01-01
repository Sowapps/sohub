<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Infrastructure;

use PDO;
use Sowapps\SoHub\Application\Context;
use Sowapps\SoHub\Protocol\Fault;
use Sowapps\SoHub\Protocol\Operation;
use stdClass;

final readonly class PageCursor
{
    private array $scope;
    public int $limit;

    public function __construct(
        private Database $db,
        Context $caller,
        Operation $operation,
        private stdClass $filter,
    ) {
        $this->limit = $filter->limit ?? 25;
        $query = [$filter->query ?? '', $filter->conversation_id ?? null];
        if (isset($filter->contact_point_id)) {
            $query[] = $filter->contact_point_id;
        }
        if (isset($filter->sessions)) {
            $query[] = ['sessions'=>$filter->sessions];
        }
        if (isset($filter->category)) {
            $query[] = ['category'=>$filter->category];
        }
        $this->scope = [
            'context' => $caller->id,
            'operation' => $operation->operation(), 'major' => $operation->major(),
            'query' => json_encode($query, JSON_THROW_ON_ERROR),
        ];
    }

    public function after(): ?array
    {
        if (!isset($this->filter->cursor)) {
            return null;
        }
        $row = $this->db->run(<<<'SQL'
            SELECT last_id, last_at FROM list_cursor
            WHERE id = :cursor AND context_id = :context AND operation = :operation
                AND major = :major AND query = :query AND expires_at > clock_timestamp()
            SQL, $this->scope + ['cursor' => $this->filter->cursor])->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            throw Fault::invalid();
        }
        return $row;
    }

    // The query fetches one extra row to establish whether another page exists.
    public function finish(array &$items, ?int $capacity = null): array
    {
        $limit = min($this->limit, $capacity ?? $this->limit);
        if (count($items) <= $limit) {
            return [];
        }
        $items = array_slice($items, 0, $limit);
        $last = end($items);
        $cursor = $this->db->insert(<<<'SQL'
            INSERT INTO list_cursor (id, context_id, operation, major, query, last_id, last_at, expires_at)
            VALUES (:id, :context, :operation, :major, :query, :last, :time, clock_timestamp() + interval '10 minutes')
            SQL, $this->scope + ['last' => $last['id'], 'time' => $last['created_at'] ?? null]);
        return ['next_cursor' => $cursor];
    }
}
