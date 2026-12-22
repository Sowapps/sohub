<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Application;

final readonly class Outcome
{
    public function __construct(
        public array $result,
        public ?string $requestId = null,
        public bool $created = false,
    ) {}

    public function payload(): array
    {
        $body = ['result' => $this->result];
        if ($this->requestId !== null) {
            $body['request_id'] = $this->requestId;
        }
        return $body;
    }
}
