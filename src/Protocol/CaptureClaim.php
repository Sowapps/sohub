<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Protocol;

/** Optional live timing accompanies a single, independently authorized capture. */
final readonly class CaptureClaim
{
    public const array PERIODS = [1,2,5,10,20,30,60];

    public function __construct(
        public string $ticket,
        public ?int $period = null,
        public ?int $remainingMs = null,
    ) {
        if (($period === null) !== ($remainingMs === null) || ($period !== null && (
            !in_array($period,self::PERIODS,true) || str_starts_with($ticket,'auto/')
            || $remainingMs < 0 || $remainingMs > 30000))) {
            throw new \InvalidArgumentException('Invalid capture window.');
        }
    }

    public function window(): ?string
    {
        return $this->period === null ? null : $this->ticket.'/'.$this->period.'/'.$this->remainingMs;
    }

    /** A missing extension is the original protocol. A contradictory one discards only this frame. */
    public static function fromHeaders(string $ticket, array $headers): ?self
    {
        $fields = preg_grep('/^sohub-capture-window:/i',$headers);
        if (!$fields) return new self($ticket);
        if (count($fields)!==1 || !preg_match('~^sohub-capture-window:\s*([0-9a-f-]{36})/([1-9]\d?)/(0|[1-9]\d{0,4})$~iD',
            reset($fields),$match) || strtolower($match[1])!==$ticket) return null;
        try {
            return new self($ticket,(int)$match[2],(int)$match[3]);
        } catch (\InvalidArgumentException) {
            return null;
        }
    }
}
