<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Link;

use InvalidArgumentException;
use RuntimeException;
use Sowapps\SoHub\Protocol\Contract;
use Sowapps\SoHub\Protocol\Json;
use Sowapps\SoHub\Protocol\Operation;

// The local installation supplies one trusted origin and a host credential.
// Delivery metadata and message text can never select a URL or header.
final readonly class HttpsDeliveryTransport implements DeliveryTransport
{
    public function __construct(
        private string $origin,
        #[\SensitiveParameter] private string $credential,
    ) {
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

    public function exchange(Operation $operation, array $parameters): string
    {
        if (!$operation->hostOnly()) {
            throw new InvalidArgumentException('Expected a host operation.');
        }
        $input = json_encode((object) $parameters, JSON_THROW_ON_ERROR);
        Contract::input($operation, Json::object($input));
        $url = $this->origin.$operation->path();
        $options = [
            'method' => $operation->writes() ? 'POST' : 'GET',
            'header' => ['Accept: application/json', 'Authorization: Bearer '.$this->credential, 'Connection: close'],
            'follow_location' => 0, 'max_redirects' => 0, 'timeout' => 4, 'ignore_errors' => true,
        ];
        if ($operation->writes()) {
            $options['header'][] = 'Content-Type: application/json';
            $options['content'] = $input;
        } elseif ($parameters) {
            $url .= '?'.http_build_query($parameters, '', '&', PHP_QUERY_RFC3986);
        }
        $context = stream_context_create([
            'ssl' => ['verify_peer' => true, 'verify_peer_name' => true, 'allow_self_signed' => false],
            'http' => $options,
        ]);
        $until = hrtime(true) + 4_000_000_000;
        $stream = @fopen($url, 'rb', false, $context);
        if (!$stream) {
            throw new RuntimeException('Cannot connect to the configured hub.');
        }
        try {
            $headers = stream_get_meta_data($stream)['wrapper_data'] ?? [];
            if (!preg_match('~^HTTP/1\.[01] (200|202)(?: |$)~D', $headers[0] ?? '')
                || !preg_grep('~^content-type:\s*application/json(?:;|$)~i', $headers)) {
                throw new RuntimeException('Hub refused delivery exchange.');
            }
            $body = '';
            while (!feof($stream)) {
                $remaining = intdiv($until - hrtime(true), 1000);
                if ($remaining <= 0 || !stream_set_timeout($stream, intdiv($remaining, 1000000), $remaining % 1000000)) {
                    throw new RuntimeException('Delivery response timed out.');
                }
                $part = fread($stream, 8192);
                if ($part === false || ($part === '' && !feof($stream))
                    || strlen($body) + strlen($part) > Json::MAX_BYTES) {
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
