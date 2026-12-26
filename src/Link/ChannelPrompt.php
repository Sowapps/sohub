<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Link;

use Closure;

/**
 * An explicitly selected, text-only MCP channel on this host. The owning client checks
 * the publisher process again. A lost acknowledgement must never fall back to another writer.
 */
final readonly class ChannelPrompt implements GuardedPrompt, DeliveryReadiness
{
    private string $path;

    public function __construct(string $ledger, private string $contact, private string $instance,
        private Closure $eligible, private Closure $receiver, private bool $steering = false)
    {
        $this->path = $ledger.'/'.$contact.'.chan';
    }

    private function listener(): ?array
    {
        clearstatcache(true, $this->path);
        $stat = @lstat($this->path);
        if (!$stat || ($stat['mode'] & 0170077) !== 0140000 || $stat['uid'] !== posix_geteuid()) return null;
        return [$stat['dev'], $stat['ino']];
    }

    // Query the connected descriptor. A private path alone cannot identify its receiver.
    private function paired($peer): bool
    {
        $process = @proc_open(['python3', '-IB', __DIR__.'/../../scripts/dev/channel-peer.py'],
            [0=>['file','/dev/null','r'], 1=>['pipe','w'], 2=>['file','/dev/null','w'], 3=>$peer], $pipes);
        if (!is_resource($process)) return false;
        $identity = trim(stream_get_contents($pipes[1]));
        fclose($pipes[1]);
        return proc_close($process) === 0 && preg_match('/^([1-9][0-9]*) ([01])$/D', $identity, $match)
            && ($this->receiver)((int)$match[1], $match[2] === '1');
    }

    public function ready(?string $delivery = null, ?int $guideAt = null): bool
    {
        return $this->listener() !== null && ($this->eligible)($guideAt);
    }

    public function submitIfIdle(SubmissionRequest $request): Submission
    {
        if ($request->contact !== $this->contact || $request->instance !== $this->instance || $request->images
            || !in_array($request->channel, ['web', 'phone', 'peer'], true) || !$socket = $this->listener()) {
            return Submission::Deferred;
        }
        $notice = $request->channel === 'peer';
        $frame = ['contact'=>$this->contact, 'message'=>$request->message, 'deadline'=>$request->deadline];
        if ($notice) {
            if ($this->steering || !$request->peer || !$request->dialogue || $request->peer === $this->contact) return Submission::Deferred;
            // Only identifiers cross this boundary. The receiver constructs its own fixed notice.
            $frame += ['type'=>'peer', 'author'=>$request->peer, 'dialogue_id'=>$request->dialogue];
        } else {
            $text = $request->text;
            if ($request->parent) {
                $quote = "\n".json_encode(['quoted_message'=>$request->parent, 'excerpt'=>$request->excerpt],
                    JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
                if (strlen($text.$quote) <= 16384) $text .= $quote;
            }
            if (strlen($text)>16384) return Submission::Deferred;
            $frame['text'] = $text;
        }
        if (time() >= $request->deadline) return Submission::Deferred;
        $wire = json_encode($frame, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n";
        $peer = @stream_socket_client('unix://'.$this->path, timeout: 1);
        if (!$peer) return Submission::Deferred;
        try {
            if (!stream_set_timeout($peer, 2) || !$this->paired($peer) || !($this->eligible)($notice ? null : $request->guideAt)
                || $socket !== $this->listener() || time() >= $request->deadline) return Submission::Deferred;
            return @fwrite($peer, $wire) === strlen($wire) && @fgets($peer, 8) === "ok\n"
                ? Submission::Transmitted : Submission::Unknown;
        } finally {
            fclose($peer);
        }
    }
}
