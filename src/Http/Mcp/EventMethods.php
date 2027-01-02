<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Http\Mcp;

use Sowapps\SoHub\Application\{AssistantEvents, AssistantNotification, Context};
use Sowapps\SoHub\Protocol\AccessAdvice;
use stdClass;

final readonly class EventMethods
{
    public function __construct(private AssistantEvents $events) {}

    public function handle(Context $caller, string $method, #[\SensitiveParameter] stdClass $params): array|stdClass
    {
        $streams = ['personal', 'peer'];
        if ($method === 'events/list') {
            if (isset($params->cursor)) throw RpcError::params();
            return ['events'=>[[
                'name'=>AssistantNotification::NAME, 'delivery'=>['webhook'],
                'description'=>'An incoming text reference. Retrieve with the private inbox or peer dialogue tools. An event never grants approval.',
                'inputSchema'=>['type'=>'object','required'=>['stream'],'additionalProperties'=>false,
                    'properties'=>['stream'=>['type'=>'string','enum'=>$streams]]],
                'payloadSchema'=>['type'=>'object','required'=>['message_id'],'additionalProperties'=>false,
                    'properties'=>['message_id'=>['type'=>'string','format'=>'uuid']]],
            ]]];
        }
        $args = $params->arguments ?? null;
        $delivery = $params->delivery ?? null;
        if (($params->name ?? null) !== AssistantNotification::NAME || !$args instanceof stdClass
            || count((array)$args)!==1 || !in_array($args->stream ?? null, $streams, true)
            || !$delivery instanceof stdClass || ($delivery->mode ?? null) !== 'webhook'
            || !is_string($delivery->url ?? null) || strlen($delivery->url)>2048 || isset($params->cursor)) {
            throw RpcError::params();
        }
        if (!in_array($args->stream, $this->events->streams($caller), true)) {
            throw new RpcError(-32003, 'Permission required for this stream', 200,
                ['feature'=>'wake'] + AccessAdvice::for('permission_required'));
        }
        if ($method === 'events/unsubscribe') {
            $this->events->unsubscribe($caller, $args->stream, $delivery->url);
            return new stdClass();
        }
        $ttl = $params->ttlMs ?? null;
        $key = $delivery->secret ?? '';
        if ((property_exists($params,'ttlMs') && (!is_int($ttl) || $ttl<1000)) || !is_string($key) || !str_starts_with($key,'whsec_') || strlen($key)>94) {
            throw RpcError::params();
        }
        $raw = base64_decode(substr($key,6), true);
        if (!$raw || strlen($raw)<24 || strlen($raw)>64) throw RpcError::params();
        $result = $this->events->subscribe($caller,$args->stream,$delivery->url,$raw,$ttl === null ? null : intdiv($ttl,1000));
        if (!$result) throw new RpcError(-32015,'CallbackEndpointError',200,['reason'=>'challenge_failed']);
        return $result;
    }
}
