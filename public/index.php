<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Http\AccountSite;
use Sowapps\SoHub\Http\Api;
use Sowapps\SoHub\Http\HubSite;
use Sowapps\SoHub\Http\Mcp\Transport;
use Sowapps\SoHub\Http\Web;
use Sowapps\SoHub\Http\WorkstationIntake;
use Sowapps\SoHub\Http\Images;
use Sowapps\SoHub\Http\TerminalImages;
use Sowapps\SoHub\Http\SavedCaptures;
use Sowapps\SoHub\Http\TerminalControls;
use Sowapps\SoHub\Identity\Browser;
use Sowapps\SoHub\Identity\Issuer;
use Sowapps\SoHub\Infrastructure\LocalAuditKeys;
use Sowapps\SoHub\Infrastructure\BearerIdentity;
use Sowapps\SoHub\Infrastructure\Database;
use Sowapps\SoHub\Infrastructure\FilesystemImages;
use Sowapps\SoHub\Infrastructure\McpSessions;
use Sowapps\SoHub\Infrastructure\Realtime;
use Sowapps\SoHub\Infrastructure\Services;
use Sowapps\SoHub\Infrastructure\TerminalImage;
use Sowapps\SoHub\Infrastructure\SavedCaptures as CaptureStore;
use Sowapps\SoHub\Infrastructure\{TerminalCancel, TerminalDraft, TerminalPermission};
use Sowapps\SoHub\Infrastructure\LocalEnrollment;
use Sowapps\SoHub\Infrastructure\LocalAgents;
use Sowapps\SoHub\Application\FolderAgents;
use Sowapps\SoHub\Infrastructure\WebPush;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

require dirname(__DIR__).'/vendor/autoload.php';

