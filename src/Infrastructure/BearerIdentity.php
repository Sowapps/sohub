<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Infrastructure;

use Sowapps\SoHub\Http\IdentityProvider;
use Symfony\Component\HttpFoundation\Request;

final readonly class BearerIdentity implements IdentityProvider
{
    public function __construct(private Database $db, private string $resource = '') {}

    public function authenticate(Request $request, string $audience): ?string
    {
        $headers = $request->headers->all('authorization');
        if ($this->resource && $audience === 'mcp' && count($headers) === 1
            && preg_match('/^Bearer ([a-zA-Z0-9_-]{43})$/D', $headers[0], $token)) {
            return $this->db->run("UPDATE assistant_consent a SET last_used_at = clock_timestamp()
                FROM app_token t JOIN app_grant g ON g.id = t.grant_id, access_context c
                WHERE t.digest = ? AND t.kind = 'access' AND t.deadline > clock_timestamp()
                AND g.revoked_at IS NULL AND a.id = g.consent_id AND a.resource = ?
                AND c.id = a.context_id AND c.client_id = g.client_id AND c.organization_id = g.organization_id
                AND c.revoked_at IS NULL AND c.expires_at > clock_timestamp() RETURNING a.context_id",
                [hash('sha256', $token[1]), $this->resource])->fetchColumn() ?: null;
        }
        if (count($headers) !== 1 || !preg_match('/^Bearer (sh_[a-f0-9]{64})$/D', $headers[0], $match)) {
            return null;
        }
        // Every operation checks current membership and grants again inside its transaction.
        $id = $this->db->run(<<<'SQL'
            SELECT k.context_id FROM managed_credential k
            JOIN access_context c ON c.id = k.context_id
            JOIN organization o ON o.id = c.organization_id AND o.enabled
            JOIN membership m ON m.organization_id = o.id AND m.actor_id = c.actor_id AND m.enabled
            WHERE k.fingerprint = ? AND k.audience = ? AND c.revoked_at IS NULL
                AND c.expires_at > clock_timestamp()
            SQL, [hash('sha256', $match[1]), $audience])->fetchColumn();
        return $id ?: null;
    }
}
