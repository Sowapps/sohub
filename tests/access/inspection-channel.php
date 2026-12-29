<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Infrastructure\OutboundInspection;

/** A single outbound connection. Each side trusts only the other fixture certificate. */
function inspectionChannel(string $root, array $scope, bool $dropAfterRead=false, bool $allowHidden=false): array
{
    $dir = sys_get_temp_dir().'/inspection-'.bin2hex(random_bytes(12));
    if (!mkdir($dir, 0700)) throw new RuntimeException('Cannot prepare inspection fixture.');
    $mask = umask(0077);
    try {
        foreach (['hub','host'] as $name) {
            $key = openssl_pkey_new(['private_key_type'=>OPENSSL_KEYTYPE_EC, 'curve_name'=>'prime256v1']);
            $request = openssl_csr_new(['commonName'=>$name.'.test'], $key, ['digest_alg'=>'sha256']);
            $certificate = openssl_csr_sign($request, null, $key, 1, ['digest_alg'=>'sha256']);
            if (!openssl_x509_export_to_file($certificate, "$dir/$name.crt")
                || !openssl_pkey_export_to_file($key, "$dir/$name.key")) {
                throw new RuntimeException('Cannot prepare test identities.');
            }
        }
        $context = stream_context_create(['ssl'=>[
            'local_cert'=>"$dir/hub.crt", 'local_pk'=>"$dir/hub.key", 'cafile'=>"$dir/host.crt",
            'verify_peer'=>true, 'verify_peer_name'=>true, 'peer_name'=>'host.test',
        ]]);
        $listener = stream_socket_server('tls://127.0.0.1:0', $errno, $error,
            STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $context);
        if (!$listener) throw new RuntimeException('Inspection listener unavailable.');
        // A PHP test runner may already have database or listener sockets. Drop them all at exec.
        $fds = [['pipe','r'], ['file','/dev/null','w'], ['file','/dev/null','w']];
        foreach (glob('/proc/self/fd/*') as $path) {
            $fd = (int)basename($path);
            if ($fd > 2 && str_starts_with((string)@readlink($path), 'socket:')) $fds[$fd] = ['file','/dev/null','r'];
        }
        $env = getenv('LD_LIBRARY_PATH') ? ['LD_LIBRARY_PATH'=>getenv('LD_LIBRARY_PATH')] : [];
        $child = proc_open([PHP_BINARY, '-n', __DIR__.'/inspection-host.php'], $fds, $pipes, __DIR__, $env);
        if (!$child) throw new RuntimeException('Inspection host unavailable.');
        $start = json_encode([stream_socket_get_name($listener, false), $dir, $root, $scope, $dropAfterRead, $allowHidden], JSON_THROW_ON_ERROR);
        if (fwrite($pipes[0], $start) !== strlen($start)) throw new RuntimeException('Host setup failed.');
        fclose($pipes[0]);
        $stream = @stream_socket_accept($listener, 5);
        if (!$stream || !stream_set_timeout($stream, 5)) throw new RuntimeException('Inspection handshake failed.');
        $reader = new OutboundInspection($stream, $scope);
        $close = static function (bool $expectSuccess = true) use ($child, $stream, $dropAfterRead): void {
            if (is_resource($stream)) fclose($stream);
            $status = proc_close($child);
            if ($status !== ($dropAfterRead ? 4 : ($expectSuccess ? 0 : 3))) throw new RuntimeException("Unexpected inspection host exit $status.");
        };
        return [$reader, $close, $stream];
    } catch (Throwable $failure) {
        if (isset($pipes[0]) && is_resource($pipes[0])) fclose($pipes[0]);
        if (isset($stream) && is_resource($stream)) fclose($stream);
        if (isset($child) && is_resource($child)) proc_close($child);
        throw $failure;
    } finally {
        umask($mask);
        if (isset($listener) && is_resource($listener)) fclose($listener);
        foreach (['host.crt','host.key','hub.crt','hub.key'] as $file) {
            if (is_file("$dir/$file")) unlink("$dir/$file");
        }
        rmdir($dir);
    }
}
