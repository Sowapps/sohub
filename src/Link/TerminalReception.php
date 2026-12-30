<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Link;

use Sowapps\SoHub\Protocol\ReceptionPolicy;

/** One snapshot for a whole dispatch. Capability order preserves the terminal's automatic mode. */
final readonly class TerminalReception
{
    // Leave room for base64 expansion, JSON metadata and escaping on the 128 KiB local control socket.
    public const int INLINE_FORM_LIMIT = 65536;

    public function __construct(private ?array $settings, private bool $paired, private bool $images,
        private bool $photoReader) {}

    public function available(): bool
    {
        return $this->settings !== null;
    }

    public function canReference(): bool
    {
        return $this->paired;
    }

    /** A dry run excludes the UUID prefix. Exact quoting, paths and queue room are checked at submission. */
    public function explain(string $kind, int $bytes, bool $inline = true): array
    {
        if (!$this->available()) throw new \RuntimeException('Unconfirmed reception settings.');
        $supported = match ($kind) {
            'image' => !$this->images ? [] : ($this->photoReader && $this->paired
                ? ['file','reference','inline'] : ['file']),
            'form_file' => !$this->paired ? [] : ($bytes <= self::INLINE_FORM_LIMIT
                ? ['file','inline','reference'] : ['file','reference']),
            default => [...($inline && $bytes <= AgentClient::BODY_LIMIT ? ['inline'] : []),
                ...($this->paired ? ['reference'] : []), 'file'],
        };
        return ReceptionPolicy::explain($this->settings, $kind, $bytes, $supported);
    }

    /** An explicit tool call may open a reference once. Never downgrade a forced representation. */
    public function open(string $kind, int $bytes): string
    {
        if (!$this->available() || !$this->paired) return 'refuse';
        $supported = match ($kind) {
            'image' => $this->photoReader ? ['inline','file'] : [],
            'form_file' => $this->explain($kind, $bytes)['supported'],
            default => ['inline','file'],
        };
        return ReceptionPolicy::open($this->settings, $kind, $bytes, $supported);
    }
}
