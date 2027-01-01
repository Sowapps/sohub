<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Infrastructure;

use Sowapps\SoHub\Application\Callback;

final readonly class AssistantCallback implements Callback
{
    public function __construct(private string $origin)
    {
        if (!preg_match('~^https://[a-z0-9][a-z0-9.-]*\.[a-z]{2,}$~D', $origin)
            || !filter_var($origin, FILTER_VALIDATE_URL)) throw new \InvalidArgumentException('Invalid event origin');
    }

    public function post(#[\SensitiveParameter] string $url, #[\SensitiveParameter] array $headers, string $body): array
    {
        if (!str_starts_with($url, $this->origin.'/') || strlen($url)>2048
            || !preg_match('~^/[a-zA-Z0-9_./%?&=:+-]+$~D', substr($url,strlen($this->origin)))
            || !filter_var($url,FILTER_VALIDATE_URL)) return [0,''];
        $host = substr($this->origin,8);
        // Re-resolve every attempt. Use the validated IPv4 address directly,
        // keeping the configured DNS name for SNI, certificate checks and Host.
        $addresses = @gethostbynamel($host);
        if (!$addresses) return [0,''];
        foreach ($addresses as $address) {
            if (!filter_var($address,FILTER_VALIDATE_IP,FILTER_FLAG_IPV4 | FILTER_FLAG_GLOBAL_RANGE)) return [0,''];
        }
        $headers[] = 'Host: '.$host;
        $options = stream_context_create([
            'ssl'=>['peer_name'=>$host,'verify_peer'=>true,'verify_peer_name'=>true,'SNI_enabled'=>true],
            'http'=>['method'=>'POST','header'=>$headers,'content'=>$body,'timeout'=>3,
                'follow_location'=>0,'max_redirects'=>0,'ignore_errors'=>true],
        ]);
        $stream = @fopen('https://'.$addresses[0].substr($url,strlen($this->origin)), 'rb', false, $options);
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
