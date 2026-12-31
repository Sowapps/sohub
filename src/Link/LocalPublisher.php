<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Link;

use RuntimeException;
use Sowapps\SoHub\Protocol\Json;
use Sowapps\SoHub\Protocol\ReceptionPolicy;
use Symfony\Component\Uid\Uuid;

// A private, per-contact socket. No selected target, credential or transcript on the wire.
final class LocalPublisher
{
    private readonly string $path;
    private $listener;
    private ?array $registration = null;
    /** @var array<int,array{path:string,proof:array,until:int,size:int}> */
    private array $downloads = [];

    public function __construct(string $ledger, private PublisherSession $session, private SessionPublisher $reply,
        private ?IncomingMessageReader $incoming = null, private ?\Closure $reader = null,
        private ?\Closure $permissionEvidence = null)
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
        foreach ($this->downloads as $item) TransferDirectory::remove($item['path'], $item['proof']);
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

    // Keep an empty receipt beside the delivery ledger. A resumed listener
    // must remember the exact parent even after losing its local socket.
    private function marker(string $parent): string
    {
        return dirname($this->path).'/'.hash('sha256', $this->session->contact.'/'.$parent).'.plan';
    }

    public function automatic(callable $send): \Closure
    {
        return function (array $intent) use ($send): void {
            $parent = $intent['input']['in_reply_to'] ?? null;
            if (is_string($parent) && !isset($intent['input']['target']) && is_file($this->marker($parent))) return;
            $send($intent);
        };
    }

    private function validatePlan(\stdClass $data): void
    {
        if (!is_bool($data->caption ?? null) || !isset($data->form[0]->plan) || count($data->form)!==1
            || (property_exists($data,'reply') && !Uuid::isValid($data->reply))) {
            throw new RuntimeException('Invalid linked plan.');
        }
        if (!property_exists($data,'images')) return;
        if (!isset($data->reply) || !is_array($data->images) || !$data->images || count($data->images)>4) {
            throw new RuntimeException('Images need a parent.');
        }
        $seen = [];
        foreach ($data->images as $image) {
            if (!Uuid::isValid($image) || isset($seen[$image])) throw new RuntimeException('Invalid image reference.');
            $seen[$image] = true;
        }
    }

    // The relay owns these private, randomly named files across short-lived CLI calls.
    private function download(string $id, ?string $message): array
    {
        $supported = $message === null ? $this->reply instanceof FormFileReader
            : $this->reply instanceof DocumentReader && $this->session instanceof VerifiedPublisherSession;
        if (!$supported || strlen($id) !== 36
            || !Uuid::isValid($id) || strtolower($id) !== $id || count($this->downloads) >= 32) {
            throw new RuntimeException('File unavailable.');
        }
        ['name'=>$name,'media'=>$media,'digest'=>$digest,'bytes'=>$bytes] = $message === null
            ? $this->reply->formFile($id) : $this->reply->document($id, $message);
        // A transfer can span a revocation. Check again before creating any temporary copy.
        if ($message !== null) $this->session->verifyContact();
        $size = strlen($bytes);
        if (!$this->session->observe() || !$size || $size > 8388608
            || array_sum(array_column($this->downloads, 'size')) + $size > 67108864
            || !hash_equals(hash('sha256', $bytes), $digest)) {
            throw new RuntimeException('File transfer refused.');
        }
        $mode = $this->incoming instanceof ReceptionTarget
            ? $this->incoming->reception()->open('form_file', $size) : 'file';
        $metadata = compact('id','name','media','digest','size');
        if ($mode === 'inline') return $metadata + ['data'=>base64_encode($bytes)];
        if ($mode !== 'file') throw new RuntimeException('Attachment refused.');
        $directory = TransferDirectory::resolve(dirname($this->path), $this->session->contact);
        $stored = $directory?->store('bin', $bytes);
        if (!$stored) throw new RuntimeException('No private file available.');
        [$path, $proof] = $stored;
        $until = time() + 600;
        $this->downloads[] = compact('path','proof','until','size');
        return $metadata + compact('path','until');
    }

