<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\ApprovalFixture;

require_once __DIR__.'/Fixture.php';

function check(bool $ok, string $case): void
{
    if (!$ok) {
        throw new \RuntimeException("Failed approval fixture: ".$case);
    }
}

function alter(string $bytes): string
{
    $bytes[0] = $bytes[0] ^ "\x01";
    return $bytes;
}

$f = new Fixture();
$envelope = $f->envelope;
$response = $f->assertion($envelope);
check($response !== null, 'verified PC plan');
$verifier = new Verifier($f->pins, $envelope, new MemorySlot($envelope, $f->context));
check($verifier->checkOnce($response), 'matching approval');
check(!$verifier->checkOnce($response), 'replay');
echo "Verified one approval and refused replay.\n";

$blank = $f->sign(json_encode(['description'=>"\u{00a0}"] + $f->fields, JSON_THROW_ON_ERROR));
check(!$f->assertion($blank), 'blank display');
$json = json_encode($f->fields, JSON_THROW_ON_ERROR);
$other = new Fixture();
$invalid = [
    'signature' => alter($envelope),
    'changed bytes' => str_replace('Observe', 'Rewrite', $envelope),
    'unknown PC key' => $other->sign($json),
    'duplicate' => $f->sign('{"version":1,'.substr($json, 1)),
    'invalid UTF-8' => $f->sign(str_replace('Observe', "\xff", $json)),
    'oversize' => $f->sign(str_repeat(' ', 4096).$json),
];
foreach ([
    'version' => 2, 'pc' => 'different', 'credential' => 'none', 'action' => 'other',
    'nonce' => 'aaa', 'expires' => 1500, 'unknown' => 'GO',
    'description' => "a\u{202e}b", 'scope' => "a\0b", 'effects' => str_repeat('x', 513),
] as $name => $value) {
    $invalid[$name] = $f->sign(json_encode(array_replace($f->fields, [$name => $value]), JSON_THROW_ON_ERROR));
}
foreach ($invalid as $name => $bad) {
    check($f->assertion($bad) === null, 'phone refuses '.$name);
    $pc = new Verifier($f->pins, $bad, new MemorySlot($bad, $f->context));
    check(!$pc->checkOnce($response), 'PC refuses '.$name);
}
echo count($invalid)." invalid envelopes refused.\n";

// Even a correctly signed second plan with the same ID cannot replace the original bytes.
$changed = $f->sign(str_replace('Observe', 'Inspect', $json));
$badResponses = [
    'plain text' => ['text' => 'GO'],
    'extra field' => ['text' => 'GO'] + $response,
    'altered raw JSON' => ['clientDataJSON' => $response['clientDataJSON'].' '] + $response,
    'new bytes' => $f->assertion($changed),
    'plan ID' => ['planId' => 'other'] + $response,
    'credential' => ['credentialId' => 'other'] + $response,
    'signature' => ['signature' => alter($response['signature'])] + $response,
    'truncated signature' => ['signature' => ''] + $response,
    'signed counter' => ['authenticatorData' => substr($response['authenticatorData'], 0, -1)."\x01"] + $response,
    'wrong RP' => $f->assertion($envelope, rp: 'other.invalid'),
    'missing presence' => $f->assertion($envelope, flags: 4),
    'missing verification' => $f->assertion($envelope, flags: 1),
    'wrong type' => $f->assertion($envelope, ['type' => 'webauthn.create']),
    'web origin' => $f->assertion($envelope, ['origin' => 'https://example.invalid']),
    'other certificate' => $f->assertion($envelope, ['origin' => $other->pins->origin]),
    'cross origin' => $f->assertion($envelope, ['crossOrigin' => true]),
    'challenge' => $f->assertion($envelope, ['challenge' => 'other']),
];
foreach ($badResponses as $name => $bad) {
    $pc = new Verifier($f->pins, $envelope, new MemorySlot($envelope, $f->context));
    check(!$pc->checkOnce($bad), $name);
    check($pc->checkOnce($response), 'valid response still usable after '.$name);
}
$pc = new Verifier($f->pins, $envelope, new MemorySlot($changed, $f->context));
check(!$pc->checkOnce($response), 'different pending record');
$otherKey = new Pins(
    $f->pins->pcId, $f->pins->pcKey, $f->pins->credentialId, $other->pins->credentialKey,
    $f->pins->rpId, $f->pins->origin
);
$pc = new Verifier($otherKey, $envelope, new MemorySlot($envelope, $f->context));
check(!$pc->checkOnce($response), 'different credential key under the same ID');
echo count($badResponses)." invalid responses, a different pending record and another key refused.\n";

$contexts = [
    'expiry' => new LocalContext(1300, 10, true, 'fixture.observe', 'sample=123'),
    'elapsed' => new LocalContext(1010, 300, true, 'fixture.observe', 'sample=123'),
    'before creation' => new LocalContext(999, 10, true, 'fixture.observe', 'sample=123'),
    'negative elapsed' => new LocalContext(1010, -1, true, 'fixture.observe', 'sample=123'),
    'revoked' => new LocalContext(1010, 10, false, 'fixture.observe', 'sample=123'),
    'disabled' => new LocalContext(1010, 10, true, null, 'sample=123'),
    'changed action' => new LocalContext(1010, 10, true, 'other', 'sample=123'),
    'changed input' => new LocalContext(1010, 10, true, 'fixture.observe', 'sample=124'),
];
foreach ($contexts as $name => $context) {
    $pc = new Verifier($f->pins, $envelope, new MemorySlot($envelope, $context));
    check(!$pc->checkOnce($response), $name);
}
echo count($contexts)." invalid local contexts refused.\n";

require_once __DIR__.'/Concurrent.php';
race($f, $response);
