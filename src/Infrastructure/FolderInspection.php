<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Infrastructure;

use FilesystemIterator;
use Sowapps\SoHub\Application\FolderReader;

final readonly class FolderInspection implements FolderReader
{
    public function __construct(private string $root) {}

    public function inspect(string $kind, bool $includeCount): array
    {
        $allowed = match ($kind) {
            'documents'=>['md','txt','pdf'],
            'images'=>['jpg','jpeg','png','webp'],
        };
        if (realpath($this->root)!==$this->root || !is_dir($this->root)) {
            throw new \RuntimeException('Folder unavailable');
        }
        $lines=[];
        foreach (new FilesystemIterator($this->root) as $entry) {
            $name=$entry->getFilename();
            if ($name[0]==='.' || $entry->isLink() || !$entry->isFile()
                || !in_array(strtolower($entry->getExtension()),$allowed,true)
                || !preg_match('/^[^\p{C}]{1,255}$/uD',$name)) continue;
            $lines[]=$name;
            if (count($lines)>1000) throw new \RuntimeException('Listing limit reached');
        }
        sort($lines,SORT_STRING);
        if ($includeCount) array_unshift($lines,'Files: '.count($lines));
        return $lines;
    }
}
