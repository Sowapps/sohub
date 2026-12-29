<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Infrastructure;

use FilesystemIterator;
use Sowapps\SoHub\Application\FolderReader;

final readonly class FolderInspection implements FolderReader
{
    public function __construct(private string $root) {}

    public static function accepts(string $name, string $kind): bool
    {
        $allowed = match ($kind) {
            'documents'=>['md','txt','pdf'],
            'images'=>['jpg','jpeg','png','webp'],
            default=>[],
        };
        return preg_match('/^[^.\/\p{C}][^\/\p{C}]{0,254}$/uD',$name)===1
            && in_array(strtolower(pathinfo($name,PATHINFO_EXTENSION)),$allowed,true);
    }

    public function inspect(string $kind, bool $includeCount): array
    {
        if (realpath($this->root)!==$this->root || !is_dir($this->root)) {
            throw new \RuntimeException('Folder unavailable');
        }
        $lines=[];
        foreach (new FilesystemIterator($this->root) as $entry) {
            $name=$entry->getFilename();
            if (!self::accepts($name,$kind) || $entry->isLink() || !$entry->isFile()) continue;
            $lines[]=$name;
            if (count($lines)>1000) throw new \RuntimeException('Listing limit reached');
        }
        sort($lines,SORT_STRING);
        if ($includeCount) array_unshift($lines,'Files: '.count($lines));
        return $lines;
    }
}
