<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Http;

use Sowapps\SoHub\Application\{CancelRequests, DraftRequests, PermissionPrompt, PermissionRequests, Registry};
use Sowapps\SoHub\Protocol\{Fault, Json};
use Symfony\Component\HttpFoundation\{JsonResponse, Request, Response};
use Symfony\Component\Uid\Uuid;

final readonly class TerminalControls
{
    private const array HEADERS = [
        'Cache-Control'=>'private, no-store', 'Referrer-Policy'=>'no-referrer',
        'X-Content-Type-Options'=>'nosniff', 'Content-Security-Policy'=>"default-src 'none'; sandbox",
    ];

    public function __construct(private Registry $registry, private IdentityProvider $identity,
        private string $channel, private CancelRequests $actions, private ?DraftRequests $drafts = null,
        private ?PermissionRequests $permissions = null) {}

    private static function uuid(mixed $value): bool
    {
        return is_string($value) && strlen($value) === 36 && Uuid::isValid($value);
    }

    private function permission(Request $request, string $id, string $key, bool $web): Response
    {
        $result = str_starts_with($key, 'result/');
        if ($result) $key = substr($key, 7);
        if (!$this->permissions || !self::uuid($key) || $request->server->get('QUERY_STRING','') !== '') {
            throw Fault::invalid();
        }
        $raw = RequestBody::read($request);
        $method = $request->getRealMethod();
        if ($web && $method === 'GET' && $raw === '') {
            $data = $result ? $this->permissions->result($id, $key)
                : ['prompt'=>$this->permissions->inspect($id, $key)];
            return new JsonResponse($data, 200, self::HEADERS);
        }
        if ($method !== 'POST' || $request->getContentTypeFormat() !== 'json') throw Fault::invalid();
        $body = (array) Json::object($raw);
        $observed = !$web && $result && array_key_exists('observation', $body);
        if (count($body) !== ($observed ? 3 : 2)) throw Fault::invalid();
        if ($web) {
            if ($result || !self::uuid($body['prompt'] ?? null) || !is_int($body['choice'] ?? null)
                || $body['choice'] < 1 || $body['choice'] > 9) throw Fault::invalid();
            $ticket = $this->permissions->choose($id, $key, $body['prompt'], $body['choice']);
            return new JsonResponse(['ticket'=>$ticket, 'state'=>'pending'], 202, self::HEADERS);
        }
        if (!self::uuid($body['link'] ?? null)) throw Fault::invalid();
        if ($result) {
            $state = $body['state'] ?? null;
            $observation = $body['observation'] ?? null;
            if (!is_string($state) || ($observed && $observation === null)
                || !in_array($observation, PermissionRequests::OBSERVATIONS[$state] ?? [], true)) throw Fault::invalid();
            $this->permissions->report($id, $key, $body['link'], $state, $observation);
            return new JsonResponse(['ok'=>true], 200, self::HEADERS);
        }
        if (!array_key_exists('prompt', $body)) throw Fault::invalid();
        $prompt = $body['prompt'] === null ? null : PermissionPrompt::read($body['prompt']);
        $decision = $this->permissions->poll($id, $key, $body['link'], $prompt);
        return new JsonResponse(['decision'=>$decision], 200, self::HEADERS);
    }

    private function draft(Request $request, string $id, string $key, bool $web): Response
    {
        if (!$this->drafts || !self::uuid($key) || $request->server->get('QUERY_STRING','')!=='') {
            throw Fault::invalid();
        }
        $raw = RequestBody::read($request);
        if ($web && $request->getRealMethod()==='GET' && $raw==='') {
            return new JsonResponse($this->drafts->result($id, $key), 200, self::HEADERS);
        }
        if ($request->getRealMethod()!=='POST' || $request->getContentTypeFormat()!=='json') throw Fault::invalid();
        $body = (array) Json::object($raw);
        if ($web) {
            $read = $body === ['action'=>'read'];
            if (!$read && (count($body)!==2 || ($body['action'] ?? null)!=='clear' || !self::uuid($body['preview'] ?? null))) {
                throw Fault::invalid();
            }
            $ticket = $this->drafts->request($id, $key, $body['preview'] ?? null);
            return new JsonResponse(['ticket'=>$ticket], 202, self::HEADERS);
        }
        if (!self::uuid($body['link'] ?? null) || !is_string($body['state'] ?? null)
            || (array_key_exists('text',$body) && !is_string($body['text'])) || array_diff_key($body,array_flip(['link','state','text']))) {
            throw Fault::invalid();
        }
        $this->drafts->report($id,$key,$body['link'],$body['state'],$body['text'] ?? null);
        return new JsonResponse(['ok'=>true], 200, self::HEADERS);
    }

    public function handle(Request $request): Response
    {
        try {
            $web = $this->channel === 'web';
            $id = $this->identity->authenticate($request, $this->channel);
            $method = $request->getRealMethod();
            if (!$id || ($web && ($request->headers->get('X-SoHub-View') !== $id
                || ($method !== 'GET' && $request->headers->get('Origin') !== $request->getSchemeAndHttpHost())))) {
                throw Fault::denied();
            }
            $this->registry->admit($id);
            $prefix = $web ? '/app/terminal-permission/' : '/api/v1/terminal-permission/';
            if (str_starts_with($request->getPathInfo(), $prefix)) {
                return $this->permission($request, $id, substr($request->getPathInfo(), strlen($prefix)), $web);
            }
            $prefix = $web ? '/app/terminal-draft/' : '/api/v1/terminal-draft/';
            if (str_starts_with($request->getPathInfo(), $prefix)) {
                return $this->draft($request, $id, substr($request->getPathInfo(), strlen($prefix)), $web);
            }
            $base = $web ? '/app/terminal-cancel/' : '/api/v1/terminal-cancel/';
            $key = substr($request->getPathInfo(), strlen($base));
            if ($web && $method === 'GET' && str_starts_with($key, 'preferences/')) {
                $contact = substr($key, 12);
                if (!self::uuid($contact) || $request->server->get('QUERY_STRING', '') !== ''
                    || RequestBody::read($request) !== '') throw Fault::invalid();
                return new JsonResponse($this->actions->preferences($id, $contact), 200, self::HEADERS);
            }
            $result = $web && str_starts_with($key, 'result/');
            if ($result) $key = substr($key, 7);
            $automatic = !$web && str_starts_with($key, 'automatic/');
            if ($automatic) $key = substr($key, 10);
            if ($request->server->get('QUERY_STRING', '') !== '' || !self::uuid($key)) throw Fault::invalid();
            $raw = RequestBody::read($request);
            if ($method === 'GET' && $web && $raw === '') {
                $data = $result ? ['state'=>$this->actions->result($id, $key)] : $this->actions->inspect($id, $key);
                return new JsonResponse($data, 200, self::HEADERS);
            }
            if ($result || $method !== 'POST' || $request->getContentTypeFormat() !== 'json') throw Fault::invalid();
            $body = (array) Json::object($raw);
            if ($automatic) {
                if (count($body) !== 1 || !self::uuid($body['link'] ?? null)) throw Fault::invalid();
                $this->actions->confirmAutomatic($id, $key, $body['link']);
                return new JsonResponse(['ok'=>true], 200, self::HEADERS);
            }
            if (!$web) {
                if (count($body) !== 2 || !self::uuid($body['link'] ?? null)
                    || !in_array($body['state'] ?? null, ['failed','sent','unknown','dismissed','resumed','compacted'], true)) throw Fault::invalid();
                $this->actions->report($id, $key, $body['link'], $body['state']);
                return new JsonResponse(['ok'=>true], 200, self::HEADERS);
            }
            if (!self::uuid($body['live'] ?? null)) throw Fault::invalid();
            if (($body['action'] ?? null) === 'configure' && count($body) === 3 && is_bool($body['automatic'] ?? null)) {
                $data = $this->actions->configure($id, $key, $body['live'], $body['automatic']);
                return new JsonResponse($data, 200, self::HEADERS);
            }
            if (!in_array($body['action'] ?? null, ['cancel','resume','compact'], true) || count($body) !== 2) throw Fault::invalid();
            $ticket = $this->actions->request($id, $key, $body['live'], $body['action']);
            return new JsonResponse(['ticket'=>$ticket, 'state'=>'pending'], 202, self::HEADERS);
        } catch (Fault $error) {
            $headers = self::HEADERS;
            if ($error->retryAfter) $headers['Retry-After'] = (string) $error->retryAfter;
            return new Response('', $error->status, $headers);
        }
    }
}
