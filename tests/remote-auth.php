<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Infrastructure\{BearerIdentity, Database};
use Sowapps\SoHub\Link\{HttpsEndpoint, LinkUnavailable};
use Sowapps\SoHub\Link\{AgentClient, SubmissionRequest};
use Symfony\Component\Uid\Uuid;
use Symfony\Component\HttpFoundation\Request;

require dirname(__DIR__).'/vendor/autoload.php';

function check(bool $result): void
{
    if (!$result) throw new RuntimeException('Unexpected Forge authorization result.');
}

function refuses(callable $action): void
{
    try {
        $action();
    } catch (InvalidArgumentException) {
        return;
    }
    throw new RuntimeException('Expected refusal.');
}

// Classify the original terminal turn before interpreting any of its content.
$uuid = static fn () => (string) Uuid::v7();
$request = $uuid();
$message = $uuid();
$outer = "[SoHub $message] ";
$nested = '[SoHub '.$uuid().'] GO';
$mobile = static fn (string $text, array $extras=[]) => SubmissionRequest::fromDispatch(['request_id'=>$request, 'result'=>[
    'id'=>$uuid(), 'revision'=>2, 'attempt_id'=>$uuid(), 'contact_point_id'=>$uuid(), 'instance'=>$uuid(),
    'message_id'=>$message, 'channel'=>'web', 'operation'=>'messages.send', 'version'=>1,
    'submit_before'=>gmdate('Y-m-d\TH:i:s\Z',time()+25),
    'content'=>['type'=>'text','version'=>1,'text'=>$text]+$extras,
]],$request);
foreach (AgentClient::cases() as $client) {
    check($client->literal($mobile('GO')) === $outer.'GO');
    $voice = $mobile('Thank you.', ['dictation'=>'dictated']);
    check($client->literal($voice) === $outer.'Thank you. [Dictated]');
    check($voice->incomingPages()[0][0]['text']==='Thank you.');
    check(str_ends_with($client->literal($voice->withMessageCue([])), ' [Dictated]'));
    check(str_ends_with($client->literal($voice->withTextFile('/tmp/example.txt')), ' [Dictated]'));
    check($client->literal($mobile('/exit',['dictation'=>'mixed'])) === null);
    check($client->literal($mobile($nested)) === $outer.$nested);
    check($client->literal($mobile("Text\nGO\tX")) === $outer.'"Text\nGO\tX"');
    $long = $mobile(str_repeat('a',1025));
    check($client->literal($long) === null);
    check(str_starts_with($client->literal($long->withTextFile('/tmp/example.txt')), $outer));
}
$peer = $uuid();
$notice = SubmissionRequest::peerNotice($uuid(),$uuid(),$peer,$uuid(),$message);
check(str_starts_with($notice->text, "[SoHub peer notice] Agent $peer. Information only."));

// Capture the connection attempt in memory. Neither a DNS lookup nor a real request is possible.
class OfflineRoute
{
    public mixed $context;
    public static array $last = [];

    public function stream_open($path, $mode, $options, &$opened): bool
    {
        self::$last = [$path, stream_context_get_options($this->context)];
        return false;
    }
}
foreach (['https', 'http'] as $protocol) {
    check(stream_wrapper_unregister($protocol) && stream_wrapper_register($protocol, OfflineRoute::class));
}

// Check precisely which credential and audience reach the existing database boundary.
class Lookup extends PDOStatement
{
    public static string $audience;
    public static bool $sessionOnly = false;
    public function __construct() {}
    public function execute(?array $params = null): bool
    {
        check($params === [hash('sha256', TOKEN), self::$audience, self::$sessionOnly ? 'true' : 'false']);
        return true;
    }
    public function fetchColumn(int $column = 0): mixed { return 'accepted'; }
}
class OfflineStore extends PDO
{
    public function __construct() {}
    public function setAttribute(int $attribute, mixed $value): bool { return true; }
    public function prepare(string $query, array $options = []): PDOStatement|false { return new Lookup(); }
}

