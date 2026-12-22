<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Infrastructure\Backup;

$secret = sodium_crypto_secretstream_xchacha20poly1305_keygen();
$input = fopen('php://memory', 'w+b');
$sealed = fopen('php://memory', 'w+b');
$copy = fopen('php://memory', 'w+b');
$plain = random_bytes(190000);
fwrite($input, $plain);
rewind($input);
Backup::seal($input, $sealed, $secret);
Backup::open($sealed, $secret);
Backup::open($sealed, $secret, $copy);
rewind($copy);
$f->check(stream_get_contents($copy) === $plain, 'Encrypted backup round trip');
rewind($sealed);
$archive = stream_get_contents($sealed);
$other = sodium_crypto_secretstream_xchacha20poly1305_keygen();
foreach ([[$archive, $other], [substr($archive, 0, -1), $secret], [$archive."x", $secret], ['', $secret]] as [$bytes, $key]) {
    $stream = fopen('php://memory', 'w+b');
    fwrite($stream, $bytes);
    try {
        Backup::open($stream, $key);
        throw new LogicException('Invalid archive accepted.');
    } catch (RuntimeException) {
        $f->check(true, 'Invalid archive refused');
    }
    fclose($stream);
}
fclose($input);
fclose($sealed);
fclose($copy);
