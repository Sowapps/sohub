<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Http;

use Sowapps\SoHub\Application\CaptureRequests;
use Sowapps\SoHub\Application\{CancelRequests, DraftRequests};
use Sowapps\SoHub\Application\{FeatureIndex, OperationSurface, Registry};
use Sowapps\SoHub\Protocol\Fault;
use Sowapps\SoHub\Protocol\Json;
use Sowapps\SoHub\Protocol\Operation;
use stdClass;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

final readonly class Api
{
    public function __construct(
        private Registry $registry,
        private IdentityProvider $identity,
        private string $audience = 'api',
        private ?CaptureRequests $images = null,
        private ?CancelRequests $cancels = null,
        private ?DraftRequests $drafts = null,
        private ?\Sowapps\SoHub\Application\SavedCaptures $saved = null,
    ) {}

    public function handle(Request $request): JsonResponse
    {
        $headers = ['Cache-Control' => 'no-store', 'X-Content-Type-Options' => 'nosniff'];
        try {
            $context = $this->identity->authenticate($request, $this->audience);
            if ($context === null) {
                throw new Fault('unauthenticated', 401, 'Authentication required.');
            }
            $path = $request->getPathInfo();
            $interval = $this->registry->admit($context, $this->audience === 'api' && $path === Operation::Poll->path());
            if ($this->audience === 'web') {
                if ($request->headers->get('X-SoHub-View') !== $context) {
                    throw Fault::denied();
                }
                $path = str_starts_with($path, '/app/v1/') ? '/api'.substr($path, 4) : '';
            }
            $web = $this->audience === 'web';
            if ($path === '/api/v1/features.list.v1') {
                if ($request->getRealMethod() !== 'GET') throw new Fault('invalid_input', 405, 'Method not allowed.');
                if (RequestBody::read($request) !== '') throw Fault::invalid();
                $input = $this->query($request->server->get('QUERY_STRING', ''));
                $surface = array_filter(Operation::cases(), static fn ($op) => OperationSurface::http($op, $web));
                $index = new FeatureIndex($this->registry->view($context), $surface);
                return new JsonResponse(['result'=>$index->read($input)], 200, $headers);
            }
            $op = $this->route($path);
            if (!OperationSurface::http($op, $web)) {
                throw Fault::hidden();
            }
            if ($request->getRealMethod() !== ($op->writes() ? 'POST' : 'GET')) {
                throw new Fault('invalid_input', 405, 'Method not allowed.');
            }
            $query = $request->server->get('QUERY_STRING', '');
            if ($op->writes()) {
                if ($query !== '' || $request->getContentTypeFormat() !== 'json') {
                    throw Fault::invalid();
                }
                $input = Json::object(RequestBody::read($request));
            } else {
                if (RequestBody::read($request) !== '') {
                    throw Fault::invalid();
                }
                $input = $this->query($query);
            }
            $outcome = $this->registry->call($context, $op, $input, web: $this->audience === 'web');
            if ($op === Operation::Poll) {
                $headers['SoHub-Idle-Seconds'] = (string) $interval;
                $control = $request->headers->get('SoHub-Cancel');
                if ($this->cancels && $control && preg_match(
                    '~^([a-f0-9-]{36})/([a-f0-9-]{36})/([a-f0-9-]{36})/([a-z][a-z0-9_-]{0,31})/([01])$~D',
                    $control, $parts) && \Symfony\Component\Uid\Uuid::isValid($parts[1])
                    && \Symfony\Component\Uid\Uuid::isValid($parts[2]) && \Symfony\Component\Uid\Uuid::isValid($parts[3])) {
                    try {
                        $enabled = $this->drafts && $request->headers->get('SoHub-Draft') === '1';
                        $sample = $request->headers->all('SoHub-Context');
                        $measured = $parts[4]==='codex' && count($sample)===1
                            && preg_match('~^(100|[1-9]?[0-9])/([01])$~D', $sample[0], $usage);
                        $action = $this->cancels->poll($context, $parts[1], $parts[2], $parts[3], $parts[4],
                            (bool) $parts[5], $enabled, $request->headers->all('SoHub-Resume') === ['1'],
                            $measured ? (int)$usage[1] : null, $measured && (int)$usage[1]>0 && $usage[2]==='1');
                        if ($action) $headers['SoHub-Cancel'] = $parts[3].'/'.$action;
                        if ($enabled && (!$action || $action==='auto')) {
                            $draft = $this->drafts->poll($context, $parts[1], $parts[2], $parts[3]);
                            if ($draft) {
                                $headers['SoHub-Draft'] = $parts[3].'/'.$draft;
                                unset($headers['SoHub-Cancel']);
                            }
                        }
                    } catch (\Throwable) {
                        // Losing control authority cannot grant input or interrupt ordinary polling.
                    }
                }
                $pane = $request->headers->get('SoHub-Capture');
                if ($this->images && $pane && preg_match('/^([a-f0-9-]{36})\/([a-f0-9-]{36})$/D',$pane,$ids)
                    && \Symfony\Component\Uid\Uuid::isValid($ids[1]) && \Symfony\Component\Uid\Uuid::isValid($ids[2])) {
                    try {
                        $claim=$this->images->poll($context,$ids[1],$ids[2]);
                        if ($claim) {
                            $headers['SoHub-Capture']=$claim->ticket;
                            if ($window=$claim->window()) $headers['SoHub-Capture-Window']=$window;
                        }
                    } catch (\Throwable) {
                        // A late or revoked capture must never disrupt ordinary delivery.
                    }
                }
            }
            $payload = $outcome->payload();
            if ($this->audience === 'web' && $this->saved && $request->headers->get('X-SoHub-Saved') === '1') {
                try {
                    if ($this->saved->waiting($context)) $headers['X-SoHub-Saved'] = '1';
                } catch (\Throwable) {
                    // This optional hint must not disrupt an ordinary chat read.
                }
            }
            if ($this->audience === 'web' && $op === Operation::History && isset($input->contact_point_id)
                && ($input->limit ?? 25) <= 5 && $request->headers->has('X-SoHub-Recent')) {
                $payload = RecentWindow::encode($payload, $request->headers->get('X-SoHub-Recent'));
            }
            return new JsonResponse($payload, $outcome->created ? 202 : 200, $headers);
        } catch (Fault $fault) {
            if ($fault->retryAfter !== null) {
                $headers['Retry-After'] = (string) $fault->retryAfter;
            }
            $payload = $fault->payload();
            if (isset($input->request_id) && is_string($input->request_id)
                && \Symfony\Component\Uid\Uuid::isValid($input->request_id)) {
                $payload['request_id'] = $input->request_id;
            }
            return new JsonResponse($payload, $fault->status, $headers);
        } catch (\PDOException | \UnexpectedValueException) {
            return new JsonResponse(Fault::unavailable()->payload(), 503, $headers);
        }
    }

    private function route(string $path): Operation
    {
        foreach (Operation::cases() as $op) {
            if ($op->path() === $path) {
                return $op;
            }
        }
        if (preg_match('~^/api/v([0-9]+)/([a-z0-9_.]+)\.v([0-9]+)$~D', $path, $parts)) {
            $knownNames = array_map(static fn ($op) => $op->operation(), Operation::cases());
            $knownNames[] = 'features.list';
            if ($parts[1] !== (string) Operation::PROTOCOL || in_array($parts[2], $knownNames, true)) {
                throw new Fault('unsupported_version', 400, 'Unsupported protocol or operation version.');
            }
        }
        throw Fault::hidden();
    }

    private function query(string $query): stdClass
    {
        $input = [];
        if ($query === '') {
            return new stdClass();
        }
        if (strlen($query) > 4096 || preg_match('/%(?![0-9a-f]{2})/i', $query)) {
            throw Fault::invalid();
        }
        foreach (explode('&', $query) as $pair) {
            if (!str_contains($pair, '=')) {
                throw Fault::invalid();
            }
            [$key, $value] = array_map('urldecode', explode('=', $pair, 2));
            if (isset($input[$key]) || !preg_match('/^[a-z_]+$/D', $key)) {
                throw Fault::invalid();
            }
            if ($key === 'limit') {
                if (!preg_match('/^[1-9][0-9]{0,2}$/D', $value)) {
                    throw Fault::invalid();
                }
                $value = (int) $value;
            } elseif ($key === 'filed') {
                if (!in_array($value, ['true', 'false'], true)) {
                    throw Fault::invalid();
                }
                $value = $value === 'true';
            }
            $input[$key] = $value;
        }
        return (object) $input;
    }
}
