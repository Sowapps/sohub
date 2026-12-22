<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Infrastructure;

use PDO;
use Psr\Clock\ClockInterface;
use Symfony\Component\Clock\Clock;
use Sowapps\SoHub\Application\AuditLog;
use Sowapps\SoHub\Application\Context;
use Sowapps\SoHub\Application\Outcome;
use Sowapps\SoHub\Protocol\Fault;
use Sowapps\SoHub\Protocol\Operation;
use Symfony\Component\Uid\Uuid;
use UnexpectedValueException;

// One ordered stream per organization. An authenticated range detects
// missing records, including the tail. Independent seals allow prefix expiry.
final readonly class OrganizationAudit implements AuditLog
{
    public function __construct(
        private Database $db,
        private AuditKeys $keys,
        private ClockInterface $clock = new Clock(),
    ) {}

    public function record(Context $actor, Operation $operation, Outcome|Fault $result): void
    {
        $org = $actor->organization;
        [$retired, $sequence] = $this->range($org, true);
        $reference = $result instanceof Outcome ? ($result->result['id'] ?? null) : null;
        $metadata = json_encode([
            'actor' => $this->alias($org, $actor->actor),
            'represented' => $this->alias($org, $actor->represented),
            'client' => $actor->client, 'session' => $actor->session, 'delegation' => $actor->delegation,
            'source' => $actor->source, 'channel' => $actor->channel,
            'operation' => $operation->operation(), 'major' => $operation->major(),
            'result' => $result instanceof Fault ? $result->reason : ($result->created ? 'accepted' : 'ok'),
            'reference' => $reference,
        ], JSON_THROW_ON_ERROR);
        $time = $this->clock->now()->format('U.u');
        ++$sequence;
        $this->db->run('INSERT INTO audit_event (organization_id, sequence, recorded_at, metadata, seal)
            VALUES (?, ?, to_timestamp(?), ?, ?)', [$org, $sequence, $time, $metadata,
            $this->seal($org, ['event', $sequence, $time, $metadata])]);
        $this->saveRange($org, $retired, $sequence);
    }

    /** Verify a bounded page in a consistent snapshot. No content is exported. */
    public function verify(string $org, ?int $after = null): array
    {
        return $this->db->transaction(function () use ($org, $after) {
            $this->db->run('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');
            [$retired, $last] = $this->range($org, false);
            $start = $after ?? $retired;
            if ($start < $retired || $start > $last) {
                throw new UnexpectedValueException('Audit position unavailable.');
            }
            $end = min($start + 500, $last);
            $this->check($org, $start, $end);
            return ['verified' => $end - $start, 'next' => $end < $last ? $end : null];
        });
    }

    /** Maintenance only. The caller supplies the organization's retention period. */
    public function expire(string $org, int $days): int
    {
        if ($days < 1) {
            throw new \InvalidArgumentException('A positive retention period is required.');
        }
        return $this->db->transaction(function () use ($org, $days) {
            [$retired, $last] = $this->range($org, true);
            $end = $this->check($org, $retired, min($retired + 500, $last), $days);
            if ($end > $retired) {
                $this->db->run('DELETE FROM audit_event WHERE organization_id = ? AND sequence <= ?', [$org, $end]);
                $this->saveRange($org, $end, $last);
            }
            return $end - $retired;
        });
    }

    private function check(string $org, int $start, int $end, ?int $days = null): int
    {
        $events = $this->db->run(<<<'SQL'
            SELECT sequence, extract(epoch FROM recorded_at)::text AS recorded, metadata, seal,
                recorded_at < statement_timestamp() - make_interval(days => ?) AS expired
            FROM audit_event WHERE organization_id = ? AND sequence > ? AND sequence <= ? ORDER BY sequence
            SQL, [$days, $org, $start, $end]);
        $through = $start;
        while ($event = $events->fetch(PDO::FETCH_ASSOC)) {
            ++$start;
            if ($event['sequence'] !== $start || !hash_equals($this->seal($org, [
                'event', $start, $event['recorded'], $event['metadata'],
            ]), $event['seal'])) {
                throw new UnexpectedValueException('Audit event mismatch.');
            }
            if ($event['expired'] && $through === $start - 1) {
                ++$through;
            }
        }
        if ($start !== $end) {
            throw new UnexpectedValueException('Audit event missing.');
        }
        return $through;
    }

    private function alias(string $org, ?string $actor): ?string
    {
        if ($actor === null) {
            return null;
        }
        // The stream lock serializes inserts for the same organization.
        $row = $this->db->run('SELECT alias, seal FROM audit_identity WHERE organization_id = ? AND actor_id = ? FOR SHARE',
            [$org, $actor])->fetch(PDO::FETCH_ASSOC);
        if ($row) {
            if (!hash_equals($this->seal($org, ['actor', $actor, $row['alias']]), $row['seal'])) {
                throw new UnexpectedValueException('Audit alias mismatch.');
            }
            return $row['alias'];
        }
        $alias = (string) Uuid::v4();
        $this->db->run('INSERT INTO audit_identity (organization_id, actor_id, alias, seal) VALUES (?, ?, ?, ?)',
            [$org, $actor, $alias, $this->seal($org, ['actor', $actor, $alias])]);
        return $alias;
    }

    private function range(string $org, bool $lock): array
    {
        $row = $this->db->run('SELECT retired, sequence, seal FROM organization_audit WHERE organization_id = ?'
            .($lock ? ' FOR UPDATE' : ''), [$org])->fetch(PDO::FETCH_ASSOC);
        if (!$row || ($row['sequence'] > 0 && !hash_equals(
            $this->seal($org, ['range', $row['retired'], $row['sequence']]), $row['seal'],
        ))) {
            throw new UnexpectedValueException('Audit range unavailable.');
        }
        $edges = $this->db->run('SELECT min(sequence) AS first, max(sequence) AS last
            FROM audit_event WHERE organization_id = ?', [$org])->fetch(PDO::FETCH_ASSOC);
        $empty = $row['sequence'] === $row['retired'];
        if ($edges['first'] !== ($empty ? null : $row['retired'] + 1)
            || $edges['last'] !== ($empty ? null : $row['sequence'])) {
            throw new UnexpectedValueException('Unexpected audit record.');
        }
        return [$row['retired'], $row['sequence']];
    }

    private function saveRange(string $org, int $retired, int $sequence): void
    {
        $this->db->run('UPDATE organization_audit SET retired = ?, sequence = ?, seal = ? WHERE organization_id = ?',
            [$retired, $sequence, $this->seal($org, ['range', $retired, $sequence]), $org]);
    }

    private function seal(string $org, array $fields): string
    {
        $data = json_encode(['sohub.audit.v1', $org, ...$fields], JSON_THROW_ON_ERROR);
        $key = $this->keys->forOrganization($org);
        if (strlen($key) !== SODIUM_CRYPTO_AUTH_KEYBYTES) {
            throw new UnexpectedValueException('Audit key unavailable.');
        }
        return sodium_bin2hex(sodium_crypto_auth($data, $key));
    }
}
