<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Infrastructure;

use PDO;
use PDOException;
use Sowapps\SoHub\Application\Context;
use Sowapps\SoHub\Protocol\Fault;
use Sowapps\SoHub\Protocol\Operation;
use stdClass;

final readonly class Administration
{
    public function __construct(private Database $db) {}

    public function read(Context $caller, Operation $operation, stdClass $filter): array
    {
        if ($operation === Operation::Locks) {
            return $this->db->run('SELECT id, revision, registration_closed, device_addition_closed FROM installation')
                ->fetch(PDO::FETCH_ASSOC) ?: throw Fault::unavailable();
        }
        $cursor = new PageCursor($this->db, $caller, $operation, $filter);
        $after = $cursor->after()['last_id'] ?? null;
        $items = $this->db->run(<<<'SQL'
            SELECT m.actor_id AS id, m.revision, m.enabled, a.actor_id IS NOT NULL AS administrator,
                m.actor_id = ? AS self
            FROM membership m JOIN person_access p ON p.actor_id = m.actor_id
            LEFT JOIN organization_administrator a ON a.organization_id = m.organization_id AND a.actor_id = m.actor_id
            WHERE m.organization_id = ? AND (?::uuid IS NULL OR m.actor_id > ?) ORDER BY m.actor_id LIMIT ?
            SQL, [$caller->actor, $caller->organization, $after, $after,
                $cursor->limit + 1])->fetchAll(PDO::FETCH_ASSOC);
        $page = $cursor->finish($items);
        return ['items' => $items] + $page;
    }

    public function update(Context $caller, Operation $operation, stdClass $write): array
    {
        $data = $write->input;
        if ($operation === Operation::SetLocks) {
            $id = $this->db->run('UPDATE installation SET registration_closed = ?, device_addition_closed = ?,
                revision = revision + 1 WHERE revision = ? RETURNING id',
                [(int) $data->registration_closed, (int) $data->device_addition_closed, $write->expected_revision])
                ->fetchColumn();
            return ['id' => $id ?: throw self::stale()];
        }
        $actor = $data->actor_id;
        $pair = [$caller->organization, $actor];
        $member = $this->db->run('SELECT m.revision, m.enabled, p.usable FROM membership m
            JOIN person_access p ON p.actor_id = m.actor_id
            WHERE m.organization_id = ? AND m.actor_id = ? FOR UPDATE OF m FOR SHARE OF p', $pair)
            ->fetch(PDO::FETCH_ASSOC);
        if (!$member) {
            throw Fault::hidden();
        }
        if ($member['revision'] !== $write->expected_revision) {
            throw self::stale();
        }
        $result = ['id' => $actor];
        if ($operation === Operation::Membership) {
            $this->db->run('UPDATE membership SET enabled = ?, revision = revision + 1
                WHERE organization_id = ? AND actor_id = ?', [(int) $data->enabled, ...$pair]);
            $result['disconnected'] = !$data->enabled && $caller->actor === $actor;
        } else {
            if ($data->administrator && (!$member['enabled'] || !$member['usable'])) {
                throw self::stale();
            }
            $this->db->run($data->administrator
                ? 'INSERT INTO organization_administrator VALUES (?, ?) ON CONFLICT DO NOTHING'
                : 'DELETE FROM organization_administrator WHERE organization_id = ? AND actor_id = ?', $pair);
            $this->db->run('UPDATE membership SET revision = revision + 1 WHERE organization_id = ? AND actor_id = ?', $pair);
        }
        try {
            // Check before returning a receipt, including concurrent administrator removals.
            $this->db->run('SET CONSTRAINTS guard_membership, guard_administrator IMMEDIATE');
        } catch (PDOException $error) {
            if ($error->getCode() === '23514') {
                throw new Fault('last_administrator', 409, 'Keep an active administrator.');
            }
            throw $error;
        }
        return $result;
    }

    private static function stale(): Fault
    {
        return new Fault('stale_revision', 409, 'Review the current settings.');
    }
}
