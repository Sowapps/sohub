<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Infrastructure;

use Sowapps\SoHub\Http\Mcp\LegacySessions;
use Symfony\Component\Uid\Uuid;

final readonly class McpSessions implements LegacySessions
{
    public function __construct(private Database $db) {}

    public function open(string $contextId): string
    {
        return $this->db->insert(<<<'SQL'
            INSERT INTO mcp_session (id, context_id, expires_at)
            SELECT :id, id, expires_at FROM access_context
            WHERE id = :context AND revoked_at IS NULL AND expires_at > clock_timestamp() FOR SHARE
            SQL, ['context' => $contextId]);
    }

    public function resume(string $contextId, string $sessionId, bool $initialize): bool
    {
        if (!Uuid::isValid($sessionId) || strlen($sessionId) !== 36) {
            return false;
        }
        $query = $initialize
            ? 'UPDATE mcp_session SET initialized = true WHERE id = ? AND context_id = ? AND expires_at > clock_timestamp() RETURNING 1'
            : 'SELECT 1 FROM mcp_session WHERE id = ? AND context_id = ? AND expires_at > clock_timestamp() AND initialized';
        return (bool) $this->db->run($query, [$sessionId, $contextId])->fetchColumn();
    }

    public function close(string $contextId, string $sessionId): bool
    {
        return Uuid::isValid($sessionId) && strlen($sessionId) === 36 && $this->db->run(
            'DELETE FROM mcp_session WHERE id = ? AND context_id = ?', [$sessionId, $contextId],
        )->rowCount() === 1;
    }
}
