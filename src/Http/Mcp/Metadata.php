<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Http\Mcp;

use stdClass;
use Symfony\Component\HttpFoundation\HeaderBag;

final class Metadata
{
    public const string MODERN = '2026-07-28';
    public const string LEGACY = '2025-11-25';
    public const array VERSIONS = [self::MODERN, self::LEGACY];
    public const string PREFIX = 'io.modelcontextprotocol/';

    public static function modern(HeaderBag $headers, string $method, stdClass $params): bool
    {
        $meta = $params->_meta ?? null;
        if (property_exists($params, '_meta') && !$meta instanceof stdClass) {
            throw RpcError::params();
        }
        $version = $headers->get('MCP-Protocol-Version');
        if (($version === self::LEGACY || ($version === null && $method === 'initialize'))
            && !$headers->has('Mcp-Method') && !$headers->has('Mcp-Name')
            && !array_intersect_key((array) $meta, array_flip([
                self::PREFIX.'protocolVersion', self::PREFIX.'clientCapabilities', self::PREFIX.'clientInfo',
            ]))) {
            return false;
        }
        $bodyVersion = $meta->{self::PREFIX.'protocolVersion'} ?? null;
        if ($version === null || $headers->get('Mcp-Method') !== $method) {
            throw RpcError::headers();
        }
        if (!is_string($bodyVersion)) {
            throw RpcError::params();
        }
        if ($version !== $bodyVersion || $headers->has('Mcp-Session-Id')) {
            throw RpcError::headers();
        }
        if ($version !== self::MODERN) {
            if ($version === self::LEGACY) {
                throw RpcError::headers();
            }
            throw new RpcError(-32022, 'Unsupported protocol version', 400, [
                'supported' => self::VERSIONS, 'requested' => $version,
            ]);
        }
        if (!(($meta->{self::PREFIX.'clientCapabilities'} ?? null) instanceof stdClass)) {
            throw RpcError::params();
        }
        if (property_exists($meta, self::PREFIX.'clientInfo')) {
            self::client($meta->{self::PREFIX.'clientInfo'});
        }
        // Event clients may mirror params.name. When present it must agree
        // with the body, just like the mandatory routing fields on tool calls.
        $mirroredEvent = $headers->has('Mcp-Name')
            && in_array($method, ['events/subscribe', 'events/unsubscribe'], true);
        if ($mirroredEvent || in_array($method, ['tools/call', 'resources/read', 'prompts/get'], true)) {
            $field = $method === 'resources/read' ? 'uri' : 'name';
            $header = $headers->get('Mcp-Name');
            if ($header !== null && preg_match('/^=\?base64\?([A-Za-z0-9+\/]+=*)\?=$/D', $header, $match)) {
                $header = base64_decode($match[1], true);
            }
            if (!is_string($header) || $header !== ($params->$field ?? null)) {
                throw RpcError::headers();
            }
        } elseif ($headers->has('Mcp-Name')) {
            throw RpcError::headers();
        }
        return true;
    }

    public static function client(mixed $info): void
    {
        if (!is_string($info->name ?? null) || !is_string($info->version ?? null)) {
            throw RpcError::params();
        }
    }
}
