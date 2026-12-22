<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Protocol;

final class Fault extends \RuntimeException
{
    public function __construct(
        public readonly string $reason,
        public readonly int $status,
        string $message,
        public readonly ?int $retryAfter = null,
    ) {
        parent::__construct($message);
    }

    public static function invalid(): self
    {
        return new self('invalid_input', 400, 'The input does not match the operation contract.');
    }

    public static function denied(): self
    {
        return new self('forbidden', 403, 'This operation is not permitted.');
    }

    public static function hidden(): self
    {
        return new self('not_found', 404, 'The requested resource is not available.');
    }

    public static function unavailable(): self
    {
        return new self('unavailable', 503, 'The service is temporarily unavailable.');
    }

    public function payload(): array
    {
        return ['error' => [
            'code' => $this->reason,
            'message' => $this->getMessage(),
            'retryable' => in_array($this->status, [429, 503], true),
        ]];
    }
}
