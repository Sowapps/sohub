<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Infrastructure;

final class AssistantPage
{
    // MCP repeats each body in structuredContent and escaped JSON text.
    // Leave room for metadata and another level of escaping. Never split an entry.
    private const int BODY_BUDGET = 131072;

    public static function count(array $bodies): int
    {
        $size = 0;
        foreach ($bodies as $index => $body) {
            $size += strlen(json_encode($body, JSON_THROW_ON_ERROR));
            if ($index && $size > self::BODY_BUDGET) return $index;
        }
        return count($bodies);
    }
}