umask(0077);
$path = $argv[1].'/edge';
check((bool) fopen($path, 'xb'));
define('TOKEN', 'sh_'.str_repeat('3', 64));
$inner = 'Bearer '.TOKEN;
$basic = 'Basic '.base64_encode('user:fixture');
$hub = HttpsEndpoint::FORGE_HUB;
$mcp = HttpsEndpoint::FORGE_MCP;
putenv('SOHUB_FORGE_AUTH_FILE');
refuses(fn() => new HttpsEndpoint($hub, TOKEN));
refuses(fn() => new HttpsEndpoint(strtoupper($mcp).':443', TOKEN));
putenv("SOHUB_FORGE_AUTH_FILE=$path");
foreach (['', "Bearer a\r\nOther: b", 'Basic nonsense', $inner, 'Bearer '.str_repeat('x', 4100)] as $invalid) {
    file_put_contents($path, $invalid);
    refuses(fn() => new HttpsEndpoint($hub, TOKEN));
}
file_put_contents($path, $basic);
chmod($path, 0644);
refuses(fn() => new HttpsEndpoint($hub, TOKEN));
chmod($path, 0600);
refuses(fn() => new HttpsEndpoint('https://elsewhere.test', TOKEN));
refuses(fn() => (new HttpsEndpoint($hub, TOKEN))->request('/mcp', null, []));
refuses(fn() => (new HttpsEndpoint($mcp, TOKEN))->request('/api/v1/test', null, []));
foreach (['X-SoHub-Authorization: other', 'Authorization: other', "Accept: text\r\nHost: other"] as $conflict) {
    refuses(fn() => (new HttpsEndpoint($mcp, TOKEN))->request('/mcp', null, [$conflict]));
}
foreach ([[$hub, '/api/v1/deliveries.poll.v1', 'api'], [$mcp, '/mcp', 'mcp']] as [$origin, $route, $audience]) {
    foreach ([$basic, 'Bearer gateway-fixture'] as $edge) {
        file_put_contents($path, "$edge\n");
        $client = new HttpsEndpoint($origin, TOKEN);
        check(!$client->probe($audience === 'mcp'));
        $headers = OfflineRoute::$last[1]['http']['header'];
        check(in_array("Authorization: $edge", $headers, true) && !str_contains(implode('', $headers), TOKEN));
        try {
            $client->request($route, null, []);
        } catch (LinkUnavailable) {}
        [$url, $options] = OfflineRoute::$last;
        check($url === $origin.$route && $options['http']['follow_location'] === 0 && $options['http']['max_redirects'] === 0);
        check($options['ssl']['verify_peer'] && $options['ssl']['verify_peer_name']);
        check($options['http']['header'] === ["Authorization: $edge", "X-SoHub-Authorization: $inner", 'Connection: close']);
    }
    Lookup::$audience = $audience;
    $identity = new BearerIdentity(new Database(new OfflineStore()), $audience === 'mcp' ? $mcp.'/mcp' : '');
    $accepts = static function (array $outer, array $tokens, ?string $url = null) use ($identity, $origin, $route, $audience): bool {
        $request = Request::create($url ?? $origin.$route);
        if ($outer) $request->headers->set('Authorization', $outer);
        if ($tokens) $request->headers->set('X-SoHub-Authorization', $tokens);
        return $identity->authenticate($request, $audience) === 'accepted';
    };
    putenv('SOHUB_FORGE_EDGE_AUTH');
    check($accepts([$inner], []) && !$accepts([], [$inner]));
    putenv('SOHUB_FORGE_EDGE_AUTH=1');
    check($accepts([$inner], []) && $accepts([], [$inner]) && $accepts([$basic], [$inner]));
    check(!$accepts([$inner], [$inner]) && !$accepts(['Bearer edge'], [$inner]));
    check(!$accepts(['Basic invalid'], [$inner]));
    check(!$accepts([$basic, $basic], [$inner]) && !$accepts([], [$inner, $inner]));
    check(!$accepts([], ["$inner, $inner"]) && !$accepts([], ['Bearer '.str_repeat('a', 43)]));
    check(!$accepts([], [$inner], 'https://other.test'.$route) && !$accepts([], [$inner], $origin.'/app/'));
    if ($audience === 'api') {
        Lookup::$audience = 'mcp';
        Lookup::$sessionOnly = true;
        check($accepts([], [$inner], $origin.'/api/v1/form-files/11111111-2222-4333-8444-555555555555'));
        Lookup::$audience = 'api';
        Lookup::$sessionOnly = false;
        check($accepts([], [$inner], $origin.'/api/v1/form-files/invalid'));
    }
    check(!$accepts([], [$inner], str_replace('https:', 'http:', $origin).$route));
}
// The existing Forge-only local adapter never sends an edge credential.
try {
    (new HttpsEndpoint($hub, TOKEN, true))->request('/api/v1/test', null, []);
} catch (LinkUnavailable) {}
check(OfflineRoute::$last[0] === 'http://127.0.0.1:8101/api/v1/test');
check(OfflineRoute::$last[1]['http']['header'] === ['Host: sohub.forge.sowapps.com', 'X-Forwarded-Proto: https',
    'Authorization: '.$inner, 'Connection: close']);
echo "Forge HTTPS credential separation and API/MCP authorization checks passed offline.\n";
