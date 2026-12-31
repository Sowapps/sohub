<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Protocol;

use Symfony\Component\Uid\Uuid;

/** A display name is metadata only. The client never chooses a storage path. */
final class Document
{
    public const int LIMIT = 8388608;

    public static function metadata(string $name, int $size): void
    {
        if ($size<1 || $size>self::LIMIT || trim($name)==='' || strlen($name)>200
            || !mb_check_encoding($name,'UTF-8') || !preg_match('/\S/u',$name) || preg_match('~[\\\\/\p{C}\p{Zl}\p{Zp}]~u',$name)
            || in_array($name,['.','..'],true)) throw Fault::invalid();
    }

    public static function check(object $content): void
    {
        $items = $content->documents;
        if (!is_array($items) || !array_is_list($items) || !$items
            || count($items) + count($content->images ?? []) > 4) throw Fault::invalid();
        $seen = array_fill_keys(array_map('strtolower', $content->images ?? []), true);
        foreach ($items as $item) {
            if (!is_object($item) || !is_string($item->id ?? null) || strlen($item->id)!==36 || !Uuid::isValid($item->id)
                || strtolower($item->id)!==$item->id || isset($seen[$item->id]) || !is_string($item->name ?? null)
                || !is_int($item->size ?? null)) throw Fault::invalid();
            self::metadata($item->name, $item->size);
            $seen[strtolower($item->id)] = true;
        }
    }
}
