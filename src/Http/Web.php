<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Http;

use Sowapps\SoHub\Application\LiveSubscriptions;
use Sowapps\SoHub\Application\PushNotices;
use Sowapps\SoHub\Application\PushRecovery;
use Sowapps\SoHub\Application\PushSubscriptions;
use Sowapps\SoHub\Application\Registry;
use Sowapps\SoHub\Application\EnrollmentOffers;
use Sowapps\SoHub\Application\FolderAgents;
use Sowapps\SoHub\Protocol\Fault;
use Sowapps\SoHub\Protocol\Json;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\HttpFoundation\JsonResponse;
use Sowapps\SoHub\Protocol\Operation;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

final readonly class Web
{
    private const string VERSION = 'v1.3.0-r13';
    public const string RELEASE = self::VERSION;
    private const string ROOT = __DIR__.'/../../web/';

    public function __construct(
        private Registry $registry,
        private IdentityProvider $identity,
        private string $origin,
        private ?PushSubscriptions $push = null,
        private ?string $accountOrigin = null,
        private ?LiveSubscriptions $live = null,
        private ?EnrollmentOffers $enrollment = null,
        private ?FolderAgents $agents = null,
        private ?\Sowapps\SoHub\Application\SavedCaptures $saved = null,
        private bool $sharedText = false,
    ) {}

    /** Removes the last list kept on this device, then goes on. */
    public static function forget(string $return): Response
    {
        $target = htmlspecialchars($return, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        return new Response('<!doctype html><meta charset="utf-8"><title>SoHub</title><body data-return="'.$target.'">'
            .'<a href="'.$target.'">SoHub</a><script src="/app/signed-out.js"></script>', 200, [
            'Cache-Control' => 'no-store', 'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; script-src 'self'; base-uri 'none'; frame-ancestors 'none'",
        ]);
    }

    private function notifications(Request $request): Response
    {
        $headers = ['Cache-Control' => 'no-store'];
        $id = $this->identity->authenticate($request, 'web');
        $data = json_decode($request->getContent(), true, 4);
        // A worker has no page view. A stale page may never act on the replacement view.
        $worker = !$request->headers->has('X-SoHub-View') && in_array($data['action'] ?? null, ['wake','recover'], true);
        if (!$id || !is_string($data['action'] ?? null) || !is_string($data['endpoint'] ?? '')
            || !is_string($data['previous'] ?? '') || $request->getContentTypeFormat() !== 'json'
            || (!$worker && $request->headers->get('X-SoHub-View') !== $id)) {
            return new Response('', 403, $headers);
        }
        try {
            $this->registry->admit($id);
            if (!$this->push) {
                return $data['action'] === 'status' ? new JsonResponse(['enabled' => false], 200, $headers)
                    : new Response('', 404, $headers);
            }
            $endpoint = $data['endpoint'] ?? '';
            if ($data['action'] === 'current') {
                if (!$this->push instanceof PushNotices) throw Fault::denied();
                $notices = $data['notices'] ?? null;
                if (!is_array($notices) || !array_is_list($notices) || !$notices || count($notices)>16) throw Fault::invalid();
                foreach ($notices as $item) {
                    if (!is_array($item) || !is_string($item['contact'] ?? null)
                        || !Uuid::isValid($item['contact'])
                        || count($item)!==(isset($item['notice']) ? 3 : 2)
                        || (isset($item['notice']) && (($item['kind'] ?? null)!=='permission'
                            || !is_string($item['notice']) || !preg_match('/^[a-f0-9]{64}$/D', $item['notice'])))
                        || !in_array($item['kind'] ?? null, ['permission','reply','message','start','progress','result'], true)) {
                        throw Fault::invalid();
                    }
                }
                // A higher-priority permission may have hidden a question.
                // Check both in one read, even after the worker has restarted.
                $checks = $notices;
                $under = [];
                foreach ($notices as $index => $notice) {
                    if ($notice['kind'] !== 'permission') continue;
                    $under[$index] = count($checks);
                    $checks[] = ['kind'=>'reply', 'contact'=>$notice['contact']];
                }
                $flags = $this->push->current($id, $endpoint, $checks);
                $result = ['current'=>array_slice($flags, 0, count($notices))];
                foreach ($under as $index => $reply) {
                    if (!$flags[$index] && $flags[$reply]) {
                        $result['restore_reply'][] = $index;
                    }
                }
                if (isset($result['restore_reply'])) {
                    $language = $request->getPreferredLanguage(['en','fr']);
                    $result['reply_title'] = json_decode(file_get_contents(self::ROOT.'locales/'.$language.'.json'), true)['pushReply'];
                }
            } elseif ($data['action'] === 'recover' || ($data['action'] === 'wake' && array_key_exists('request_id', $data))) {
                if (!$this->push instanceof PushRecovery) throw Fault::denied();
                if ($data['action'] === 'wake') {
                    if (!is_string($data['request_id'])) throw Fault::invalid();
                    $result = $this->push->wake($id, $endpoint, $data['request_id']);
                } else {
                    $result = $this->push->recover($id, $endpoint, $data['previous'] ?? '');
                }
            } else {
                $result = $this->push->change($id, $data['action'], $endpoint);
            }
            if (isset($result['contact']) || isset($result['quota'])) {
                $language = $request->getPreferredLanguage(['en', 'fr']);
                $key = match (true) {
                    !empty($result['quota']) => 'pushQuota',
                    !empty($result['intervention']) => 'pushPermissionNotice',
                    !empty($result['reply']) => 'pushReply',
                    default => match ($result['phase'] ?? null) {
                        'start' => 'pushWorkStart',
                        'progress' => 'pushWorkProgress',
                        'result' => 'pushWorkResult',
                        default => 'pushTitle',
                    },
                };
                $result['title'] = json_decode(file_get_contents(self::ROOT.'locales/'.$language.'.json'), true)[$key];
            }
            return new JsonResponse((object) $result, 200, $headers);
        } catch (Fault $error) {
            return new Response('', $error->status, $headers);
        }
    }

    private function settings(Request $request, bool $dialogues): Response
    {
        $reception = $request->getPathInfo() === '/app/reception';
        $guides = $request->getPathInfo() === '/app/guides';
        $headers = ['Cache-Control' => 'no-store', 'X-Content-Type-Options' => 'nosniff'];
        try {
            $context = $this->identity->authenticate($request, 'web');
            if (!$context) {
                return new Response('', 401, $headers);
            }
            if ($request->headers->get('X-SoHub-View') !== $context) {
                throw Fault::denied();
            }
            $query = $request->server->get('QUERY_STRING', '');
            $contact = null;
            if ($guides) {
                if (!preg_match('/^device_id=([a-f0-9-]{36})$/D', $query, $match) || !Uuid::isValid($match[1])) {
                    throw Fault::invalid();
                }
                $device = $match[1];
            } elseif ($query !== '') {
                if ($dialogues || !preg_match('/^contact_point_id=([a-f0-9-]{36})$/D', $query, $match) || !Uuid::isValid($match[1])) {
                    throw Fault::invalid();
                }
                $contact = $match[1];
            }
            $change = null;
            if ($request->getRealMethod() === 'POST') {
                $this->registry->admit($context);
                if ($request->getContentTypeFormat() !== 'json') {
                    throw Fault::invalid();
                }
                $change = Json::object(RequestBody::read($request));
                if (!$dialogues && !$reception && !$guides && (count((array) $change) !== 2 || !is_int($change->expected_revision ?? null)
                    || $change->expected_revision < 0 || $change->expected_revision > 9007199254740991
                    || !in_array($change->mode ?? null, $contact ? ['queue','steer','native','inherit'] : ['queue','steer'], true))) {
                    throw Fault::invalid();
                }
            } elseif ($request->getRealMethod() !== 'GET') {
                return new Response('', 405, $headers);
            } elseif (RequestBody::read($request) !== '') {
                throw Fault::invalid();
            }
            if ($guides) {
                return new JsonResponse($this->registry->guides($context, $device, $change), 200, $headers);
            }
            if ($reception) {
                return new JsonResponse($this->registry->reception($context, $contact, $change), 200, $headers);
            }
            if ($dialogues) {
                return new JsonResponse($this->registry->dialogues($context, $change), 200, $headers);
            }
            return new JsonResponse($this->registry->timing($context, $contact, $change), 200, $headers);
        } catch (Fault $error) {
            if ($error->retryAfter !== null) {
                $headers['Retry-After'] = (string) $error->retryAfter;
            }
            return new JsonResponse($error->payload(), $error->status, $headers);
        }
    }

    public function handle(Request $request): Response
    {
        $response = $this->respond($request);
        // Opening the app, then a quiet read every two minutes while it stays open: that is what using it means.
        if ($request->getRealMethod() === 'GET' && $response->getStatusCode() === 200 && $this->identity instanceof \Sowapps\SoHub\Identity\Browser
            && in_array($request->getPathInfo(), ['/app/', '/app/access', '/app/quota'], true)) {
            try {
                $context = $this->identity->authenticate($request, 'web');
                $cookie = $context ? $this->identity->prolong($request, $context) : null;
                if ($cookie) $response->headers->setCookie($cookie);
            } catch (\Throwable) {
                // The next use tries again. A page already prepared is never refused for this.
            }
        }
        return $response;
    }

    // This immutable asset has no user, permissions, enrollment or request in scope.
    private static function interfaceAsset(string $language): string
    {
        $copy = json_decode(file_get_contents(self::ROOT.'locales/'.$language.'.json'), true, flags: JSON_THROW_ON_ERROR);
        $escape = static fn (string $text) => htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $label = static fn (string $key) => $escape($copy[$key]);
        ob_start();
        require self::ROOT.'dialogs.php';
        $html = ob_get_clean();
        return "/* @author Florent HAZARD <f.hazard@sowapps.com> */\n"
            .'document.body.dataset.copy='.json_encode(json_encode($copy, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE).";\n"
            .'(() => { const slot = document.getElementById("sessionTemplates"); if (!slot) return;'
            .'slot.innerHTML='.json_encode($html, JSON_THROW_ON_ERROR).'; slot.replaceWith(slot.content); })();';
    }

    private function respond(Request $request): Response
    {
        if ($request->getPathInfo() === '/app/share') {
            // Normally handled on the device by the worker. Before its first start the page opens without the share.
            return new \Symfony\Component\HttpFoundation\RedirectResponse('/app/', 303);
        }
        if ($request->getRealMethod() !== 'GET' && $request->headers->get('Origin') !== $this->origin) {
            return new Response('', 403);
        }
        if (in_array($request->getPathInfo(), ['/app/preferences', '/app/dialogues', '/app/reception', '/app/guides'], true)) {
            return $this->settings($request, $request->getPathInfo() === '/app/dialogues');
        }
        if ($request->getPathInfo() === '/app/agents') {
            $headers = ['Cache-Control' => 'no-store'];
            $id = $this->identity->authenticate($request, 'web');
            if (!$id || $request->headers->get('X-SoHub-View') !== $id) {
                return new Response('', $id ? 403 : 401, $headers);
            }
            try {
                $directory = $this->agents ?? throw Fault::hidden();
                if ($request->server->get('QUERY_STRING', '') !== '') throw Fault::invalid();
                $body = RequestBody::read($request);
                if ($request->getRealMethod() === 'GET') {
                    if ($body !== '') throw Fault::invalid();
                    return new JsonResponse($directory->snapshot($this->registry->view($id)), 200, $headers);
                }
                if ($request->getRealMethod() !== 'POST') return new Response('', 405, $headers);
                $this->registry->admit($id);
                $parts = explode(' ', $body, 2);
                $contact = $directory->request($this->registry->view($id), $parts[0], $parts[1] ?? null);
                if ($contact !== null) return new JsonResponse(['contact' => $contact], 200, $headers);
                return new Response('', 204, $headers);
            } catch (Fault $error) {
                return new Response('', $error->status, $headers);
            }
        }
        if ($request->getPathInfo() === '/app/session' && $request->getRealMethod() === 'POST') {
            $id = $this->identity->authenticate($request, 'web');
            if (!$id || $request->headers->get('X-SoHub-View') !== $id) {
                return new Response('', $id ? 403 : 401);
            }
            try {
                if (!preg_match('/^([0-9a-f-]{36}) (file|unfile|close|reopen)$/D', $request->getContent(), $match) || !Uuid::isValid($match[1])) {
                    throw Fault::invalid();
                }
                $this->registry->admit($id);
                $this->registry->session($id, $match[1], $match[2]);
                return new Response('', 204, ['Cache-Control' => 'no-store']);
            } catch (Fault $error) {
                return new Response('', $error->status);
            }
        }
        if (in_array($request->getPathInfo(), ['/app/withdraw', '/app/force'], true) && $request->getRealMethod() === 'POST') {
            $id = $this->identity->authenticate($request, 'web');
            if (!$id || $request->headers->get('X-SoHub-View') !== $id) {
                return new Response('', $id ? 403 : 401);
            }
            try {
                if (!Uuid::isValid($message = $request->getContent())) {
                    throw Fault::invalid();
                }
                $this->registry->admit($id);
                $request->getPathInfo() === '/app/force'
                    ? $this->registry->force($id, $message) : $this->registry->withdraw($id, $message);
                return new Response('', 204, ['Cache-Control' => 'no-store']);
            } catch (Fault $error) {
                return new Response('', $error->status);
            }
        }
        if ($request->getPathInfo() === '/app/opened' && $request->getRealMethod() === 'POST') {
            $id = $this->identity->authenticate($request, 'web');
            if (!$id || $request->headers->get('X-SoHub-View') !== $id) {
                return new Response('', $id ? 403 : 401);
            }
            try {
                $ids = explode(' ', $request->getContent());
                if (count($ids) !== 2 || !Uuid::isValid($ids[0]) || !Uuid::isValid($ids[1])) {
                    throw Fault::invalid();
                }
                $this->registry->admit($id);
                $this->registry->opened($id, ...$ids);
                return new Response('', 204, ['Cache-Control' => 'no-store']);
            } catch (Fault $error) {
                return new Response('', $error->status);
            }
        }
        if ($request->getPathInfo() === '/app/quota' && $request->getRealMethod() === 'GET') {
            $headers = ['Cache-Control' => 'no-store', 'X-Content-Type-Options' => 'nosniff'];
            $id = $this->identity->authenticate($request, 'web');
            if (!$id || $request->headers->get('X-SoHub-View') !== $id) {
                return new Response('', $id ? 403 : 401, $headers);
            }
            try {
                return new JsonResponse(['readings' => $this->registry->quota($id)], 200, $headers);
            } catch (Fault $error) {
                return new Response('', $error->status, $headers);
            }
        }
        if (in_array($request->getPathInfo(), ['/app/dictation', '/app/dictation/live'], true)) {
            return (new Dictation($this->registry, $this->identity))->handle($request);
        }
        if (str_starts_with($request->getPathInfo(), '/app/v1/')) {
            return (new Api($this->registry, $this->identity, 'web', saved: $this->saved))->handle($request);
        }
        if ($request->getPathInfo() === '/app/device-profile' && $request->getRealMethod() === 'POST') {
            $headers = ['Cache-Control'=>'no-store'];
            $id = $this->identity->authenticate($request, 'web');
            if (!$id || $request->headers->get('X-SoHub-View') !== $id) {
                return new Response('', $id ? 403 : 401, $headers);
            }
            try {
                $this->registry->admit($id);
                if ($request->getContentTypeFormat() !== 'json' || $request->server->get('QUERY_STRING','') !== '') {
                    throw Fault::invalid();
                }
                $this->registry->reportDevice($id, Json::object(RequestBody::read($request)));
                return new Response('', 204, $headers);
            } catch (Fault $error) {
                return new Response('', $error->status, $headers);
            }
        }
        if ($request->getPathInfo() === '/app/push' && $request->getRealMethod() === 'POST') {
            return $this->notifications($request);
        }
        if ($request->getPathInfo() === '/app/connect' && $request->getRealMethod() === 'POST') {
            $id = $this->identity->authenticate($request, 'web');
            if (!$id || $request->headers->get('X-SoHub-View') !== $id) {
                return new Response('', 403);
            }
            try {
                $this->registry->admit($id);
                [$offer, $sharing] = explode(' ', $request->getContent(), 2) + [1 => null];
                ($this->enrollment ?? throw Fault::hidden())->acceptOffer($this->registry->view($id), $offer, $sharing);
                return new Response('', 204, ['Cache-Control' => 'no-store']);
            } catch (Fault $error) {
                return new Response('', $error->status);
            }
        }
        if ($request->getRealMethod() !== 'GET') {
            return new Response('', 405);
        }
        $started = hrtime(true);
        $headers = [
            'Cache-Control' => 'no-store', 'X-Content-Type-Options' => 'nosniff',
            'Referrer-Policy' => 'same-origin',
            'Content-Security-Policy' => "default-src 'none'; script-src 'self'; style-src 'self'; connect-src 'self' http://127.0.0.1:47821"
                .($this->accountOrigin ? ' '.$this->accountOrigin : '').";"
                ." manifest-src 'self'; worker-src 'self'; img-src 'self' blob:; base-uri 'none'; form-action 'self'; frame-ancestors 'none'",
        ];
        $assets = ['manifest.webmanifest' => 'application/manifest+json', 'worker.js' => 'text/javascript',
            'transfer.js' => 'text/javascript',
            'icon-192.png' => 'image/png', 'icon-512.png' => 'image/png', 'signed-out.js' => 'text/javascript'];
        foreach (['sh','permission','reply','quota','start','progress','result'] as $icon) {
            $assets['notice-'.$icon.'.png'] = 'image/png';
        }
        foreach ($assets as $name => $type) {
            if ($request->getPathInfo() === '/app/'.$name) {
                if ($name === 'transfer.js' && $request->query->has('v')) {
                    if ($request->query->get('v') !== self::VERSION) return new Response('', 409, $headers);
                    $headers['Cache-Control'] = 'private, max-age=31536000, immutable';
                }
                return new Response(file_get_contents(self::ROOT.$name), 200, $headers + ['Content-Type' => $type]);
            }
        }
        $context = $this->identity->authenticate($request, 'web');
        // Where the account site sends a sign-out. A view that is still signed in keeps its list.
        if ($request->getPathInfo() === '/app/signed-out' && $this->accountOrigin) {
            return $context ? new \Symfony\Component\HttpFoundation\RedirectResponse($this->accountOrigin.'/home', 303)
                : self::forget($this->accountOrigin.'/home');
        }
        if (!$context) {
            return new Response('', 401, $headers);
        }
        try {
            $viewer = $this->registry->view($context);
            $visible = array_values(array_filter($viewer->operations, static fn ($op) => !$op->hostOnly()));
        } catch (Fault $error) {
            return new Response('', $error->status, $headers);
        }
        if ($request->getPathInfo() === '/app/outbox-key') {
            $secret = $request->cookies->get(\Sowapps\SoHub\Identity\Browser::COOKIE, '');
            if ($request->headers->get('X-SoHub-View') !== $context || !$viewer->source
                || !preg_match('/^[a-f0-9]{64}$/D', $secret)) {
                return new Response('', 403, $headers);
            }
            foreach ([Operation::Send, Operation::Message, Operation::History] as $required) {
                if (!in_array($required, $visible, true)) {
                    return new Response('', 403, $headers);
                }
            }
            $info = implode('/', ['sohub.outbox.v1', $viewer->organization, $viewer->actor, $viewer->source, $context]);
            return new Response(hash_hkdf('sha256', $secret, 32, $info), 200,
                $headers + ['Content-Type' => 'application/octet-stream']);
        }
        if ($request->getPathInfo() === '/app/live') {
            if ($request->headers->get('X-SoHub-View') !== $context) {
                return new Response('', 403, $headers);
            }
            $grant = $this->live?->grant($viewer);
            return $grant ? new JsonResponse($grant, 200, $headers) : new Response('', 204, $headers);
        }
        if ($request->getPathInfo() === '/app/connect') {
            if ($request->headers->get('X-SoHub-View') !== $context) {
                return new Response('', 403, $headers);
            }
            $offers = array_map(static fn ($offer) => [
                'id'=>$offer['id'], 'name'=>$offer['name'], 'until'=>gmdate('c',$offer['until']),
                'renewal'=>isset($offer['prior']), 'contact'=>$offer['prior']['contact'] ?? null,
            ], $this->enrollment?->pendingOffers($viewer) ?? []);
            $checking = $request->headers->get('X-SoHub-Offer');
            $state = is_string($checking) && $this->identity instanceof \Sowapps\SoHub\Identity\Browser
                && in_array(Operation::Contacts, $visible, true) && in_array(Operation::Enroll, $visible, true)
                ? $this->identity->connection($context, $checking, $contact) : null;
            return new JsonResponse(['connection'=>$state, 'contact'=>$contact ?? null, 'offers'=>$offers,
                'offer'=>$offers[0] ?? null], 200, $headers);
        }
        foreach (['network.js' => 'text/javascript', 'offer.js' => 'text/javascript', 'install.js' => 'text/javascript', 'scope.js' => 'text/javascript', 'app.css' => 'text/css', 'app.js' => 'text/javascript',
            'reception.js' => 'text/javascript',
            'phone.js' => 'text/javascript', 'launch.js' => 'text/javascript', 'share.js' => 'text/javascript', 'spoken.js' => 'text/javascript', 'peers.js' => 'text/javascript', 'theme.js' => 'text/javascript', 'preferences.js' => 'text/javascript', 'preferences.css' => 'text/css',
            'foreground.js' => 'text/javascript', 'personal.js' => 'text/javascript', 'inbox.js' => 'text/javascript', 'inbox.css' => 'text/css',
            'device-profile.js' => 'text/javascript',
            'device-guides.js' => 'text/javascript',
            'capture.js' => 'text/javascript', 'capture-live.js' => 'text/javascript', 'capture.css' => 'text/css',
            'saved-screens.js' => 'text/javascript',
            'cancel.js' => 'text/javascript', 'terminal-draft.js' => 'text/javascript',
            'folder-runs.js' => 'text/javascript', 'folder-runs.css' => 'text/css',
            'shared-text.js' => 'text/javascript',
            'quota.js' => 'text/javascript', 'quota.css' => 'text/css', 'sessions.js' => 'text/javascript', 'sessions.css' => 'text/css', 'touch.js' => 'text/javascript', 'touch.css' => 'text/css', 'pictures.js' => 'text/javascript', 'voice-field.js' => 'text/javascript', 'dictation.js' => 'text/javascript', 'recorder.js' => 'text/javascript',
            'conversation.css' => 'text/css', 'conversation.js' => 'text/javascript', 'messages.js' => 'text/javascript',
            'trees.css' => 'text/css', 'trees.js' => 'text/javascript',
            'thread-drawer.css' => 'text/css', 'thread-drawer.js' => 'text/javascript',
            'form-schema.js' => 'text/javascript', 'forms.js' => 'text/javascript', 'forms.css' => 'text/css',
            'ui-fr.js' => 'text/javascript', 'ui-en.js' => 'text/javascript',
            'form-files.js' => 'text/javascript', 'form-files.css' => 'text/css', 'form-drafts.js' => 'text/javascript',
            'continuations.js' => 'text/javascript',
            'actions.css' => 'text/css', 'actions.js' => 'text/javascript',
            'emoji-data.js' => 'text/javascript', 'emoji-picker.js' => 'text/javascript',
            'reactions.js' => 'text/javascript', 'reactions.css' => 'text/css',
            'questions.js' => 'text/javascript', 'questions.css' => 'text/css', 'live.js' => 'text/javascript', 'lots.js' => 'text/javascript', 'recovery.js' => 'text/javascript', 'outbox.js' => 'text/javascript',
            'keyboard.js' => 'text/javascript', 'attachments.js' => 'text/javascript', 'editor.js' => 'text/javascript',
            'layout.css' => 'text/css', 'manage.css' => 'text/css', 'manage.js' => 'text/javascript'] as $name => $type) {
            if ($request->getPathInfo() === '/app/'.$name) {
                // The page names each file with its version. That exact file never changes, so the device keeps it.
                $versioned = $request->query->has('v');
                // A page of another release never receives a file of this one.
                if ($versioned && $request->query->get('v') !== self::VERSION) {
                    return new Response('', 409, $headers);
                }
                $kept = $versioned ? ['Cache-Control' => 'private, max-age=31536000, immutable'] : [];
                $bytes = match ($name) {
                    'ui-fr.js', 'ui-en.js' => self::interfaceAsset(substr($name,3,2)),
                    default => file_get_contents(self::ROOT.$name),
                };
                return new Response($bytes, 200, $kept + $headers + ['Content-Type' => $type]);
            }
        }
        $management = (bool) array_filter($visible, static fn ($op) => $op->humanOnly());
        $managing = $management && $request->getPathInfo() === '/app/access';
        if (!$managing && $request->getPathInfo() !== '/app/') {
            return new Response('', 404, $headers);
        }
        $headers['X-SoHub-Version'] = self::VERSION;
        if ($request->headers->has('X-SoHub-View')) {
            if ($request->headers->get('X-SoHub-View') !== $context) {
                return new Response('', 403, $headers);
            }
            if ($managing || $request->headers->get('X-SoHub-Check') === '1') {
                return new Response('', 204, $headers);
            }
        }
        if (in_array(Operation::PairOffer, $visible, true)) {
            $managing = true;
        }
        $language = $request->getPreferredLanguage(['en', 'fr']);
        $copy = json_decode(file_get_contents(self::ROOT.'locales/'.$language.'.json'), true, flags: JSON_THROW_ON_ERROR);
        $operations = array_map(static fn (Operation $op) => $op->operation(),
            array_values(array_filter($visible, static fn (Operation $op) => $op->major() === 1)));
        $can = static fn (Operation $op): bool => in_array($op, $visible, true);
        // Stable cache partition only. Every write also requires this exact live browser view.
        $preferenceScope = $viewer->canChooseTiming()
            ? hash('sha256', 'sohub.preferences.v1/'.$viewer->actor.'/'.$viewer->organization) : '';
        $account = $this->accountOrigin;
        $progressDetail = getenv('SOHUB_PROGRESS_DETAIL') === 'plan' ? 'plan' : 'lot';
        $first = $this->identity instanceof \Sowapps\SoHub\Identity\Browser && $this->identity->canInitialize($context);
        $workspace = $this->identity instanceof \Sowapps\SoHub\Identity\Browser
            ? $this->identity->workspace($context) : [];
        $setup = $can(Operation::PairOffer);
        $offers = $this->enrollment?->pendingOffers($viewer) ?? [];
        ob_start();
        require self::ROOT.'shell.php';
        $page = preg_replace('~("/app/[a-z-]+\.(?:js|css))"~', '$1?v='.self::VERSION.'"', ob_get_clean());
        // Tells the launch measure how long the page took to prepare here.
        $headers['Server-Timing'] = 'app;dur='.intdiv(hrtime(true) - $started, 1_000_000);
        return new Response($page, 200, $headers);
    }
}
