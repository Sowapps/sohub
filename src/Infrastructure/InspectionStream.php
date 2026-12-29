<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Infrastructure;

use Sowapps\SoHub\Application\InspectionInterrupted;

/** One exchange over an already authenticated, dedicated TLS connection. */
final readonly class InspectionStream
{
    private int $until;
    private const int LIMIT = 1_100_000;

    public function __construct(private mixed $stream)
    {
        $this->until=hrtime(true)+10_000_000_000;
        if (!is_resource($stream) || empty(stream_get_meta_data($stream)['crypto'])) {
            throw new InspectionInterrupted();
        }
    }

    private function limit(): void
    {
        $remaining=intdiv($this->until-hrtime(true),1000);
        if (!is_resource($this->stream) || $remaining<=0 ||
            !stream_set_timeout($this->stream,intdiv($remaining,1_000_000),$remaining%1_000_000)) {
            throw new InspectionInterrupted();
        }
    }

    public function send(array $payload): void
    {
        $data=json_encode($payload,JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($data===false || strlen($data)>self::LIMIT) throw new InspectionInterrupted();
        $data=pack('N',strlen($data)).$data;
        while ($data!=='') {
            $this->limit();
            $sent=@fwrite($this->stream,$data);
            if (!$sent) throw new InspectionInterrupted();
            $data=substr($data,$sent);
        }
    }

    private function read(int $length): string
    {
        if ($length<1 || $length>self::LIMIT) throw new InspectionInterrupted();
        $data='';
        while (strlen($data)<$length) {
            $this->limit();
            $part=@fread($this->stream,min(16384,$length-strlen($data)));
            if ($part===false || $part==='') throw new InspectionInterrupted();
            $data.=$part;
        }
        return $data;
    }

    public function receive(): array
    {
        $size=unpack('N',$this->read(4))[1];
        $value=json_decode($this->read($size),false,5);
        if (!is_array($value)) throw new InspectionInterrupted();
        return $value;
    }
}
