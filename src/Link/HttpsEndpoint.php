<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Link;

use InvalidArgumentException;
use RuntimeException;
use Sowapps\SoHub\Protocol\Json;

/** @internal Bound HTTPS endpoint. Only local adapters construct paths and headers. */
final readonly class HttpsEndpoint
{
    public function __construct(
        private string $origin,
        #[\SensitiveParameter] private string $credential,
        private bool $forge = false,
    ) {
        if ($forge && !in_array($origin, ['https://sohub.forge.sowapps.com', 'https://sohub-mcp.forge.sowapps.com'], true)) {
            throw new InvalidArgumentException('Unknown Forge origin.');
        }
        if (!preg_match('~^https://(?:[a-zA-Z0-9.-]+|\[[0-9a-fA-F:]+\])(?::[0-9]{1,5})?$~D', $origin)
            || !filter_var($origin, FILTER_VALIDATE_URL) || parse_url($origin) === false
            || parse_url($origin, PHP_URL_PORT) === 0
            || !preg_match('/^[a-zA-Z0-9._~+\/-]+=*$/D', $credential)) {
            throw new InvalidArgumentException('A trusted HTTPS origin and host credential are required.');
        }
    }

    public function __debugInfo(): array
    {
        return ['origin' => $this->origin];
    }

    public function request(string $path, ?string $body, array $headers, bool $binary = false, ?int &$idle = null, ?string &$capture = null, bool $png = false): string
    {
        // Explicit development-only transport behind the Forge sign-in.
        // The destination and port never come from the peer or a message.
        $url = $this->origin.$path;
        if ($this->forge) {
            $api = $this->origin === 'https://sohub.forge.sowapps.com';
            if ($api ? !str_starts_with($path, '/api/v1/') : $path !== '/mcp') {
                throw new InvalidArgumentException('Unexpected Forge route.');
            }
            $url = 'http://127.0.0.1:8101'.$path;
            $headers[] = 'Host: '.parse_url($this->origin, PHP_URL_HOST);
            $headers[] = 'X-Forwarded-Proto: https';
        }
        $options = [
            'method' => $body !== null ? 'POST' : 'GET',
            'header' => [...$headers, 'Authorization: Bearer '.$this->credential, 'Connection: close'],
            'follow_location' => 0, 'max_redirects' => 0, 'timeout' => 4, 'ignore_errors' => true,
        ];
        if ($body !== null) {
            $options['header'][] = $png ? 'Content-Type: image/png' : 'Content-Type: application/json';
            $options['content'] = $body;
        }
        $context = stream_context_create([
            'ssl' => ['verify_peer' => true, 'verify_peer_name' => true, 'allow_self_signed' => false],
            'http' => $options,
        ]);
        $until = hrtime(true) + 4_000_000_000;
        $stream = @fopen($url, 'rb', false, $context);
        if (!$stream) {
            throw new LinkUnavailable('Cannot connect to the configured hub.');
        }
        try {
            $headers = stream_get_meta_data($stream)['wrapper_data'] ?? [];
            if (preg_match('~^HTTP/1\.[01] 429(?: |$)~D', $headers[0] ?? '')) {
                $delay = preg_grep('/^retry-after:/i', $headers);
                if (count($delay) === 1 && preg_match('/^retry-after:\s*([1-9][0-9]?)$/iD', reset($delay), $match)
                    && (int) $match[1] <= 60) {
                    throw new LinkThrottled((int) $match[1]);
                }
            }
            if (preg_match('~^HTTP/1\.[01] (502|503|504)(?: |$)~D', $headers[0] ?? '')) {
                throw new LinkUnavailable('Temporary response failure.');
            }
            if (preg_match('~^HTTP/1\.[01] 409(?: |$)~D', $headers[0] ?? '')) {
                throw new LinkOutdated('The state has changed.');
            }
            if (!preg_match('~^HTTP/1\.[01] (200|202)(?: |$)~D', $headers[0] ?? '')
                || !preg_grep($binary ? '~^content-type:\s*application/octet-stream(?:;|$)~i'
                    : '~^content-type:\s*application/json(?:;|$)~i', $headers)) {
                throw new RuntimeException('Hub refused delivery exchange.');
            }
            $picture = preg_grep('/^sohub-capture:/i', $headers);
            $capture = count($picture)===1 && preg_match('/^sohub-capture:\s*([0-9a-f-]{36})$/iD',reset($picture),$match)
                && \Symfony\Component\Uid\Uuid::isValid($match[1]) ? $match[1] : null;
            $hint = preg_grep('/^sohub-idle-seconds:/i', $headers);
            $idle = count($hint) === 1 && preg_match('/^sohub-idle-seconds:\s*([1246])$/iD', reset($hint), $match)
                ? (int) $match[1] : 1;
            $body = '';
            while (!feof($stream)) {
                $remaining = intdiv($until - hrtime(true), 1000);
                if ($remaining <= 0 || !stream_set_timeout($stream, intdiv($remaining, 1000000), $remaining % 1000000)) {
                    throw new LinkUnavailable('Delivery response timed out.');
                }
                $part = fread($stream, 8192);
                if ($part === false || ($part === '' && !feof($stream))) {
                    throw new LinkUnavailable('Interrupted delivery response.');
                }
                if (strlen($body) + strlen($part) > ($binary ? 8388608 : Json::MAX_BYTES)) {
                    throw new RuntimeException('Invalid delivery response.');
                }
                $body .= $part;
            }
            return $body;
        } finally {
            fclose($stream);
        }
    }
}
