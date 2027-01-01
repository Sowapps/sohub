<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Http\Mcp;

use Sowapps\SoHub\Application\Registry;
use Sowapps\SoHub\Http\IdentityProvider;
use Sowapps\SoHub\Http\RequestBody;
use Sowapps\SoHub\Protocol\Fault;
use Sowapps\SoHub\Protocol\Json;
use stdClass;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

final readonly class Transport
{
    private const array INFO = ['name' => 'SoHub', 'version' => \Sowapps\SoHub\Http\Web::RELEASE];
    private Tools $tools;

    public function __construct(
        private Registry $registry,
        private IdentityProvider $identity,
        private LegacySessions $sessions,
        private array $origins,
        private ?\Sowapps\SoHub\Application\AssistantEvents $events = null,
    ) {
        $this->tools = new Tools($registry);
    }

    public function handle(Request $request): Response
    {
        $id = null;
        try {
            $response = $this->process($request, $id);
        } catch (RpcError $e) {
            $error = ['code' => $e->getCode(), 'message' => $e->getMessage()];
            if ($e->data !== null) {
                $error['data'] = $e->data;
            }
            $response = new JsonResponse(['jsonrpc' => '2.0', 'id' => $id, 'error' => $error], $e->status);
        } catch (Fault $e) {
            $response = new Response('', $e->status);
            if ($e->retryAfter !== null) {
                $response->headers->set('Retry-After', (string) $e->retryAfter);
            }
        } catch (\PDOException | \UnexpectedValueException) {
            $response = new Response('', 503);
        }
        $response->headers->set('Cache-Control', 'no-store');
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        return $response;
    }

    private function process(Request $request, int|string|null &$id): Response
    {
        $headers = $request->headers;
        if ($headers->has('Origin') && !in_array($headers->get('Origin'), $this->origins, true)) {
            return new Response('', 403);
        }
        $context = $this->identity->authenticate($request, 'mcp');
        if ($context === null) {
            return new Response('', 401, ['WWW-Authenticate' => 'Bearer']);
        }
        $this->registry->admit($context);
        $caller = $this->registry->view($context);
        $chat = $caller->channel === 'assistant' && $caller->source;
        $visible = array_values(array_filter($caller->operations, static fn ($op) => !$op->hostOnly()
            && (!$op->humanOnly() || ($chat && \Sowapps\SoHub\Application\AssistantRights::supports($op)))));
        $session = $headers->get('Mcp-Session-Id');
        if ($request->getRealMethod() === 'DELETE' && $headers->get('MCP-Protocol-Version') === Metadata::LEGACY) {
            return new Response('', $session !== null && $this->sessions->close($context, $session) ? 204 : 404);
        }
        if ($request->getRealMethod() !== 'POST') {
            return new Response('', 405, ['Allow' => 'POST, DELETE']);
        }
        if ($request->getContentTypeFormat() !== 'json') {
            return new Response('', 415);
        }
        $accept = $request->getAcceptableContentTypes();
        if (!in_array('application/json', $accept, true) || !in_array('text/event-stream', $accept, true)) {
            return new Response('', 406);
        }
        $body = RequestBody::read($request);
        try {
            $rpc = Json::object($body);
        } catch (Fault $e) {
            throw json_validate($body)
                ? new RpcError(-32600, 'Invalid request') : new RpcError(-32700, 'Parse error');
        }
        $notify = !property_exists($rpc, 'id');
        if (($rpc->jsonrpc ?? null) !== '2.0' || !is_string($rpc->method ?? null)
            || (!$notify && !is_string($rpc->id) && !is_int($rpc->id))
            || (property_exists($rpc, 'params') && !$rpc->params instanceof stdClass)
            || property_exists($rpc, 'result') || property_exists($rpc, 'error')) {
            throw new RpcError(-32600, 'Invalid request');
        }
        $id = $rpc->id ?? null;
        $method = $rpc->method;
        $params = $rpc->params ?? new stdClass();
        $modern = Metadata::modern($headers, $method, $params);
        $responseHeaders = [];
        $capabilities = ['tools'=>new stdClass()];
        if ($chat && in_array($method,['initialize','server/discover'],true) && $this->events?->streams($caller)) {
            $capabilities['events'] = new stdClass();
        }
        if (!$modern && $method === 'initialize') {
            if ($notify || $session !== null || !is_string($params->protocolVersion ?? null)
                || !(($params->capabilities ?? null) instanceof stdClass)) {
                throw RpcError::params();
            }
            Metadata::client($params->clientInfo ?? null);
            $result = [
                'protocolVersion' => Metadata::LEGACY,
                'capabilities' => $capabilities,
                'serverInfo' => self::INFO,
            ];
            $responseHeaders['Mcp-Session-Id'] = $this->sessions->open($context);
        } else {
            if (!$modern) {
                if ($session === null) {
                    return new Response('', 400);
                }
                $initialize = $notify && $method === 'notifications/initialized';
                if (!$this->sessions->resume($context, $session, $initialize)) {
                    return new Response('', 404);
                }
            }
            if ($notify) {
                // Short synchronous calls have no outstanding stream to cancel.
                $accepted = !$modern && ($method === 'notifications/initialized'
                    || ($method === 'notifications/cancelled'
                        && (is_string($params->requestId ?? null) || is_int($params->requestId ?? null))));
                return new Response('', $accepted ? 202 : 400);
            }
            $result = match ($method) {
                'server/discover' => $modern ? [
                    'supportedVersions' => Metadata::VERSIONS, 'capabilities' => $capabilities,
                ] : throw new RpcError(-32601, 'Method not found', 200),
                'ping' => new stdClass(),
                'events/list','events/subscribe','events/unsubscribe' => $this->events && $chat
                    ? (new EventMethods($this->events))->handle($caller,$method,$params)
                    : throw new RpcError(-32601,'Method not found',$modern ? 404 : 200),
                'tools/list' => $this->tools->listing($visible, $params, $chat),
                'tools/call' => $this->tools->call($context, $visible, $params),
                default => throw new RpcError(-32601, 'Method not found', $modern ? 404 : 200),
            };
            if ($modern) {
                $result = [
                    'resultType' => 'complete',
                    '_meta' => [Metadata::PREFIX.'serverInfo' => self::INFO],
                ] + (array) $result;
            }
        }
        return new JsonResponse(['jsonrpc' => '2.0', 'id' => $id, 'result' => $result], 200, $responseHeaders);
    }
}
