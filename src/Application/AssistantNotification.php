<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Application;

final readonly class AssistantNotification
{
    public const string NAME = 'message.created';

    public function __construct(private Callback $transport) {}

    public function verify(string $subscription, #[\SensitiveParameter] array $destination): bool
    {
        $challenge = bin2hex(random_bytes(24));
        [$status, $body] = $this->send($subscription, $destination, 'verify_'.bin2hex(random_bytes(16)),
            ['type'=>'verification','challenge'=>$challenge]);
        $echo = json_decode($body, true, 4)['challenge'] ?? null;
        return $status >= 200 && $status < 300 && is_string($echo) && hash_equals($challenge, $echo);
    }

    /** No message content, sender names or instructions cross this boundary. */
    public function deliver(string $subscription, #[\SensitiveParameter] array $destination, string $message, string $time): int
    {
        $id = 'evt_'.$message;
        return $this->send($subscription, $destination, $id, [
            'eventId'=>$id, 'name'=>self::NAME, 'timestamp'=>$time, 'data'=>['message_id'=>$message], 'cursor'=>null,
        ])[0];
    }

    private function send(string $subscription, #[\SensitiveParameter] array $destination, string $id, array $event): array
    {
        $body = json_encode($event, JSON_THROW_ON_ERROR);
        $timestamp = time();
        $keys = [$destination['key']];
        if (($destination['rotate_until'] ?? 0) > $timestamp) $keys[] = $destination['previous'];
        $signatures = array_map(static fn ($key) =>
            'v1,'.base64_encode(hash_hmac('sha256', "$id.$timestamp.$body", base64_decode($key, true), true)), $keys);
        return $this->transport->post($destination['url'], [
            'Content-Type: application/json', 'webhook-id: '.$id, 'webhook-timestamp: '.$timestamp,
            'webhook-signature: '.implode(' ', $signatures), 'X-MCP-Subscription-Id: '.$subscription,
        ], $body);
    }
}
