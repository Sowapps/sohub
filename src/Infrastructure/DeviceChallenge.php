<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Infrastructure;

use InvalidArgumentException;
use PDO;
use Sowapps\SoHub\Application\Access;
use Sowapps\SoHub\Application\DeviceEnrollment;
use Sowapps\SoHub\Protocol\Fault;
use Symfony\Component\Uid\Uuid;

// Internal proof lifecycle. The identity adapter supplies authenticated context
// and candidate references. No HTTP, account policy or credential issuance here.
final readonly class DeviceChallenge
{
    public function __construct(
        private Database $db,
        private Access $access,
        private DeviceEnrollment $enrollment,
        private int $seconds,
        private int $attempts,
    ) {
        if ($seconds < 1 || $attempts < 1) {
            throw new InvalidArgumentException('Positive challenge lifetime and attempt budget required.');
        }
    }

    /** Return the random code once, only to the requesting installation client. */
    public function issue(string $contextId): array
    {
        return $this->db->transaction(function () use ($contextId) {
            [$caller, $device] = $this->origin($contextId);
            $secret = bin2hex(random_bytes(16));
            $id = $this->db->insert(<<<'SQL'
                INSERT INTO device_challenge (id, organization_id, context_id, session_id, actor_id, source_id,
                    represented_id, client_id, delegation_id, channel, source_device_id, source_revision, source_name,
                    code_digest, attempts_left, expires_at)
                VALUES (:id, :org, :context, :session, :actor, :source, :represented, :client, :delegation, :channel,
                    :device, :revision, :name, :digest, :attempts,
                    clock_timestamp() + make_interval(secs => :seconds))
                SQL, [
                    'org' => $caller->organization, 'context' => $caller->id, 'session' => $caller->session,
                    'actor' => $caller->actor, 'source' => $caller->source, 'device' => $device['id'],
                    'represented' => $caller->represented, 'client' => $caller->client,
                    'delegation' => $caller->delegation, 'channel' => $caller->channel,
                    'revision' => $device['revision'], 'name' => $device['name'],
                    'digest' => hash('sha256', $secret), 'attempts' => $this->attempts, 'seconds' => $this->seconds,
                ]);
            return ['id' => $id, 'code' => implode('-', str_split($secret, 4))];
        });
    }

    /** Candidate references must be supplied by a trusted local registration adapter. */
    public function prove(string $id, #[\SensitiveParameter] string $code, string $candidate, string $name): bool
    {
        if (strlen($id) !== 36 || strlen($candidate) !== 36 || !Uuid::isValid($id) || !Uuid::isValid($candidate)
            || strlen($name) > 256 || !preg_match('/\S/u', $name) || preg_match('/[\x00-\x1f\x7f-\x9f]/u', $name)) {
            return false;
        }
        return $this->db->transaction(function () use ($id, $code, $candidate, $name) {
            $row = $this->db->run(<<<'SQL'
                SELECT code_digest FROM device_challenge
                WHERE id = ? AND code_digest IS NOT NULL AND attempts_left > 0
                    AND expires_at > clock_timestamp() FOR UPDATE
                SQL, [$id])->fetch(PDO::FETCH_ASSOC);
            if (!$row) {
                return false;
            }
            $normalized = strlen($code) <= 64 ? strtolower(str_replace(['-', ' '], '', $code)) : '';
            if (!hash_equals($row['code_digest'], hash('sha256', $normalized))) {
                // Commit the failed attempt even though the proof is refused.
                $this->db->run('UPDATE device_challenge SET attempts_left = attempts_left - 1,
                    code_digest = CASE WHEN attempts_left = 1 THEN NULL ELSE code_digest END WHERE id = ?', [$id]);
                return false;
            }
            return $this->db->run('UPDATE device_challenge SET candidate_id = ?, candidate_name = ?, code_digest = NULL
                WHERE id = ? AND expires_at > clock_timestamp()', [$candidate, $name, $id])->rowCount() === 1;
        });
    }

    public function preview(string $contextId, string $id): array
    {
        return $this->db->transaction(function () use ($contextId, $id) {
            [, $row] = $this->ready($contextId, $id);
            return [
                'organization_id' => $row['organization_id'],
                'source' => ['id' => $row['source_device_id'], 'name' => $row['source_name']],
                'candidate' => ['id' => $row['candidate_id'], 'name' => $row['candidate_name']],
            ];
        });
    }

    public function consume(string $contextId, string $id, string $expectedCandidate): void
    {
        $this->db->transaction(function () use ($contextId, $id, $expectedCandidate) {
            [$caller, $row] = $this->ready($contextId, $id);
            if ($row['candidate_id'] !== $expectedCandidate) {
                throw Fault::hidden();
            }
            $this->enrollment->attach($caller, $expectedCandidate, $row['candidate_name']);
            if (!$this->db->run('UPDATE device_challenge SET consumed_at = clock_timestamp()
                WHERE id = ? AND expires_at > clock_timestamp() AND consumed_at IS NULL', [$id])->rowCount()) {
                throw Fault::hidden();
            }
            $this->access->current($contextId);
        });
    }

    private function ready(string $contextId, string $id): array
    {
        [$caller, $device] = $this->origin($contextId);
        $row = $this->db->run(<<<'SQL'
            SELECT * FROM device_challenge WHERE id = ? AND context_id = ? AND organization_id = ?
                AND actor_id = ? AND session_id = ? AND source_id = ? AND source_device_id = ?
                AND source_revision = ? AND source_name = ? AND candidate_id IS NOT NULL
                AND expires_at > clock_timestamp() AND consumed_at IS NULL FOR UPDATE
            SQL, [$id, $contextId, $caller->organization, $caller->actor, $caller->session, $caller->source,
                $device['id'], $device['revision'], $device['name']])->fetch(PDO::FETCH_ASSOC);
        if (!$row || $row['represented_id'] !== $caller->represented || $row['client_id'] !== $caller->client
            || $row['delegation_id'] !== $caller->delegation || $row['channel'] !== $caller->channel) {
            throw Fault::hidden();
        }
        return [$caller, $row];
    }

    private function origin(string $contextId): array
    {
        $caller = $this->access->current($contextId);
        $this->enrollment->authorize($caller);
        $device = $this->db->run(<<<'SQL'
            SELECT d.id, d.revision, d.name FROM contact_point p JOIN device d ON d.id = p.device_id
            CROSS JOIN installation i
            WHERE p.id = ? AND d.organization_id = ? AND d.revoked_at IS NULL AND NOT i.device_addition_closed
            FOR SHARE OF d, i
            SQL, [$caller->source, $caller->organization])->fetch(PDO::FETCH_ASSOC);
        if (!$device) {
            throw Fault::denied();
        }
        return [$caller, $device];
    }
}
