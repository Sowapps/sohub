<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Protocol;

use InvalidArgumentException;

/** Negotiated content representation. A strategy never proves a read or a decision. */
final class ReceptionPolicy
{
    public const array KINDS = ['text', 'code', 'image', 'form_file'];
    public const array MODES = ['auto', 'inline', 'file', 'reference', 'refuse'];
    public const int MAX_BYTES = 8388608;

    public static function kind(string $text): string
    {
        // Only a whole fenced block is code. A discussion quoting code remains prose.
        $lines = explode("\n", trim($text));
        $fence = substr(array_shift($lines), 0, 3);
        if (!in_array($fence, ['```','~~~'], true) || array_pop($lines) !== $fence) return 'text';
        foreach ($lines as $line) {
            if (trim($line) === $fence) return 'text';
        }
        return 'code';
    }

    /** Absent code fields always inherit the corresponding effective text fields. */
    public static function defaults(): array
    {
        $defaults = [];
        foreach (['text'=>4096, 'image'=>2097152, 'form_file'=>self::MAX_BYTES] as $kind=>$bytes) {
            $defaults += [$kind=>'auto', $kind.'_limit'=>$bytes, $kind.'_large'=>'auto'];
        }
        return $defaults;
    }

    public static function schema(): array
    {
        $properties = [];
        foreach (self::KINDS as $kind) {
            $properties[$kind] = $properties[$kind.'_large'] = ['type'=>'string', 'enum'=>self::MODES];
            $properties[$kind.'_limit'] = ['type'=>'integer','minimum'=>0,'maximum'=>self::MAX_BYTES];
        }
        return ['type'=>'object','properties'=>$properties,'required'=>[],'additionalProperties'=>false];
    }

    public static function valid(array $settings): bool
    {
        $properties = self::schema()['properties'];
        foreach ($settings as $key=>$value) {
            if (!isset($properties[$key])) return false;
            if (str_ends_with($key, '_limit')) {
                if (!is_int($value) || $value < 0 || $value > self::MAX_BYTES) return false;
            } elseif (!in_array($value, self::MODES, true)) return false;
        }
        return true;
    }

    public static function choose(array $settings, string $kind, int $bytes, array $supported): string
    {
        return self::explain($settings, $kind, $bytes, $supported)['mode'];
    }

    /** Resolving a reference is explicit. Never return another reference in a loop. */
    public static function open(array $settings, string $kind, int $bytes, array $supported): string
    {
        $direct = array_values(array_diff($supported, ['reference']));
        $mode = self::explain($settings, $kind, $bytes, $direct);
        return $mode['requested'] === 'reference' ? ($direct[0] ?? 'refuse') : $mode['mode'];
    }

    /** The adapter orders its available modes, preserving native behavior in auto. */
    public static function explain(array $settings, string $kind, int $bytes, array $supported): array
    {
        if (!self::valid($settings) || !in_array($kind, self::KINDS, true) || $bytes < 0
            || $bytes > self::MAX_BYTES || array_diff($supported, array_slice(self::MODES, 1))) {
            throw new InvalidArgumentException('Invalid reception policy or content.');
        }
        $effective = $settings + self::defaults();
        $fallback = $kind === 'code' ? 'text' : $kind;
        $limit = $effective[$kind.'_limit'] ?? $effective[$fallback.'_limit'];
        $suffix = $bytes > $limit ? '_large' : '';
        $key = isset($effective[$kind.$suffix]) ? $kind.$suffix : $fallback.$suffix;
        $requested = $effective[$key];
        $mode = $requested === 'auto' ? ($supported[0] ?? 'refuse') :
            (in_array($requested, $supported, true) ? $requested : 'refuse');
        return compact('kind','bytes','limit','key','requested','mode','supported');
    }
}
