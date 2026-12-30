<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Link;

/** Split only UTF-8 text. Keep the original member ID on every fragment. */
final class IncomingPages
{
    public static function split(array $rows): array
    {
        $pages = [];
        $remaining = 0;
        foreach ($rows as $item) {
            $text = $item['text'];
            while ($text !== '') {
                if ($remaining < 4) {
                    $pages[] = [];
                    $remaining = 4096;
                }
                $piece = mb_strcut($text, 0, $remaining, 'UTF-8');
                $item['text'] = $piece;
                $pages[array_key_last($pages)][] = $item;
                $remaining -= strlen($piece);
                $text = substr($text, strlen($piece));
                // Typed answers accompany the first fragment only.
                unset($item['answers'], $item['in_reply_to']);
            }
        }
        return $pages;
    }
}
