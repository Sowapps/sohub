<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Infrastructure;

use Sowapps\SoHub\Http\IdentityProvider;
use Sowapps\SoHub\Protocol\Operation;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Uid\Uuid;

final readonly class BearerIdentity implements IdentityProvider
{
    public function __construct(private Database $db, private string $resource = '') {}

    private static function headers(Request $request, string $audience): ?array
    {
        $headers = $request->headers->all('authorization');
        if ($request->headers->has('x-sohub-authorization')) {
            // Only the configured Forge gateway may consume the outer authorization.
            // Never choose between bearer tokens or fall back on a malformed inner header.
            $inner = $request->headers->all('x-sohub-authorization');
            $origin = $request->getSchemeAndHttpHost();
            $path = $request->getPathInfo();
            if (getenv('SOHUB_FORGE_EDGE_AUTH') !== '1'
                || !(($audience === 'api' && $origin === 'https://sohub.forge.sowapps.com' && str_starts_with($path, '/api/v1/'))
                    || ($audience === 'mcp' && $origin === 'https://sohub-mcp.forge.sowapps.com' && $path === '/mcp'))
                || ($headers && (count($headers) !== 1 || !preg_match('/^Basic ([A-Za-z0-9+\/]+=*)$/D', $headers[0], $basic)
                    || !str_contains((string) base64_decode($basic[1], true), ':')))
                || count($inner) !== 1 || !preg_match('/^Bearer sh_[a-f0-9]{64}$/D', $inner[0])) {
                return null;
            }
            $headers = $inner;
        }
        return $headers;
    }

    public static function workstation(Request $request): ?string
    {
        $headers = self::headers($request, 'api');
        return $headers && count($headers) === 1 && preg_match('/^Bearer (sh_[a-f0-9]{64})$/D', $headers[0], $match)
            ? hash('sha256', $match[1]) : null;
    }

    public function authenticate(Request $request, string $audience): ?string
    {
        $headers = self::headers($request, $audience);
        if (!$headers) return null;
        // A private connector can further restrict a bearer. The header never establishes identity.
        $client = $request->headers->all('x-sohub-assistant-client');
        if ($client && (count($client) !== 1 || !Uuid::isValid($client[0]))) return null;
        if ($this->resource && $audience === 'mcp' && count($headers) === 1
            && preg_match('/^Bearer ([a-zA-Z0-9_-]{43})$/D', $headers[0], $token)) {
            return $this->db->run("UPDATE assistant_consent a SET last_used_at = clock_timestamp()
                FROM app_token t JOIN app_grant g ON g.id = t.grant_id, access_context c
                WHERE t.digest = ? AND t.kind = 'access' AND t.deadline > clock_timestamp()
                AND g.revoked_at IS NULL AND a.id = g.consent_id AND a.resource = ?
                AND (a.account_login_id IS NULL OR a.account_login_id = g.login_id)
                AND g.client_id = COALESCE(CAST(? AS uuid), g.client_id)
                AND c.id = a.context_id AND c.delegation_id = a.id
                AND c.client_id = g.client_id AND c.organization_id = g.organization_id
                AND c.revoked_at IS NULL AND c.expires_at > clock_timestamp() RETURNING a.context_id",
                [hash('sha256', $token[1]), $this->resource, $client[0] ?? null])->fetchColumn() ?: null;
        }
        if ($client) return null;
        if (count($headers) !== 1 || !preg_match('/^Bearer (sh_[a-f0-9]{64})$/D', $headers[0], $match)) {
            return null;
        }
        // Only action routes, the exact file read and scoped capture exchanges share the session's MCP identity.
        // All other MCP credentials and all other API routes retain their original audience.
        $session = $audience === 'api' && (in_array($request->getPathInfo(), [
            Operation::Declare->path(), Operation::Tasks->path(), Operation::UpdateTask->path(),
        ], true) || ($request->getRealMethod() === 'GET' && preg_match(
            '~^/api/v1/form-files/[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$~D',$request->getPathInfo()
        )) || (in_array($request->getRealMethod(), ['GET','POST'], true) && preg_match(
            '~^/api/v1/saved-captures/[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$~D',$request->getPathInfo()
        )));
        $id = $this->db->run(<<<'SQL'
            SELECT k.context_id FROM managed_credential k
            JOIN access_context c ON c.id = k.context_id
            JOIN organization o ON o.id = c.organization_id AND o.enabled
            JOIN membership m ON m.organization_id = o.id AND m.actor_id = c.actor_id AND m.enabled
            WHERE k.fingerprint = ? AND k.audience = ? AND (NOT ?::boolean OR k.kind='session') AND c.revoked_at IS NULL
                AND c.expires_at > clock_timestamp()
            SQL, [hash('sha256', $match[1]), $session ? 'mcp' : $audience, $session ? 'true' : 'false'])->fetchColumn();
        return $id ?: null;
    }
}
