<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Infrastructure;

use FilesystemIterator;
use Sowapps\SoHub\Application\HiddenFolderReader;

final readonly class FolderInspection implements HiddenFolderReader
{
    public function __construct(private string $root, private bool $allowHidden=false) {}

    public static function accepts(string $name, string $kind, bool $hidden=false): bool
    {
        $allowed = match ($kind) {
            'documents'=>['md','txt','pdf'],
            'images'=>['jpg','jpeg','png','webp'],
            default=>[],
        };
        return ($hidden || !str_starts_with($name,'.')) && preg_match('/^[^\/\p{C}]{1,255}$/uD',$name)===1
            && in_array(strtolower(pathinfo($name,PATHINFO_EXTENSION)),$allowed,true);
    }

    public function inspect(string $kind, bool $includeCount): array
    {
        return $this->names($kind,$includeCount,false);
    }

    public function inspectHidden(string $kind, bool $includeCount): array
    {
        if (!$this->allowHidden) throw new \RuntimeException('Hidden names unavailable');
        return $this->names($kind,$includeCount,true);
    }

    private function names(string $kind, bool $includeCount, bool $hidden): array
    {
        if (realpath($this->root)!==$this->root || !is_dir($this->root)) {
            throw new \RuntimeException('Folder unavailable');
        }
        $lines=[];
        foreach (new FilesystemIterator($this->root) as $entry) {
            $name=$entry->getFilename();
            if (!self::accepts($name,$kind,$hidden) || $entry->isLink() || !$entry->isFile()) continue;
            $lines[]=$name;
            if (count($lines)>1000) throw new \RuntimeException('Listing limit reached');
        }
        sort($lines,SORT_STRING);
        if ($includeCount) array_unshift($lines,'Files: '.count($lines));
        return $lines;
    }
}
