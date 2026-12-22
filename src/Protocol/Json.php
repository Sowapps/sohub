<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Protocol;

use JsonException;
use stdClass;

final class Json
{
    public const int MAX_BYTES = 131072;

    public static function object(string $body): stdClass
    {
        if (strlen($body) > self::MAX_BYTES) {
            throw new Fault('too_large', 413, 'Request body too large.');
        }

        try {
            $value = json_decode($body, false, 32, JSON_THROW_ON_ERROR);
            if (!$value instanceof stdClass) {
                throw Fault::invalid();
            }
            self::checkKeys($body);
            return $value;
        } catch (JsonException) {
            throw Fault::invalid();
        }
    }

    // json_decode checks the grammar, but silently keeps the last duplicate.
    // Scan the validated wire text and compare decoded names per object.
    private static function checkKeys(string $body): void
    {
        $objects = [];
        for ($i = 0, $length = strlen($body); $i < $length; ++$i) {
            if ($body[$i] === '{') {
                $objects[] = [];
            } elseif ($body[$i] === '}') {
                array_pop($objects);
            } elseif ($body[$i] === '"') {
                $start = $i;
                while ($body[++$i] !== '"') {
                    if ($body[$i] === '\\') {
                        ++$i;
                    }
                }
                $next = $i + 1;
                $next += strspn($body, " \t\r\n", $next);
                if (($body[$next] ?? '') !== ':') {
                    continue;
                }
                $name = json_decode(substr($body, $start, $i - $start + 1), flags: JSON_THROW_ON_ERROR);
                $depth = count($objects) - 1;
                if (isset($objects[$depth][$name])) {
                    throw Fault::invalid();
                }
                $objects[$depth][$name] = true;
            }
        }
    }
}
