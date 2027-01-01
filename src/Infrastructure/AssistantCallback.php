<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Infrastructure;

use Sowapps\SoHub\Application\Callback;

final readonly class AssistantCallback implements Callback
{
    private array $domains;

    private AssistantWakeSettings $settings;

    public function __construct(private string $origin, string $domains = '', ?AssistantWakeSettings $settings = null)
    {
        $this->settings = $settings ?? AssistantWakeSettings::load();
        // An explicit origin always wins. A typo must never widen it to a domain.
        if ($origin !== '') {
            if (!str_starts_with($origin,'https://') || !self::validDomain(substr($origin,8))) {
                throw new \InvalidArgumentException('Invalid event origin');
            }
            $this->domains = [];
            return;
        }
        $this->domains = array_map(static fn ($name) => trim($name," \t"), explode(',',$domains));
        foreach ($this->domains as $domain) {
            if (!self::validDomain($domain)) throw new \InvalidArgumentException('Invalid event domain');
        }
    }

    private static function validDomain(string $domain): bool
    {
        return preg_match('~^[a-z0-9][a-z0-9.-]*\.[a-z]{2,}$~D',$domain)
            && filter_var($domain,FILTER_VALIDATE_DOMAIN,FILTER_FLAG_HOSTNAME);
    }

    public function trustedHost(#[\SensitiveParameter] string $url): ?string
    {
        if (strlen($url)>2048 || !preg_match('~^https://([a-z0-9.-]+)/[a-zA-Z0-9_./%?&=:+-]+$~D',$url,$parts)
            || !self::validDomain($parts[1]) || !filter_var($url,FILTER_VALIDATE_URL)) return null;
        $host = $parts[1];
        if ($this->origin === 'https://'.$host) return $host;
        foreach ($this->domains as $domain) {
            if ($host === $domain || str_ends_with($host,'.'.$domain)) return $host;
        }
        return null;
    }

    public function post(#[\SensitiveParameter] string $url, #[\SensitiveParameter] array $headers, string $body): array
    {
        $host = $this->trustedHost($url);
        if ($host === null) return [0,''];
        // Re-resolve every attempt. Use the validated IPv4 address directly,
        // keeping the trusted DNS name for SNI, certificate checks and Host.
        $addresses = @gethostbynamel($host);
        if (!$addresses) return [0,''];
        foreach ($addresses as $address) {
            if (!filter_var($address,FILTER_VALIDATE_IP,FILTER_FLAG_IPV4 | FILTER_FLAG_GLOBAL_RANGE)) return [0,''];
        }
        $headers[] = 'Host: '.$host;
        $options = stream_context_create([
            'ssl'=>['peer_name'=>$host,'verify_peer'=>true,'verify_peer_name'=>true,'SNI_enabled'=>true],
            'http'=>['method'=>'POST','header'=>$headers,'content'=>$body,'timeout'=>$this->settings->callbackSeconds,
                'follow_location'=>0,'max_redirects'=>0,'ignore_errors'=>true],
        ]);
        $stream = @fopen('https://'.$addresses[0].substr($url,8+strlen($host)), 'rb', false, $options);
        if (!$stream) return [0,''];
        try {
            $data = @stream_get_contents($stream, 4097);
            $info = stream_get_meta_data($stream);
            $status = (int) (explode(' ', $info['wrapper_data'][0] ?? '')[1] ?? 0);
            if ($info['timed_out'] || $data === false || strlen($data)>4096) return [0,''];
            return [$status, $data];
        } finally {
            fclose($stream);
        }
    }
}
