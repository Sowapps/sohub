<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Infrastructure;

use Sowapps\SoHub\Application\{SharedText, TextReader};

/** One local, operator-published tree. No caller path chooses its root. */
final readonly class LocalTextReader implements TextReader
{
    public function __construct(private string $profile, private string $host, private string $definition,
        private string $inspectionRoot, private string $folder) {}

    public static function configured(): ?self
    {
        if (!getenv('SOHUB_SHARED_TEXT_FOLDER') || !getenv('SOHUB_INSPECTION_ROOT')
            || !getenv('SOHUB_INSPECTION_PROFILE') || !getenv('SOHUB_INSPECTION_HOST')
            || !getenv('SOHUB_INSPECTION_DEFINITION')) return null;
        return new self((string)getenv('SOHUB_INSPECTION_PROFILE'),(string)getenv('SOHUB_INSPECTION_HOST'),
            (string)getenv('SOHUB_INSPECTION_DEFINITION'),(string)getenv('SOHUB_INSPECTION_ROOT'),
            (string)getenv('SOHUB_SHARED_TEXT_FOLDER'));
    }

    private static function identity(array $stat): array
    {
        return array_intersect_key($stat,array_flip(['dev','ino','mode','uid','gid','nlink','size','mtime','ctime']));
    }

    // Fail closed on a renamed ancestor, symlink, hard link, writable shared tree or special file.
    private function snapshot(string $file): ?array
    {
        clearstatcache(true);
        $chain = [];
        $name = '';
        foreach (explode('/',substr($file,1)) as $part) {
            if ($part==='' || $part[0]==='.') return null;
            $name .= '/'.$part;
            $stat = @lstat($name);
            if (!$stat) return null;
            $regular = $name===$file;
            if (($stat['mode'] & 0170000)!==($regular ? 0100000 : 0040000)) return null;
            // A sticky system parent such as /tmp may contain a private fixture root.
            if (($stat['mode'] & 0022) && !($name==='/tmp' && ($stat['mode'] & 01000)
                && str_starts_with($this->inspectionRoot,$name.'/'))) return null;
            if ($regular && ($stat['nlink']!==1 || $stat['size']>SharedText::LIMIT)) return null;
            if (isset($chain[$this->folder]) && $stat['dev']!==$chain[$this->folder]['dev']) return null;
            $chain[$name] = $regular ? self::identity($stat) : array_intersect_key($stat,array_flip(['dev','ino','mode','uid','gid']));
        }
        return $chain;
    }

    public function read(string $profile, string $host, string $definition, string $relative): ?string
    {
        if (!$this->profile || !$this->host || !$this->definition
            || [$profile,$host,$definition]!==[$this->profile,$this->host,$this->definition]
            || !str_starts_with($this->inspectionRoot,'/') || $this->inspectionRoot==='/'
            || ($this->folder!==$this->inspectionRoot && !str_starts_with($this->folder,$this->inspectionRoot.'/'))
            || !SharedText::permitted($relative)) return null;
        $file = $this->folder.'/'.$relative;
        $before = $this->snapshot($file);
        if (!$before || !isset($before[$this->folder],$before[$this->inspectionRoot])) return null;
        // Nonblocking open prevents a pipe swapped in after lstat from stalling a worker.
        $stream = @fopen($file,'rbn');
        if (!$stream) return null;
        try {
            $opened = fstat($stream);
            if (!$opened || self::identity($opened)!==$before[$file] || $this->snapshot($file)!==$before) return null;
            $text = stream_get_contents($stream,SharedText::LIMIT+1);
            $after = fstat($stream);
            if ($text===false || strlen($text)!==$opened['size'] || !$after
                || self::identity($after)!==$before[$file] || $this->snapshot($file)!==$before) return null;
            return $text;
        } finally {
            fclose($stream);
        }
    }
}
