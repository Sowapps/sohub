<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Link;

use RuntimeException;
use Sowapps\SoHub\Protocol\Json;

// A private, per-contact socket. No selected target, credential or transcript on the wire.
final class LocalPublisher
{
    private readonly string $path;
    private $listener;
    private ?array $registration = null;

    public function __construct(string $ledger, private PublisherSession $session, private SessionPublisher $reply)
    {
        $this->path = $ledger.'/'.$session->contact.'.sock';
        if (strlen($this->path) >= 108 || !is_dir($ledger) || (fileperms($ledger) & 077) !== 0) {
            throw new RuntimeException('Use a short private ledger path.');
        }
        $mask = umask(0077);
        try {
            $this->listener = stream_socket_server('unix://'.$this->path);
        } finally {
            umask($mask);
        }
        if (!$this->listener) {
            throw new RuntimeException('Cannot open publishing socket.');
        }
    }

    /** An external workstation has no Forge supervisor profile. Share only the local process pin. */
    public function bindClient(array $process, string $client, string $file, bool $channel): void
    {
        [$pid, $start] = $process;
        $socket = lstat($this->path);
        $record = ['contact'=>$this->session->contact, 'client'=>$client,
            'pid'=>$pid, 'start'=>$start, 'thread'=>substr($file,-42,36),
            'socket'=>[$socket['dev'],$socket['ino']], 'channel'=>$channel];
        $line = json_encode($record, JSON_THROW_ON_ERROR);
        $mask = umask(0077);
        try {
            $file = fopen($this->path.'.route', 'xb');
        } finally {
            umask($mask);
        }
        if (!$file) throw new RuntimeException('Cannot bind the publisher.');
        try {
            $stat = fstat($file);
            $this->registration = [$stat['dev'], $stat['ino']];
            if (fwrite($file, $line) !== strlen($line)) throw new RuntimeException('Incomplete binding.');
        } finally {
            fclose($file);
        }
    }

    public function __destruct()
    {
        if ($this->registration) {
            $route = $this->path.'.route';
            clearstatcache(true, $route);
            $stat = @lstat($route);
            if ($stat && $this->registration === [$stat['dev'], $stat['ino']]) @unlink($route);
        }
        if (is_resource($this->listener)) {
            fclose($this->listener);
            @unlink($this->path);
        }
    }

    public function tick(): void
    {
        if (!$client = @stream_socket_accept($this->listener, 0)) {
            return;
        }
        try {
            stream_set_timeout($client, 0, 250000);
            $line = fgets($client, 65536);
            if (!$line || !str_ends_with($line, "\n") || !$this->session->observe()) {
                return;
            }
            $data = Json::object($line);
            if (($data->contact ?? null) !== $this->session->contact) {
                return;
            }
            if (isset($data->peer, $data->arguments) && count((array) $data) === 3
                && in_array($data->peer, ['list', 'send'], true)) {
                $result = $this->reply->peers($data->arguments, $data->peer === 'send');
                @fwrite($client, json_encode($result, JSON_THROW_ON_ERROR)."\n");
                return;
            }
            if (array_diff(array_keys((array) $data), ['contact', 'request_id', 'expires_at', 'text','form','reply'])
                || !isset($data->request_id, $data->expires_at, $data->text)) {
                return;
            }
            $id = $this->reply->publish($data->request_id, $data->expires_at, $data->text, $data->form ?? null, $data->reply ?? null);
            @fwrite($client, $id."\n");
        } catch (LinkThrottled $limit) {
            @fwrite($client,"wait ".$limit->seconds."\n");
            fwrite(STDERR,"Explicit publication throttled.\n");
        } catch (LinkUnavailable) {
            fwrite(STDERR,"Explicit publication transport unavailable.\n");
        } catch (\Throwable) {
            @fwrite($client,"stop\n");
            // Keep the rejection class observable without logging user data.
            fwrite(STDERR,"Explicit publication unconfirmed.\n");
        } finally {
            fclose($client);
        }
    }
}
