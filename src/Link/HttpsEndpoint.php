<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Link;

use InvalidArgumentException;
use RuntimeException;
use Sowapps\SoHub\Protocol\Json;
use Sowapps\SoHub\Protocol\Operation;

/** @internal Bound HTTPS endpoint. Only local adapters construct paths and headers. */
final readonly class HttpsEndpoint
{
    public const string FORGE_HUB = 'https://sohub.forge.sowapps.com';
    public const string FORGE_MCP = 'https://sohub-mcp.forge.sowapps.com';
    private ?string $edge;

    public static function isForge(string $origin): bool
    {
        return (bool) preg_match('~^https://(?:[a-z0-9.-]+\.)?forge\.sowapps\.com\.?(?::\d+)?$~iD', $origin);
    }

    public function __construct(
        private string $origin,
        #[\SensitiveParameter] private string $credential,
        private bool $forge = false,
    ) {
        $file = $forge ? false : getenv('SOHUB_FORGE_AUTH_FILE');
        if (!$forge && $file === false && self::isForge($origin)) {
            throw new InvalidArgumentException('A public Forge route requires infrastructure authorization.');
        }
        if (($forge || $file !== false) && !in_array($origin, [self::FORGE_HUB, self::FORGE_MCP], true)) {
            throw new InvalidArgumentException('Unknown Forge origin.');
        }
        if (!preg_match('~^https://(?:[a-zA-Z0-9.-]+|\[[0-9a-fA-F:]+\])(?::[0-9]{1,5})?$~D', $origin)
            || !filter_var($origin, FILTER_VALIDATE_URL) || parse_url($origin) === false
            || parse_url($origin, PHP_URL_PORT) === 0
            || !preg_match('/^[a-zA-Z0-9._~+\/-]+=*$/D', $credential)) {
            throw new InvalidArgumentException('A trusted HTTPS origin and host credential are required.');
        }
        $this->edge = $file === false ? null : self::edgeCredential($file);
    }

    private static function edgeCredential(string $file): string
    {
        clearstatcache(true);
        $invalid = new InvalidArgumentException('Expected one private Forge authorization value.');
        if (!function_exists('posix_geteuid') || realpath($file) !== $file || !is_file($file)
            || !($stream = @fopen($file, 'rb'))) throw $invalid;
        try {
            $open = fstat($stream);
            $named = @lstat($file);
            if (!$named || !$open || $open['dev'] !== $named['dev'] || $open['ino'] !== $named['ino']
                || ($open['mode'] & 0170077) !== 0100000 || $open['nlink'] !== 1 || $open['uid'] !== posix_geteuid()) {
                throw $invalid;
            }
            $line = stream_get_contents($stream, 4097);
        } finally {
            fclose($stream);
        }
        if (!$line || strlen($line) > 4096
            || !preg_match('/^(Basic [A-Za-z0-9+\/]+=*|Bearer (?!sh_)[A-Za-z0-9._~+\/-]+=*)\r?\n?$/D', $line, $match)
            || (str_starts_with($line, 'Basic ') && !str_contains((string) base64_decode(substr($match[1], 6), true), ':'))) {
            throw $invalid;
        }
        return $match[1];
    }

    public function __debugInfo(): array
    {
        return ['origin' => $this->origin];
    }

    /** A route check does not send a SoHub credential or confirm that it will be accepted. */
    public function probe(bool $mcp): bool
    {
        $stream = $this->open($mcp ? '/mcp' : Operation::Poll->path(), null, ['Accept: application/json'], false, true);
        if (!$stream) return false;
        try {
            $response = stream_get_meta_data($stream)['wrapper_data'] ?? [];
            if (!preg_match('~^HTTP/1\.[01] 401(?: |$)~D', $response[0] ?? '')) return false;
            if ($mcp) {
                $challenge = 'www-authenticate: bearer resource_metadata="'.$this->origin.'/.well-known/oauth-protected-resource/mcp"';
                return in_array(strtolower($challenge), array_map('strtolower', $response), true);
            }
            $body = @stream_get_contents($stream, 4096);
            return (json_decode((string) $body, true)['error']['code'] ?? null) === 'unauthenticated';
        } finally {
            fclose($stream);
        }
    }

    private function open(string $path, ?string $body, array $headers, bool $png, bool $probe = false)
    {
        // Explicit development-only transport behind the Forge sign-in.
        // The destination and port never come from the peer or a message.
        $url = $this->origin.$path;
        if ($this->forge || $this->edge !== null) {
            $api = $this->origin === self::FORGE_HUB;
            if ($api ? !str_starts_with($path, '/api/v1/') : $path !== '/mcp') {
                throw new InvalidArgumentException('Unexpected Forge route.');
            }
        }
        if ($this->forge) {
            $url = 'http://127.0.0.1:8101'.$path;
            $headers[] = 'Host: '.parse_url($this->origin, PHP_URL_HOST);
            $headers[] = 'X-Forwarded-Proto: https';
        }
        if ($this->edge !== null) {
            foreach ($headers as $header) {
                if (preg_match('/[\r\n]|^\s*(?:Host|(?:X[-_]SoHub[-_])?Authorization)\s*:/i', $header)) {
                    throw new InvalidArgumentException('Conflicting Forge header.');
                }
            }
            $headers[] = 'Authorization: '.$this->edge;
        }
        if (!$probe) $headers[] = ($this->edge === null ? '' : 'X-SoHub-').'Authorization: Bearer '.$this->credential;
        $options = [
            'method' => $body !== null ? 'POST' : 'GET',
            'header' => [...$headers, 'Connection: close'],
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
        return @fopen($url, 'rb', false, $context);
    }

    /** A clear carries the original preview ticket in addition to the fresh action ticket. */
    public static function draftHeader(array $headers): ?array
    {
        $requests = preg_grep('/^sohub-draft:/i', $headers);
        if (count($requests)!==1 || !preg_match('~^sohub-draft:\s*([0-9a-f-]{36})/([0-9a-f-]{36})(?:/([0-9a-f-]{36}))?$~iD',
            reset($requests),$parts)) return null;
        foreach (array_slice($parts,1) as $id) {
            if (!\Symfony\Component\Uid\Uuid::isValid($id)) return null;
        }
        return ['link'=>$parts[1], 'ticket'=>$parts[2], 'preview'=>$parts[3] ?? null];
    }

    /** The extra path component keeps a resume ticket outside the legacy cancellation grammar. */
    public static function cancelHeader(array $headers): ?array
    {
        $actions = preg_grep('/^sohub-cancel:/i', $headers);
        if (count($actions) !== 1 || !preg_match(
            '~^(?i:sohub-cancel):\s*([0-9a-f-]{36})/(auto|(?:resume/)?[0-9a-f-]{36})$~D', reset($actions), $parts)
            || !\Symfony\Component\Uid\Uuid::isValid($parts[1])) return null;
        if ($parts[2] === 'auto') return ['link'=>$parts[1], 'action'=>'auto', 'ticket'=>null];
        $resume = str_starts_with($parts[2], 'resume/');
        $ticket = $resume ? substr($parts[2], 7) : $parts[2];
        if (!\Symfony\Component\Uid\Uuid::isValid($ticket)) return null;
        return ['link'=>$parts[1], 'action'=>$resume ? 'resume' : 'cancel', 'ticket'=>$ticket];
    }

    public function request(string $path, ?string $body, array $headers, bool $binary = false, ?int &$idle = null,
        ?string &$capture = null, bool $png = false, ?array &$cancel = null, ?array &$draft = null,
        ?array &$responseHeaders = null): string
    {
        $until = hrtime(true) + 4_000_000_000;
        $stream = $this->open($path, $body, $headers, $png);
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
            $draft = self::draftHeader($headers);
            $picture = preg_grep('/^sohub-capture:/i', $headers);
            $cancel = self::cancelHeader($headers);
            $capture = count($picture)===1 && preg_match('~^sohub-capture:\s*((?:auto/)?([0-9a-f-]{36}))$~iD',reset($picture),$match)
                && \Symfony\Component\Uid\Uuid::isValid($match[2]) ? strtolower($match[1]) : null;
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
            $responseHeaders = $headers;
            return $body;
        } finally {
            fclose($stream);
        }
    }
}