function handleRequest(Request $request): Response
{
    $origin = $request->getSchemeAndHttpHost();
    $hub = getenv('SOHUB_ORIGIN');
    $account = getenv('SOHUB_ACCOUNT_ORIGIN');
    $mcp = getenv('SOHUB_MCP_ORIGIN');
    if (!$request->isSecure() || !in_array($origin, [$hub, $account, $mcp], true)) {
        return new Response('', 404);
    }
    if ($origin === $hub && $request->getPathInfo() === '/.well-known/assetlinks.json') {
        // Public by nature: tells the phone which signed application may show this site without an address bar.
        $certificate = (string) getenv('SOHUB_ANDROID_CERT');
        return $certificate === '' ? new Response('', 404) : new \Symfony\Component\HttpFoundation\JsonResponse([[
            'relation' => ['delegate_permission/common.handle_all_urls', 'delegate_permission/common.use_as_origin'],
            'target' => ['namespace' => 'android_app', 'package_name' => 'com.sowapps.sohub', 'sha256_cert_fingerprints' => [$certificate]],
        ]], 200, ['Cache-Control' => 'public, max-age=3600']);
    }
    $pdo = new PDO(getenv('SOHUB_DSN'), getenv('PGUSER') ?: null, getenv('PGPASSWORD') ?: null);
    (new Sowapps\SoHub\Infrastructure\Recovery($pdo))->requireReady();
    $db = new Database($pdo);
    $path = $request->getPathInfo();
    if ($origin === $account || $origin === $hub && !str_starts_with($path, '/api/')) {
        $issuer = new Issuer($db, $account, file_get_contents(getenv('SOHUB_SIGNING_KEY_FILE')), $mcp.'/mcp');
        if ($origin === $account) {
            return (new AccountSite($db, $issuer))->handle($request);
        }
    }
    $images = new FilesystemImages();
    $registry = Services::registry($pdo, new LocalAuditKeys(), $images);
    if ($origin === $mcp) {
        $metadata = '/.well-known/oauth-protected-resource/mcp';
        if ($path === $metadata) {
            return new \Symfony\Component\HttpFoundation\JsonResponse(['resource' => $mcp.'/mcp',
                'authorization_servers' => [$account], 'scopes_supported' => ['mcp']]);
        }
        if ($path !== '/mcp') {
            return new Response('', 404);
        }
        $door = new Transport($registry, new BearerIdentity($db, $mcp.'/mcp'), new McpSessions($db), []);
        $result = $door->handle($request);
        if ($result->getStatusCode() === 401) {
            $result->headers->set('WWW-Authenticate', 'Bearer resource_metadata="'.$mcp.$metadata.'"');
        }
        return $result;
    }
    if (str_starts_with($path, '/api/')) {
        if ($path === WorkstationIntake::PATH) {
            $inbox = new Sowapps\SoHub\Infrastructure\WorkstationInbox($db);
            return (new WorkstationIntake($inbox, getenv('SOHUB_FORGE_EDGE_AUTH') === '1'))->handle($request);
        }
        if ($path === '/api/v1/workstation/lease') {
            $leases = new Sowapps\SoHub\Infrastructure\WorkstationGrant($db, (string)getenv('SOHUB_LOCAL_PAIRING_SOURCE'));
            return (new Sowapps\SoHub\Http\Workstation($leases, $images))->handle($request, BearerIdentity::workstation($request));
        }
        if (str_starts_with($path, '/api/v1/saved-captures/')) {
            return (new SavedCaptures($registry, new BearerIdentity($db), 'api', new CaptureStore($db)))->handle($request);
        }
        if (str_starts_with($path, '/api/v1/form-files/')) {
            return (new Sowapps\SoHub\Http\FormResources($db, new BearerIdentity($db), 'api', $images))->handle($request);
        }
        if (str_starts_with($path, '/api/v1/images/')) {
            return (new Images($db, new BearerIdentity($db), 'api', $images))->handle($request);
        }
        if (str_starts_with($path, '/api/v1/terminal-image/')) {
            return (new TerminalImages($db, new BearerIdentity($db), 'api'))->handle($request);
        }
        $cancels = new TerminalCancel($db);
        $drafts = new TerminalDraft($db);
        if (str_starts_with($path, '/api/v1/terminal-cancel/') || str_starts_with($path, '/api/v1/terminal-draft/')
            || str_starts_with($path, '/api/v1/terminal-permission/')) {
            return (new TerminalControls($registry, new BearerIdentity($db), 'api', $cancels, $drafts,
                new TerminalPermission($db)))->handle($request);
        }
        return (new Api($registry, new BearerIdentity($db), images: new TerminalImage($db), cancels: $cancels, drafts: $drafts))->handle($request);
    }
    $client = $db->run("SELECT id FROM relying_party WHERE kind = 'hub' AND enabled AND redirect_uri = ?",
        [$hub.'/callback'])->fetchColumn();
    $browser = new Browser($db, $issuer, $hub, $client);
    $reader = Sowapps\SoHub\Infrastructure\LocalTextReader::configured();
    if ($path === '/app/shared-text') {
        if (!$reader) return new Response('',404,['Cache-Control'=>'no-store']);
        $folders = new Sowapps\SoHub\Infrastructure\SharedTextGrants($db,new Sowapps\SoHub\Infrastructure\CurrentAccess($db));
        $viewer = new Sowapps\SoHub\Application\SharedText($registry,$folders,$reader);
        return (new Sowapps\SoHub\Http\SharedText($registry,$browser,$viewer))->handle($request);
    }
    if ($path === '/app/saved-captures' || str_starts_with($path, '/app/saved-captures/')) {
        return (new SavedCaptures($registry, $browser, 'web', new CaptureStore($db)))->handle($request);
    }
    if ($path === '/app/form-continuations' || str_starts_with($path, '/app/form-continuations/')
        || str_starts_with($path, '/app/form-drafts/') || str_starts_with($path, '/app/form-files/')) {
        return (new Sowapps\SoHub\Http\FormResources($db, $browser, 'web', $images))->handle($request);
    }
    if (str_starts_with($path, '/app/images/')) {
        return (new Images($db, $browser, 'web', $images))->handle($request);
    }
    if (str_starts_with($path, '/app/terminal-image/')) {
        return (new TerminalImages($db, $browser, 'web'))->handle($request);
    }
    if (str_starts_with($path, '/app/terminal-cancel/') || str_starts_with($path, '/app/terminal-draft/')
        || str_starts_with($path, '/app/terminal-permission/')) {
        return (new TerminalControls($registry, $browser, 'web', new TerminalCancel($db), new TerminalDraft($db),
            new TerminalPermission($db)))->handle($request);
    }
    $web = new Web($registry, $browser, $hub, WebPush::configured($db), $account, Realtime::subscriptions(),
        new LocalEnrollment($registry), new FolderAgents(new LocalAgents($db)), new CaptureStore($db), $reader!==null);
    return (new HubSite($web, $browser))->handle($request);
}

try {
    $response = handleRequest(Request::createFromGlobals());
} catch (Throwable $error) {
    error_log('SoHub request failed ('.$error::class.').');
    $response = new Response('', 503);
}
$response->send();
