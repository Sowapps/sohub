<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Http\AccountSite;
use Sowapps\SoHub\Identity\{AssistantRegistration, Issuer};
use Sowapps\SoHub\Infrastructure\Database;
use Sowapps\SoHub\Protocol\{Fault, Operation};
use Symfony\Component\HttpFoundation\Request;

// An isolated installation, phone login and registered agent. No provider or operator credentials.
$store = new Database($db);
$org = $f->id('home');
$grant('phone', Operation::Inbox);
$grant('phone', Operation::Receive);
$phone = $f->id('phone.point');
// This scenario uses the actual web inbox instead of the fixture's second host.
$f->sql('UPDATE host_binding SET revoked_at=now() WHERE context_id=?', [$f->id('mobile-link')]);
$actor = $f->id('person');
$login = bin2hex(random_bytes(24));
$session = $f->id('login');
$f->sql("INSERT INTO account (actor_id, email, name, password_hash) VALUES (?, 'alex@example.org','Alex','disabled')", [$actor]);
$f->sql('INSERT INTO login_session (id,digest,actor_id,deadline) VALUES (?,?,?,?)',
    [$session, hash('sha256', $login), $actor, $until]);
$device = bin2hex(random_bytes(32));
$f->sql('INSERT INTO web_login VALUES (?,?,?,?)', [hash('sha256','test'), $session, $f->id('phone'), hash('sha256',$device)]);
$agent = $call(Operation::Register, ['name'=>'Test peer', 'valid_until'=>$until, 'sharing'=>true,
    'outbound'=>true, 'thread_key'=>hash('sha256','test'), 'instance'=>$f->id('test.agent')], bearer:$key);
$peer = $agent['contact_point_id'];
$registration = new AssistantRegistration($store);
$callback = 'https://chatgpt.com/connector/oauth/fixture';
$deny = static function (callable $fn) use ($f) {
    try {
        $fn();
        throw new RuntimeException('Request accepted unexpectedly');
    } catch (Fault $fault) {
        $f->check(in_array($fault->status,[400,403,404],true), 'Denied without disclosing other data');
    }
};
$deny(fn () => $registration->register($callback.'.example.org', $org, $phone, $peer));
$deny(fn () => $registration->register($callback, $org, $f->id('other.point'), $peer));
$deny(fn () => $registration->register($callback, $f->id('away'), $phone, $peer));
$client = $registration->register($callback, $org, $phone, $peer);
$diagnostic = new \Sowapps\SoHub\Infrastructure\AssistantDiagnostic($store);
$latest = fn () => $diagnostic->inspect($client)['grants'][0];
$f->check(!$diagnostic->inspect($org)['registered'] && $latest()['connection']==='awaiting consent',
    'No false grant from a registration or unrelated identifier');
$deny(fn () => $registration->offer($client, $f->id('second')));
openssl_pkey_export(openssl_pkey_new(['private_key_bits'=>2048]), $pem);
$issuer = new Issuer($store, $issuerOrigin, $pem, $resource);
$site = new AccountSite($store, $issuer);
$verifier = Issuer::encode(random_bytes(32));
$form = ['client_id'=>$client,'redirect_uri'=>$callback,'response_type'=>'code','scope'=>'mcp',
    'code_challenge_method'=>'S256','code_challenge'=>Issuer::encode(hash('sha256',$verifier,true)),
    'resource'=>$resource,'state'=>'one'];
$url = '/authorize?'.http_build_query($form);
$page = $site->handle(Request::create($url, cookies:['__Host-account'=>$login]))->getContent();
$f->check(str_contains($page,'Test peer') && str_contains($page,'value="chat"')
    && !str_contains($page,'value="devices"') && !str_contains($page,' checked'), 'Explicit scoped consent');
foreach ([['contacts'],['chat','devices'],['peer'],[]] as $choice) {
    $deny(fn () => $issuer->authorize($login,$form,$org,$choice));
}
$deny(fn () => $issuer->authorize($login,$form,$f->id('away'),['chat']));
