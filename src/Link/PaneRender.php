<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Link;

/** One child, no shell, files or frame in argv. Advance from the normal relay loop. */
final class PaneRender
{
    public const int DEFAULT_MS = 2000;
    private mixed $process = null;
    private array $pipes = [];
    private string $output = '';
    private int $deadline;
    private string $remaining;
    private bool $probe;

    public function __construct(?string $grid, int $timeoutMs = self::DEFAULT_MS)
    {
        $command = ['python3','-IB',dirname(__DIR__,2).'/scripts/snapshot.py'];
        $this->probe = $grid === null;
        if ($this->probe) $command[] = '--check';
        $this->remaining = $grid ?? '';
        if ($timeoutMs < 1 || $timeoutMs > 8000) throw new \InvalidArgumentException('Invalid renderer timeout.');
        $this->deadline = hrtime(true) + $timeoutMs*1_000_000;
        $this->process = proc_open($command, [['pipe','r'],['pipe','w'],['file','/dev/null','w']],
            $this->pipes, null, ['PATH'=>'/usr/local/bin:/usr/bin:/bin','LANG'=>'C.UTF-8']);
        if (!is_resource($this->process)) throw new \RuntimeException('start');
        if (!stream_set_blocking($this->pipes[0],false) || !stream_set_blocking($this->pipes[1],false)) {
            throw new \RuntimeException('pipes');
        }
    }

    /** Null while pending, empty string for a successful probe, PNG bytes for a picture. */
    public function poll(): ?string
    {
        $slice = hrtime(true)+4_000_000;
        do {
            $result = $this->advance();
            if ($result !== null) return $result;
            $read = [$this->pipes[1]];
            $write = $this->remaining === '' ? [] : [$this->pipes[0]];
            $except = [];
            $budget = intdiv($slice-hrtime(true),1000);
        } while ($budget>0 && @stream_select($read,$write,$except,0,$budget)>0);
        return null;
    }

    private function advance(): ?string
    {
        if (is_resource($this->pipes[0])) {
            if ($this->remaining !== '') {
                $n = @fwrite($this->pipes[0],$this->remaining);
                if ($n === false) throw new \RuntimeException('input');
                $this->remaining = substr($this->remaining,$n);
            }
            if ($this->remaining === '') fclose($this->pipes[0]);
        }
        // Drain all bytes already available. A large frame must not spend an
        // entire poll interval waiting for each pipe buffer.
        $part = stream_get_contents($this->pipes[1],1048577-strlen($this->output));
        if ($part === false || strlen($this->output)+strlen($part)>1048576) throw new \RuntimeException('output');
        $this->output .= $part;
        $status = proc_get_status($this->process);
        if (hrtime(true)>=$this->deadline) throw new \RuntimeException('timeout');
        if (!$status['running'] && feof($this->pipes[1])) {
            if ($status['exitcode']!==0 || $this->remaining!=='' ||
                ($this->probe ? $this->output!=='' : !str_starts_with($this->output,"\x89PNG\r\n\x1a\n"))) {
                throw new \RuntimeException('renderer');
            }
            return $this->output;
        }
        return null;
    }

    public function __destruct()
    {
        foreach ($this->pipes as $pipe) if (is_resource($pipe)) fclose($pipe);
        if (is_resource($this->process)) {
            if (proc_get_status($this->process)['running']) proc_terminate($this->process,9);
            proc_close($this->process);
        }
    }
}
