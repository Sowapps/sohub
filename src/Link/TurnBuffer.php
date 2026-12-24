<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Link;

use RuntimeException;

// Anonymous RAM belonging to one supervisor. A replacement child can resume
// reading. No command, credentials, or terminal write is restored from here.
final class TurnBuffer
{
    private const SLOT = 1048576;
    private int $sequence = 0;
    private array $state = [];

    public function __construct(private readonly mixed $stream, private readonly array $binding)
    {
        for ($slot = 0; $slot < 2; $slot++) {
            if (fseek($stream, $slot * self::SLOT) !== 0) throw new RuntimeException();
            $header = fread($stream, 72);
            if (strlen($header) !== 72) continue;
            [$seq, $size] = array_values(unpack('N2', substr($header, 0, 8)));
            if ($seq <= $this->sequence || !$size || $size > self::SLOT - 72) continue;
            $json = stream_get_contents($stream, $size);
            if (strlen($json) !== $size || hash('sha256', $seq.':'.$json) !== substr($header,8)) continue;
            [$owner, $data] = json_decode($json,true,32,JSON_THROW_ON_ERROR);
            if ($owner !== $binding || !is_array($data)) throw new RuntimeException('Different turn owner.');
            $this->sequence = $seq;
            $this->state = $data;
        }
    }

    public function read(): array
    {
        return $this->state;
    }

    public function save(array $data): void
    {
        if ($data === $this->state) return;
        $seq = $this->sequence + 1;
        $json = json_encode([$this->binding,$data], JSON_THROW_ON_ERROR);
        $frame = pack('NN',$seq,strlen($json)).hash('sha256',$seq.':'.$json).$json;
        if (strlen($frame) > self::SLOT || fseek($this->stream, ($seq % 2)*self::SLOT) !== 0
            || fwrite($this->stream,$frame) !== strlen($frame) || !fflush($this->stream)) {
            throw new RuntimeException('Incomplete turn checkpoint.');
        }
        $this->sequence = $seq;
        $this->state = $data;
    }
}
