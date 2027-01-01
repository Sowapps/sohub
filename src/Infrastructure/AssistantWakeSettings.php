<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Infrastructure;

/** Shared by the subscription handler and the background sender. See docs/assistant.md. */
final readonly class AssistantWakeSettings
{
    public function __construct(
        public int $subscriptionSeconds,
        public int $verificationSeconds,
        public int $rotationSeconds,
        public int $callbackSeconds,
        public int $leaseSeconds,
        public int $maxAttempts,
        public int $retrySeconds,
    ) {
        // Keep the reservation longer than one call. Bound exponential backoff and SQL intervals.
        if (min((array) $this) < 1 || max((array) $this) > 86400 || $maxAttempts > 12
            || $leaseSeconds <= $callbackSeconds || $verificationSeconds > $subscriptionSeconds) {
            throw new \InvalidArgumentException('Invalid assistant wake policy');
        }
    }

    public static function load(): self
    {
        $raw = @file_get_contents(__DIR__.'/assistant-wake.json');
        return self::parse($raw === false ? '' : $raw);
    }

    public static function parse(string $raw): self
    {
        try {
            $fields = json_decode($raw, flags: JSON_THROW_ON_ERROR);
            if (!$fields instanceof \stdClass || array_filter((array) $fields,
                    static fn ($value,$name) => !is_string($name) || !is_int($value), ARRAY_FILTER_USE_BOTH)) {
                throw new \InvalidArgumentException('Expected named integer wake settings');
            }
            return new self(...(array) $fields);
        } catch (\JsonException|\Error $error) {
            // A broken optional wake configuration must not disable the inbox.
            throw new \InvalidArgumentException('Invalid assistant wake configuration', previous:$error);
        }
    }

    public function retryDelay(int $attempt): int
    {
        return $this->retrySeconds * (2 ** max(0, min($attempt, $this->maxAttempts) - 1));
    }
}