    public function tick(): void
    {
        foreach ($this->downloads as $i=>$item) {
            if ($item['until'] <= time()) {
                TransferDirectory::remove($item['path'], $item['proof']);
                unset($this->downloads[$i]);
            }
        }
        if (!$client = @stream_socket_accept($this->listener, 0)) {
            return;
        }
        try {
            stream_set_timeout($client, 0, 250000);
            $line = fgets($client, 65536);
            if (!$line || !str_ends_with($line, "\n")) {
                return;
            }
            $data = Json::object($line);
            if (($data->contact ?? null) !== $this->session->contact || !$this->session->observe()) {
                if (isset($data->message_id)) @fwrite($client,"stop\n");
                return;
            }
            if (property_exists($data,'permission')) {
                if ($data->permission !== 'latest' || count((array)$data) !== 3 || !$this->permissionEvidence
                    || !is_array($data->process ?? null) || !$this->reader || !LocalPeer::paired($client,$this->reader)
                    || !$this->incoming?->pairedReader($data->process)
                    || !$this->session instanceof VerifiedPublisherSession) return;
                $latest = ($this->permissionEvidence)();
                $this->session->verifyContact();
                if ($this->session->observe() && $this->incoming->pairedReader($data->process)) {
                    @fwrite($client, json_encode(['permission'=>$latest], JSON_THROW_ON_ERROR)."\n");
                }
                return;
            }
            if (isset($data->reception, $data->bytes, $data->process) && $this->incoming instanceof ReceptionTarget) {
                if (count((array)$data) !== 4 || !is_array($data->process) || !$this->reader
                    || !LocalPeer::paired($client,$this->reader) || !$this->incoming->pairedReader($data->process)
                    || !in_array($data->reception, ReceptionPolicy::KINDS, true) || !is_int($data->bytes)) return;
                $result = $this->incoming->reception()->explain($data->reception, $data->bytes);
                if ($this->session->observe() && $this->incoming->pairedReader($data->process)) {
                    @fwrite($client, json_encode($result, JSON_THROW_ON_ERROR)."\n");
                }
                return;
            }
            if (isset($data->capture_request, $data->process) && $this->reply instanceof SavedCaptureReader) {
                if (count((array)$data) !== 4 || !property_exists($data,'image_id') || !is_array($data->process)
                    || !$this->reader || !LocalPeer::paired($client,$this->reader)
                    || !$this->incoming?->pairedReader($data->process)) return;
                $step = $this->reply->savedCapture($data->capture_request, $data->image_id);
                if ($this->session->observe() && $this->incoming->pairedReader($data->process)) {
                    $body = json_encode($step, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)."\n";
                    @fwrite($client,$body);
                }
                return;
            }
            $structured = ($data->structured ?? false) === true && ($data->page ?? null) === 1;
            $references = ($data->references ?? false) === true && isset($data->page);
            if (isset($data->message_id, $data->process) && count((array) $data) === 4 + $structured + $references && $this->incoming) {
                $id = $data->message_id;
                if (!is_string($id) || !Uuid::isValid($id) || (string)Uuid::fromString($id) !== $id
                    || !is_array($data->process) || !$this->reader || !LocalPeer::paired($client, $this->reader)) {
                    @fwrite($client,"stop\n");
                    return;
                }
                if (isset($data->image_id)) {
                    $image = $data->image_id;
                    if (!is_string($image) || !Uuid::isValid($image) || (string)Uuid::fromString($image) !== $image) return;
                    $photo = $this->incoming->photo($data->contact, $id, $data->process, $image);
                    if ($photo && $this->session->observe()) {
                        stream_set_timeout($client, 2);
                        @fwrite($client, json_encode($photo, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)."\n");
                    }
                    return;
                }
                $page = $data->page ?? null;
                if (!is_int($page)) return;
                $accepted = $this->incoming->readMessage($data->contact, $id, $data->process, $page,
                    function (array $messages, int $pages) use ($client, $id, $page, $structured, $references): bool {
                        // Older local readers require exactly id, text and images on each row.
                        if (!$structured) unset($messages[0]['answers'], $messages[0]['in_reply_to']);
                        if (!$references) foreach (array_keys($messages) as $index) unset($messages[$index]['reply_context']);
                        $body = json_encode(compact('id', 'page', 'pages', 'messages'), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)."\n";
                        if (!$this->session->observe() || @fwrite($client, $body) !== strlen($body)) return false;
                        // The caller must parse the complete response and recheck its process before acknowledging.
                        stream_set_timeout($client, 2);
                        return @fgets($client, 42) === $id.'/'.$page."\n" && $this->session->observe();
                    });
                if (!$accepted) @fwrite($client,"stop\n");
                return;
            }
            if (isset($data->form_file)) {
                $bound = $this->incoming instanceof ReceptionTarget;
                if ($bound && (!$this->reader || !is_array($data->process ?? null)
                    || !LocalPeer::paired($client,$this->reader) || !$this->incoming->pairedReader($data->process))) return;
                $message = $data->document_message ?? null;
                if ($message !== null && (!is_string($message) || !Uuid::isValid($message)
                    || (string) Uuid::fromString($message) !== $message)) return;
                if (count((array)$data) !== ($bound ? 3 : 2) + (int)($message !== null)) return;
                $result = $this->download($data->form_file, $message);
                if ($this->session->observe() && (!$bound || $this->incoming->pairedReader($data->process))) {
                    @fwrite($client, json_encode($result, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)."\n");
                }
                return;
            }
            if (isset($data->resolve) && count((array) $data) === 2) {
                $result = $this->reply->resolve($data->resolve);
                @fwrite($client, json_encode($result, JSON_THROW_ON_ERROR)."\n");
                return;
            }
            if (isset($data->peer, $data->arguments) && count((array) $data) === 3
                && in_array($data->peer, ['list', 'send'], true)) {
                $result = $this->reply->peers($data->arguments, $data->peer === 'send');
                @fwrite($client, json_encode($result, JSON_THROW_ON_ERROR)."\n");
                return;
            }
            if ($this->reply instanceof TaskPublisher && isset($data->task,$data->arguments)
                && count((array) $data) === 3 && in_array($data->task,['declare','tasks','task-update'],true)) {
                $result = $this->reply->task($data->task,$data->arguments);
                @fwrite($client,json_encode($result,JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)."\n");
                return;
            }
            if ($this->reply instanceof ReactionPublisher && isset($data->reaction, $data->arguments)
                && count((array) $data) === 3 && in_array($data->reaction, ['reactions', 'react'], true)) {
                $result = $this->reply->reactions($data->arguments, $data->reaction === 'react');
                if ($this->session->observe()) {
                    @fwrite($client, json_encode($result, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)."\n");
                }
                return;
            }
            if (property_exists($data, 'tree')) {
                if (!$this->reply instanceof TreePublisher || !$data->tree instanceof \stdClass
                    || array_diff(array_keys((array)$data), ['contact','request_id','expires_at','text','reply','tree'])
                    || !isset($data->request_id,$data->expires_at,$data->text)
                    || (property_exists($data,'reply') && (!is_string($data->reply) || !Uuid::isValid($data->reply)))) return;
                $id = $this->reply->publishTree($data->request_id,$data->expires_at,$data->text,$data->tree,$data->reply ?? null);
                @fwrite($client, $id."\n");
                return;
            }
            $report = property_exists($data, 'operation');
            $fields = $report ? ['operation'] : ['form','caption','images','actions'];
            if (array_diff(array_keys((array) $data), ['contact','request_id','expires_at','text','reply',...$fields])
                || ($report && (!$data->operation instanceof \stdClass || (property_exists($data, 'reply')
                    && (!is_string($data->reply) || !Uuid::isValid($data->reply)))))
                || !isset($data->request_id, $data->expires_at, $data->text)) {
                return;
            }
            if (property_exists($data,'caption') || property_exists($data,'images') || isset($data->form,$data->reply)) {
                $this->validatePlan($data);
            }
            $id = $this->reply->publish($data->request_id, $data->expires_at, $data->text,
                $data->form ?? null, $data->reply ?? null, $data->caption ?? null, $data->images ?? [],
                $data->actions ?? null, $data->operation ?? null);
            if (isset($data->caption,$data->reply)) {
                if (!Uuid::isValid($id)) throw new RuntimeException('Unconfirmed plan.');
                $path = $this->marker($data->reply);
                $file = @fopen($path,'xb');
                if ($file) fclose($file);
                elseif (!is_file($path)) throw new RuntimeException('Cannot record plan receipt.');
            }
            @fwrite($client, $id."\n");
        } catch (LinkThrottled $limit) {
            @fwrite($client,"wait ".$limit->seconds."\n");
            fwrite(STDERR,"Explicit publication throttled.\n");
        } catch (LinkUnavailable) {
            // An empty response tells a newer reader to retry without quotes or typed answers.
            if (isset($data->message_id)) {
                @fwrite($client,"stop\n");
                fwrite(STDERR,"Incoming message transport unavailable.\n");
                return;
            }
            fwrite(STDERR,"Explicit publication transport unavailable.\n");
        } catch (\Throwable) {
            @fwrite($client,"stop\n");
            // Keep the rejection class observable without logging user data.
            fwrite(STDERR, match (true) {
                isset($data->permission) => "Permission evidence unavailable.\n",
                isset($data->capture_request) => "Saved capture unavailable.\n",
                isset($data->message_id) => "Incoming message unavailable.\n",
                isset($data->document_message) => "Chat document unavailable.\n",
                isset($data->form_file) => "Form attachment unavailable.\n",
                default => "Explicit publication unconfirmed.\n",
            });
        } finally {
            fclose($client);
        }
    }
}
