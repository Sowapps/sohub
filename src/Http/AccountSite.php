<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Http;

use PDO;
use Sowapps\SoHub\Identity\Accounts;
use Sowapps\SoHub\Identity\Browser;
use Sowapps\SoHub\Identity\Issuer;
use Sowapps\SoHub\Identity\PasswordStep;
use Sowapps\SoHub\Identity\Delegations;
use Sowapps\SoHub\Infrastructure\Database;
use Sowapps\SoHub\Protocol\Fault;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Uid\Uuid;

final readonly class AccountSite
{
    private const string COOKIE = '__Host-account';
    private const string ROOT = __DIR__.'/../../web/';
    private Accounts $accounts;

    public function __construct(private Database $db, private Issuer $issuer)
    {
        $this->accounts = new Accounts($db);
    }

    public function handle(Request $request): Response
    {
        try {
            $response = $this->route($request);
        } catch (Fault $error) {
            $response = new JsonResponse(['error' => $request->getPathInfo() === '/token' ? 'invalid_grant' : 'invalid_request'],
                $request->getPathInfo() === '/token' ? 400 : $error->status);
        } catch (\Symfony\Component\HttpFoundation\Exception\BadRequestException|\TypeError) {
            $response = new Response('', 400);
        }
        $response->headers->add(['Cache-Control' => 'no-store', 'Referrer-Policy' => 'same-origin',
            'X-Content-Type-Options' => 'nosniff', 'Content-Security-Policy' => "default-src 'none'; script-src 'self';"
                ." style-src 'self'; base-uri 'none'; frame-ancestors 'none'; form-action 'self'"]);
        if ($request->getPathInfo() === '/authorize' && $response->isSuccessful()) {
            $uri = $request->query->get('redirect_uri', '');
            if (preg_match('~^https://[a-z0-9.-]+/~D', $uri)) {
                $policy = $response->headers->get('Content-Security-Policy');
                $response->headers->set('Content-Security-Policy', $policy.' https://'.parse_url($uri, PHP_URL_HOST));
            }
        }
        if ($response->isRedirect() && str_starts_with($response->headers->get('Location', ''), 'https://')) {
            // The target was validated against an exact registered callback.
            $response->headers->set('Content-Security-Policy', "default-src 'none'; frame-ancestors 'none'");
        }
        return $response;
    }

    private function route(Request $request): Response
    {
        $path = $request->getPathInfo();
        $post = $request->getRealMethod() === 'POST';
        $query = $request->query->all();
        $data = $request->request;
        if ($request->getRealMethod() === 'GET') {
            switch ($path) {
                case '/.well-known/oauth-authorization-server':
                case '/.well-known/openid-configuration':
                    return new JsonResponse($this->issuer->discovery());
                case '/keys':
                    return new JsonResponse($this->issuer->keys());
                case '/account.css':
                case '/login.js':
                case '/invite.js':
                    return new Response(file_get_contents(self::ROOT.substr($path, 1)), 200,
                        ['Content-Type' => $path === '/account.css' ? 'text/css' : 'text/javascript']);
                case '/userinfo':
                    if (!preg_match('/^Bearer ([\w-]{43})$/D', $request->headers->get('Authorization', ''), $match)) {
                        return new Response('', 401);
                    }
                    $person = $this->issuer->principal($match[1]);
                    return new JsonResponse(['sub' => $person['actor_id'], 'organization' => $person['organization_id']]);
            }
        } elseif (!$post) {
            return new Response('', 405);
        } elseif ($path === '/token') {
            return new JsonResponse($this->issuer->exchange($data->all()));
        } elseif ($path === '/revoke' && Uuid::isValid($data->get('client_id', ''))) {
            $this->issuer->revoke($data->get('client_id'), $data->get('token', ''));
            return new Response('');
        } elseif ($request->headers->get('Origin') !== $this->issuer->origin) {
            throw Fault::denied();
        }
        if (!in_array($path, ['/', '/home', '/people', '/authorize', '/invite', '/recover', '/password', '/sign-in'], true)) {
            throw Fault::hidden();
        }
        $app = $path === '/authorize' ? $this->issuer->client($query) : null;
        $login = $request->cookies->get(self::COOKIE, '');
        $action = $post ? $data->get('action') : null;
        $failed = false;
        if ($path === '/recover' && $action === 'accept') {
            $this->accounts->recover($data->get('code', ''), $data->get('password', ''));
            return new RedirectResponse('/sign-in', 303);
        }
        if ($path === '/invite' && $action === 'accept') {
            $this->accounts->accept($data->get('code', ''), $data->get('password', ''));
            return new RedirectResponse('/sign-in', 303);
        }
        $step = null;
        if ($action === 'login' || $action === 'replace') {
            $replacement = $action === 'replace' ? $data->get('new', '') : null;
            if ($replacement !== null && $replacement !== $data->get('confirmation')) {
                $replacement = '';
            }
            $result = $this->accounts->signIn($data->get('email', ''), $data->get('password', ''),
                (string) $request->server->get('REMOTE_ADDR'), $login, $replacement);
            if (is_string($result)) {
                $login = $result;
                unset($query['switch']);
                $next = $app ? '/authorize?'.http_build_query($query) : '/home';
                $response = new RedirectResponse($next, 303);
                $response->headers->setCookie(Browser::cookie(self::COOKIE, $login)
                    ->withExpires(strtotime($this->accounts->person($login)['deadline'])));
                return $response;
            }
            $step = $result;
            $failed = $step === null;
        }
        try {
            $person = $this->accounts->person($login ?: '');
        } catch (Fault) {
            $person = null;
        }
        $signIn = $failed || !$person || $path === '/sign-in' || ($app && isset($query['switch']));
        $page = in_array($path, ['/invite','/recover'], true) ? 'invite' : ($signIn ? 'sign-in' : 'home');
        if ($step) {
            $page = 'temporary';
        }
        $viewId = $person['id'] ?? '';
        if ($post && $page === 'home' && $data->get('account_view') !== $viewId) {
            throw Fault::denied();
        }
        if ($page === 'home') {
            $actor = $person['actor_id'];
            $organizations = $this->db->run('SELECT o.id, coalesce(n.name, o.id::text) AS name FROM organization o
                JOIN membership m ON m.organization_id = o.id LEFT JOIN organization_name n ON n.organization_id = o.id
                WHERE m.actor_id = ? AND m.enabled AND o.enabled ORDER BY name', [$actor])->fetchAll(PDO::FETCH_ASSOC);
            $delegations = new Delegations($this->db);
            if ($action === 'export') {
                $data = (new \Sowapps\SoHub\Identity\PersonalData($this->db))->export($login);
                return new JsonResponse($data, 200, ['Content-Disposition' => 'attachment; filename="sohub.json"']);
            }
            if ($action === 'withdraw') {
                $delegations->withdraw($login, $data->get('grant', ''));
                return new RedirectResponse('/home', 303);
            }
            $grants = $delegations->listing($actor);
            if ($action === 'logout') {
                $this->accounts->logout($login, $data->get('session'));
                return new RedirectResponse('/home', 303);
            }
            if ($path === '/authorize') {
                $assistant = $app['kind'] === 'assistant';
                $page = $assistant ? 'allow' : 'setup';
                if ($assistant && $action === 'refuse') {
                    return new RedirectResponse($app['redirect_uri'].'?'.http_build_query(['error' => 'access_denied',
                        'state' => $query['state'], 'iss' => $this->issuer->origin]), 303);
                }
                $direct = !$post && $app['kind'] === 'hub' && count($organizations) === 1;
                if ($direct || $action === ($assistant ? 'allow' : 'open')) {
                    $org = $direct ? $organizations[0]['id'] : $data->get('organization', '');
                    $code = $this->issuer->authorize($login, $query, $org, $direct ? [] : $data->all('tools'));
                    $url = $app['redirect_uri'].(str_contains($app['redirect_uri'], '?') ? '&' : '?');
                    return new RedirectResponse($url.http_build_query(['code' => $code, 'state' => $query['state'],
                        'iss' => $this->issuer->origin]), 303);
                }
            } elseif ($path === '/password') {
                $page = 'password';
                if ($action === 'change') {
                    $password = $data->get('password', '');
                    $failed = $password !== $data->get('confirmation') || $password === $data->get('old');
                    if (!$failed) {
                        try {
                            $this->accounts->changePassword($login, $data->get('old', ''), $password);
                            return new RedirectResponse('/sign-in', 303);
                        } catch (Fault) {
                            $failed = true;
                        }
                    }
                }
            } elseif ($path === '/people') {
                $page = 'people';
                $this->accounts->admin($login);
                if ($action === 'invite') {
                    $link = $this->issuer->origin.'/invite#'.$this->accounts->invite($login, $data->get('organization', ''),
                        $data->get('name', ''), $data->get('email', ''));
                }
                $people = $this->db->run('SELECT actor_id, name, email, super_administrator FROM account JOIN person_access USING (actor_id)
                    WHERE usable ORDER BY name, actor_id LIMIT 100')->fetchAll(PDO::FETCH_ASSOC);
                $selected = $request->query->get('person', $people[0]['actor_id']);
                if (!in_array($selected, array_column($people, 'actor_id'), true)) {
                    throw Fault::hidden();
                }
                if ($action === 'reset' && $selected === $data->get('target')) {
                    $temporary = $this->accounts->resetPassword($login, $selected);
                }
                if (in_array($action, ['save','close'], true)) {
                    $this->update($login, $selected, $action, $data->all('apps'));
                    return new RedirectResponse('/people', 303);
                }
                $person = $people[array_search($selected, array_column($people, 'actor_id'), true)];
            }
            $apps = $this->db->run("SELECT r.*, a.actor_id IS NOT NULL AS allowed FROM relying_party r
                LEFT JOIN app_permission a ON a.client_id = r.id AND a.actor_id = ?
                WHERE r.enabled AND r.kind <> 'assistant' ORDER BY r.name", [$selected ?? $actor])->fetchAll(PDO::FETCH_ASSOC);
            $sessions = $this->db->run('SELECT id, created_at FROM login_session WHERE actor_id = ? AND revoked_at IS NULL
                AND deadline > clock_timestamp() ORDER BY created_at DESC', [$actor])->fetchAll(PDO::FETCH_ASSOC);
        }
        $language = $request->getPreferredLanguage(['en','fr']);
        $copy = json_decode(file_get_contents(self::ROOT.'locales/'.$language.'.json'), true, flags: JSON_THROW_ON_ERROR);
        ob_start();
        require self::ROOT.'account.php';
        $response = new Response(ob_get_clean());
        // Coming back to the account is a use as well.
        if ($person && !$signIn && ($end = Accounts::prolong($this->db, $login))) {
            $response->headers->setCookie(Browser::cookie(self::COOKIE, $login)->withExpires($end));
        }
        return $response;
    }

    private function update(string $login, string $actor, string $action, array $apps): void
    {
        $this->db->transaction(function () use ($login, $actor, $action, $apps) {
            $admin = $this->accounts->admin($login);
            if ($admin === $actor) {
                throw Fault::denied();
            }
            if ($action === 'close') {
                $this->db->run('UPDATE person_access SET usable = false WHERE actor_id = ?', [$actor]);
                $this->db->run('UPDATE login_session SET revoked_at = now() WHERE actor_id = ?', [$actor]);
            } else {
                $clients = $this->db->run("SELECT id FROM relying_party WHERE enabled AND kind <> 'assistant' FOR SHARE")
                    ->fetchAll(PDO::FETCH_COLUMN);
                foreach ($clients as $client) {
                    if (in_array($client, $apps, true)) {
                        $this->db->run('INSERT INTO app_permission VALUES (?, ?) ON CONFLICT DO NOTHING', [$actor, $client]);
                    } else {
                        $this->db->run('DELETE FROM app_permission WHERE actor_id = ? AND client_id = ?', [$actor, $client]);
                        $this->db->run('UPDATE app_grant SET revoked_at = now() WHERE client_id = ?
                            AND login_id IN (SELECT id FROM login_session WHERE actor_id = ?)', [$client, $actor]);
                        $this->db->run('UPDATE access_context SET revoked_at = now() WHERE client_id = ? AND actor_id = ?',
                            [$client, $actor]);
                    }
                }
            }
            $this->accounts->event($admin, $action, $actor);
        });
    }
}
