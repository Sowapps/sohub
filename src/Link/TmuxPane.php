<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Link;

// Host side only. A matching snapshot is a local observation, never a
// GuardedPrompt. This class deliberately has no terminal input operation.
final readonly class TmuxPane implements SessionBinding
{
    private const string FORMAT = '#{pid}|#{session_id}|#{pane_id}|#{pane_pid}|#{pane_dead}|#{pane_in_mode}|#{synchronize-panes}|#{pane_current_command}';

    private function __construct(
        private string $socket,
        private string $pane,
        private string $binding,
    ) {}

    // The local host supplies both coordinates. Never bind to a name or to
    // whichever pane happens to be selected when a delivery arrives.
    // Only a driver resuming an existing link may pin a paused pane. Pinning alone grants neither input nor a live display.
    public static function pin(string $socket, string $pane, bool $paused = false): ?self
    {
        if (!str_starts_with($socket, '/') || !preg_match('/^%[0-9]+$/D', $pane)) {
            return null;
        }
        $binding = self::identity($socket, $pane, $paused);
        return is_string($binding) ? new self($socket, $pane, $binding) : null;
    }

    /** Return bounded text for the local client adapter. Never forward it to the hub. */
    public function snapshot(): ?string
    {
        if ($this->binding !== self::identity($this->socket, $this->pane)) {
            return null;
        }
        $screen = TmuxCommand::run($this->socket, ['capture-pane', '-p', '-t', $this->pane, '-S', '-0']);
        if ($screen === null || !mb_check_encoding($screen, 'UTF-8')
            || $this->binding !== self::identity($this->socket, $this->pane)) {
            return null;
        }
        return $screen;
    }

    // A user reading scrollback or temporarily synchronizing panes still
    // owns the same session. Neither state grants a writable prompt.
    public function canRegister(): bool
    {
        return $this->snapshot() !== null;
    }

    public function attached(): bool
    {
        return BindingProbe::confirm($this->owner(...)) === true;
    }

    /** One read for the full transcript probe. Do not retry a nested part on its own. */
    public function owner(): ?bool
    {
        $identity = self::identity($this->socket, $this->pane, true);
        return $identity === null ? null : $this->binding === $identity;
    }

    // Only the read-only tmux command can return an inconclusive observation.
    private static function identity(string $socket, string $pane, bool $allowPaused = false): string|false|null
    {
        clearstatcache(true, $socket);
        $stat = @lstat($socket);
        if (!$stat || ($stat['mode'] & 0170000) !== 0140000) {
            return false;
        }
        $raw = TmuxCommand::run($socket, ['display-message', '-p', '-t', $pane, self::FORMAT]);
        if ($raw === null) {
            return null;
        }
        $identity = rtrim($raw, "\n");
        if (!preg_match('/^[0-9]+\|\$[0-9]+\|(%[0-9]+)\|[0-9]+\|0\|([01])\|([01])\|[^|\r\n]+$/D', $identity, $match)
            || $match[1] !== $pane || (!$allowPaused && ($match[2] !== '0' || $match[3] !== '0'))) {
            return false;
        }
        $parts = explode('|', $identity);
        unset($parts[5], $parts[6]);
        $identity = implode('|', $parts);
        return $stat['dev'].'/'.$stat['ino'].'/'.$identity;
    }

    /** A separate, explicit local opt-in. The observer remains read-only. */
    public function editor(AgentClient $client, string $binary, bool $bashChild = false): TmuxEditor
    {
        return new TmuxEditor($this, $this->socket, $this->pane, $client, $binary, $bashChild);
    }

    public function current(string $socket, string $pane, bool $paused = false): bool
    {
        return $this->socket === $socket && $this->pane === $pane
            && $this->binding === self::identity($socket, $pane, $paused);
    }
}
