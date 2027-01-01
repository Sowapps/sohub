<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Link;

use InvalidArgumentException;

// Direct by default. A client started from a Bash shell requires an explicit host opt-in.
final readonly class TmuxEditor
{
    private string $process;
    private string $executable;
    private mixed $lease;

    public function __construct(
        public TmuxPane $target,
        private string $socket,
        private string $pane,
        public AgentClient $client,
        string $binary,
        private bool $bashChild = false,
    ) {
        $this->executable = realpath($binary) ?: '';
        if (!str_starts_with($binary, '/') || !is_executable($this->executable)
            || !$target->current($socket, $pane, true) || !($identity = $this->foreground())) {
            throw new InvalidArgumentException('Expected a pinned foreground agent.');
        }
        // A Linux proc directory is specific to this process lifetime. Competing
        // links cannot race even if they use different ledger directories.
        [$pid] = explode('/', $identity);
        $this->lease = @fopen('/proc/'.$pid, 'r');
        if (!$this->lease || !flock($this->lease, LOCK_EX | LOCK_NB) || $identity !== $this->foreground()) {
            throw new InvalidArgumentException('Cannot claim the agent process.');
        }
        $this->process = $identity;
    }

    private function foreground(): string|false|null
    {
        $raw = TmuxCommand::run($this->socket, ['display-message', '-p', '-t', $this->pane, '#{pane_pid}']);
        if ($raw === null) return null;
        $pid = trim($raw);
        if (!ctype_digit($pid)) {
            return false;
        }
        $leader = $pid;
        $fields = $this->stat($leader);
        if ($this->bashChild) {
            if (!$fields || $fields[1] !== '(bash)'
                || @readlink('/proc/'.$leader.'/exe') !== realpath('/bin/bash')
                || $fields[4] !== $leader || $fields[5] !== $leader || $fields[7] === $leader
                || !ctype_digit($fields[7])) {
                return false;
            }
            $pid = $fields[7];
            $child = $this->stat($pid);
            if (!$child || $child[3] !== $leader || $child[6] !== $fields[6]) {
                return false;
            }
            $fields = $child;
        }
        // Linux stat columns 5, 6, 8 and 22 are group, session, foreground group and start time.
        if (!$fields || $fields[1] !== '('.$this->client->value.')'
            || $fields[4] !== $pid || $fields[5] !== $leader || $fields[7] !== $pid
            || @readlink('/proc/'.$pid.'/exe') !== $this->executable) {
            return false;
        }
        return $pid.'/'.$fields[21].'/'.$leader;
    }

    private function stat(string $pid): ?array
    {
        $stat = @file_get_contents('/proc/'.$pid.'/stat');
        $fields = $stat ? explode(' ', $stat) : [];
        return isset($fields[21]) && in_array($fields[2], ['S', 'R', 'D'], true) ? $fields : null;
    }

    public function literal(SubmissionRequest $request, bool $introduce = false): ?string
    {
        if ($request->channel === 'peer') {
            if (!$request->peer || !$request->dialogue || strpbrk($request->text, "'\r\n") !== false) return null;
            return $this->bashChild ? ": '".$request->text."'" : $request->text;
        }
        $literal = $this->client->literal($request);
        if ($literal !== null && $this->bashChild) {
            // Retain a single quoted no-op argument even if Bash regains the terminal.
            $line = self::bashLine($request->message, $request->text);
            $literal = AgentClient::context($line, $request, true);
        }
        return $literal !== null && $introduce
            ? self::introduce($literal, $this->bashChild, (string)getenv('SOHUB_AGENT_GUIDE')) : $literal;
    }

    // Trusted host metadata stays outside the user's text. Never truncate a message for the hint.
    public static function introduce(string $literal, bool $bash, string $guide): string
    {
        if (!preg_match('~^/(?:[A-Za-z0-9._-]+/)*docs/agent[.]md$~D', $guide)) return $literal;
        $hint = ' [Mobile via SoHub. Final reply automatic. Read '.$guide.']';
        if (strlen($literal.$hint) > 1024) return $literal;
        return $bash ? substr($literal,0,-1).$hint."'" : $literal.$hint;
    }

    public static function bashLine(string $id, string $body): string
    {
        $text = json_encode($body, JSON_HEX_APOS | JSON_UNESCAPED_UNICODE
            | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        return ": '[SoHub ".$id."] ".$text."'";
    }

    public function current(): bool
    {
        return $this->target->current($this->socket, $this->pane) && $this->foreground() === $this->process;
    }

    /** Require the configured channel server to be a direct child of the pinned foreground client. */
    public function ownsChannel(int $pid, bool $sameInterpreter): bool
    {
        if (!$sameInterpreter || !$this->current() || $this->client !== AgentClient::Claude) return false;
        $fields = $this->stat((string)$pid);
        $args = explode("\0", (string)@file_get_contents("/proc/$pid/cmdline"));
        return $fields && $fields[3] === explode('/', $this->process)[0]
            && count($args) === 4 && $args[1] === '-IB' && $args[3] === ''
            && $args[2] === dirname(__DIR__, 2).'/scripts/dev/channel.py';
    }

    /** Only for a local, private publisher. The identifier must include the process start time. */
    public function publisherProcess(): array
    {
        // Identity only: a resumed link binds its publisher while the owner reads history.
        $verified = BindingProbe::confirm($this->owner(...));
        if ($verified === null) throw new BindingUnavailable('Foreground client unavailable.');
        if (!$verified) throw new InvalidArgumentException('No foreground client.');
        [$pid, $started] = explode('/', $this->process);
        return [(int)$pid, $started];
    }

    private function owner(): ?bool
    {
        $owner = $this->target->owner();
        if ($owner !== true) return $owner;
        $foreground = $this->foreground();
        return $foreground === null ? null : $foreground === $this->process;
    }

    public function owns(string $file, string $thread): ?bool
    {
        $owner = $this->owner();
        if ($owner !== true) return $owner;
        [$pid, $started] = explode('/', $this->process);
        if ($this->client === AgentClient::Claude) {
            $root = dirname($file, 3);
            $record = $root.'/sessions/'.$pid.'.json';
            if (basename(dirname($file, 2)) !== 'projects' || basename($file) !== $thread.'.jsonl'
                || realpath($record) !== $record || !is_file($record)) {
                return false;
            }
            $raw = @file_get_contents($record, false, null, 0, 65536);
            if ($raw === false || $raw === '') return null;
            $data = json_decode($raw, true);
            return ($data['sessionId'] ?? null) === $thread && ($data['pid'] ?? null) === (int) $pid
                && ($data['procStart'] ?? null) === $started;
        }
        $logs = [];
        foreach (glob('/proc/'.$pid.'/fd/*') ?: [] as $fd) {
            $path = @readlink($fd);
            if ($path && str_starts_with(basename($path), 'rollout-') && str_ends_with($path, '.jsonl')) {
                $logs[$path] = true;
            }
        }
        return CodexLogs::observe($file, $thread, array_keys($logs));
    }

    public function matches(?string $draft = null, bool $guiding = false, array $queue = []): bool
    {
        $sample = $this->frame($columns);
        return $sample && $this->client->matches(...[...$sample,$draft,$guiding,$queue,null,$columns]) && $this->current();
    }

    /** @return array{string,int,int}|null */
    public function frame(?int &$columns = null): ?array
    {
        return $this->capture(false, $columns);
    }

    /** The authorization to inspect the live grid is independent of permission to send keys. */
    public function readable(): bool
    {
        return $this->target->current($this->socket, $this->pane, true) && $this->foreground() === $this->process;
    }

    public function liveFrame(?int &$columns = null): ?array
    {
        return $this->capture(true, $columns);
    }

    private function capture(bool $readOnly, ?int &$columns): ?array
    {
        $valid = $readOnly ? $this->readable(...) : $this->current(...);
        if (!$valid()) return null;
        $frame = TmuxCommand::run($this->socket, [
            'display-message', '-p', '-t', $this->pane, '#{cursor_x} #{cursor_y} #{pane_width}', ';',
            'capture-pane', '-p', '-e', '-t', $this->pane,
        ]);
        if ($frame === null || !mb_check_encoding($frame, 'UTF-8')
            || !preg_match('/^(\d+) (\d+) (\d+)\n/', $frame, $cursor) || !$valid()) {
            return null;
        }
        $columns = (int) $cursor[3];
        return [substr($frame, strlen($cursor[0])), (int) $cursor[1], (int) $cursor[2]];
    }

    // A tall paste can push the active turn and queue header off-screen.
    // Leave room for wrapping and the native footer before touching the editor.
    public function room(int $width, array $queue): bool
    {
        $frame = $this->frame($columns);
        if (!$frame || $columns < 40) {
            return false;
        }
        [$screen, , $y] = $frame;
        $rows = explode("\n", preg_replace('/\x1b\[[0-9;:]*m/', '', $screen));
        $end = CodexQueue::boundary($rows, $y - 1, $queue);
        if ($end === null) {
            return false;
        }
        $reserve = (int) ceil($width / ($columns - 12)) + 2;
        for ($i = $end - 1; $i >= max($reserve, $end - 5); --$i) {
            if (str_contains($rows[$i], 'esc to interrupt')) {
                return true;
            }
        }
        return false;
    }

    // Native Codex may render a queued input before persisting its user event.
    // This is transport evidence only. A reply still requires the exact log event.
    public function queued(string $literal): bool
    {
        $sample = $this->frame();
        return $sample && $this->client === AgentClient::Codex
            && $this->client->matches(...[...$sample, null, true, [], $literal]) && $this->current();
    }

    /** Text typed at the computer and not sent, with a certain screen only. */
    public function draft(): ?string
    {
        $sample = $this->frame();
        $text = $sample ? $this->client->draft(...$sample) : null;
        // A paste of ours that was never submitted is not the operator's. Its own withdrawal handles it.
        return $text !== null && !str_contains($text, '[SoHub ') && $this->current() ? $sample[1].' '.$sample[2]."\n".$text : null;
    }

    /** Put this exact draft aside with Claude's own command. The next submission brings it back. */
    public function stash(string $draft): bool
    {
        $sample = $this->frame($columns);
        return $sample && $draft === $sample[1].' '.$sample[2]."\n".$this->client->draft(...$sample)
            && $this->write(null, false, [$sample[1], $sample[2], $columns], 'C-s') === true && $this->emptied();
    }

    /** Bring the draft back when nothing was submitted after all. */
    public function unstash(): void
    {
        $sample = $this->frame($columns);
        if ($sample && $this->emptied(1)) $this->write(null, false, [$sample[1], $sample[2], $columns], 'C-s');
    }

    private function emptied(int $tries = 20): bool
    {
        while ($tries-- > 0) {
            if ($this->matches() || $this->matches(null, true)) return true;
            if ($tries) usleep(50_000);
        }
        return false;
    }

    // Never use copy-mode key bindings on a synchronized pane, selection or search.
    private const string HISTORY = '#{pane_in_mode}|#{pane_mode}|#{synchronize-panes}|#{selection_present}|#{selection_active}|#{search_present}|#{scroll_position}|#{copy_cursor_x}|#{copy_cursor_y}|#{session_attached}|#{window_active_clients}';

    public function scrolled(?string &$state = null): ?string
    {
        $mode = trim(TmuxCommand::run($this->socket, ['display-message', '-p', '-t', $this->pane, self::HISTORY]) ?? '');
        $state = self::historyState($mode);
        return str_starts_with($mode, '1|copy-mode|') ? $mode : null;
    }

    // Only fixed labels may leave this probe. Never log the format expansion or a position.
    private static function historyState(string $mode): string
    {
        $parts = explode('|', $mode);
        if (count($parts) !== 11 || !ctype_digit($parts[9]) || !ctype_digit($parts[10])) return 'unavailable';
        [$inMode, $name, $sync, $selection, $anchor, $search] = $parts;
        $screen = match (true) {
            $sync === '1' => 'synchronized',
            $inMode === '0' => 'live',
            $name !== 'copy-mode' => 'other-mode',
            $selection === '1' || $anchor === '1' => 'selection',
            $search === '1' => 'search',
            self::resumable($mode) => 'history',
            default => 'protected',
        };
        return $screen.(str_ends_with($mode, '|0|0') ? ' detached' : ' attached');
    }

    private static function resumable(?string $mode): bool
    {
        return $mode !== null && preg_match('/^1\|copy-mode\|0\|0?\|0?\|0?\|\d+\|\d+\|\d+\|\d+\|\d+$/D', $mode) === 1;
    }

    public static function abandoned(?string $place): bool
    {
        return self::resumable($place) && str_ends_with($place, '|0|0');
    }

    /** No Escape or text reaches the client. A failed receipt is not a refusal. */
    public function resumeHistory(int $until, ?string $automatic = null, ?\Closure $allowed = null): bool
    {
        if (!$this->readable()) return false;
        $mode = $this->scrolled();
        if (!self::resumable($mode)
            || ($automatic !== null && ($mode !== $automatic || !self::abandoned($mode)))
            || hrtime(true) >= $until) return false;
        [, , $leader] = explode('/', $this->process);
        $guard = '#{==:#{pane_pid}|#{pane_dead}|#{pane_current_command}|'.self::HISTORY.','
            .$leader.'|0|'.$this->client->value.'|'.$mode.'}';
        // The relay can stop or lose its lease during the pane and process probes.
        if (($allowed && !$allowed()) || hrtime(true) >= $until) return false;
        $receipt = TmuxCommand::run($this->socket, ['if-shell', '-F', '-t', $this->pane, $guard,
            'send-keys -t '.$this->pane.' -X cancel', 'display-message -p blocked']);
        if (trim($receipt ?? '') === 'blocked') return false;
        if ($receipt !== '' || !$this->current()) throw new \RuntimeException('Live screen not confirmed');
        return true;
    }

    /** One semantic press, independent of the text editor's readiness. */
    public function cancel(?array $position, int $until): ?bool
    {
        if ($position !== null && (count($position) !== 3 || !array_all($position, is_int(...)))) return false;
        if (!$this->current() || hrtime(true) >= $until) return false;
        return $this->write(null, false, $position, $this->client->cancelKey());
    }

    public function compact(NativeTranscript $log, int $offset, int $until, callable $allowed): ?bool
    {
        if ($this->client!==AgentClient::Codex || $log->editor!==$this || !$log->idle()
            || !($frame=$this->frame($columns)) || !$this->client->matches(...[...$frame,null,false,[],null,$columns])
            || !TmuxCancellation::contextUsed($frame[0],$frame[2]) || $log->size(true)!==$offset
            || !$allowed() || hrtime(true)>=$until) return false;
        return $this->write(null,false,[$frame[1],$frame[2],$columns],'/compact Enter');
    }

    /** Both pinned clients submit a numbered permission directly. Never append Enter. */
    public function choosePermission(array $sample, int $columns, int $choice, int $until, callable $allowed,
        ?PermissionTrace $trace = null): ?bool
    {
        if ($choice < 1 || $choice > 9 || hrtime(true) >= $until) return false;
        // Journal the intended shortcut before the final guard. Disk latency must
        // never widen the interval from verifying a prompt to writing its key.
        $trace?->note(PermissionEvent::SignalAttempt, $choice);
        if (hrtime(true) >= $until || !($frame = $this->frame($width))
            || $columns !== $width || $sample !== NativePermission::snapshot($this->client, $frame)
            || !in_array($choice, array_column($sample[0]['choices'], 'id'), true)
            || !$allowed() || hrtime(true) >= $until) return false;
        $sent = null;
        try {
            return $sent = $this->write(null, false, [$frame[1], $frame[2], $columns], (string)$choice);
        } finally {
            $trace?->note(match ($sent) {
                true => PermissionEvent::SignalAccepted,
                false => PermissionEvent::SignalRefused,
                null => PermissionEvent::SignalUnknown,
            }, $choice);
        }
    }

    // Recheck the process and pane modes inside tmux as well. Only a
    // generated buffer name and an already validated numeric target enter
    // these fixed tmux commands. Never interpolate a prompt or a shell.
    private function write(?string $buffer, bool $followUp = false, ?array $clear = null, ?string $key = null): ?bool
    {
        [, , $leader] = explode('/', $this->process);
        $guard = '#{==:#{pane_pid}|#{pane_dead}|#{pane_in_mode}|#{synchronize-panes}|#{pane_current_command},'
            .$leader.'|0|0|0|'.$this->client->value.'}';
        $command = $buffer === null ? 'send-keys -t '.$this->pane.($followUp ? ' Tab' : ' Enter')
            : 'paste-buffer -d -p -r -b '.$buffer.' -t '.$this->pane;
        if ($clear !== null) {
            $guard = '#{&&:'.$guard.',#{==:#{cursor_x}|#{cursor_y}|#{pane_width},'.implode('|',$clear).'}}';
        }
        if ($clear !== null || $key !== null) {
            $command = 'send-keys -t '.$this->pane.' '.($key ?? 'C-u');
        }
        // True once sent, false when the terminal refused, null when nobody can tell.
        return match (trim(TmuxCommand::run($this->socket, [
            'if-shell', '-F', '-t', $this->pane, $guard, $command, 'display-message -p blocked',
        ]) ?? '?')) { '' => true, 'blocked' => false, default => null };
    }

    /** Recheck a preview locally, including cursor and width. A single cut can never submit input. */
    public function clearVisible(array $sample, int $columns, NativeTranscript $log, int $until): string
    {
        $log->verify();
        if (!$log->idle() || $sample!==$this->frame($width) || $width!==$columns
            || $this->client->visibleInput(...[...$sample,$columns])===null || hrtime(true)>=$until) return 'failed';
        $sent = $this->write(null,false,[$sample[1],$sample[2],$columns]);
        if ($sent===false) return 'failed';
        return $sent && $this->emptied(10) ? 'cleared' : 'unknown';
    }

    // Only the owner of the recorded, unsubmitted paste may retract it.
    // Retire that permission before the key. An interrupted cleanup cannot repeat it.
    public function retract(string $literal, NativeTranscript $log, callable $consume): bool
    {
        if ($log->editor !== $this || $literal === '' || !str_contains($literal, '[SoHub ')) return false;
        $first = $this->frame($columns);
        if (!$first || !$this->client->matches(...[...$first,$literal,false,[],null,$columns])) return false;
        for ($step=0; $step<32; ++$step) {
            usleep(100000);
            $log->verify();
            if (!$log->idle() || $first !== $this->frame($width) || $width !== $columns) return false;
            if (!$step) $consume();
            if ($first !== $this->frame($width) || $width !== $columns
                || !$this->write(null,false,[$first[1],$first[2],$columns])) return false;
            for ($i=0; $i<12; ++$i) {
                usleep(50000);
                $next = $this->frame($width);
                if (!$next || $width !== $columns) return false;
                if ($this->client->matches(...[...$next,null])) return true;
                if ($next !== $first) break;
            }
            // Claude cuts one displayed line at a time. Only continue on
            // the exact shorter prefix predicted from that line, cursor at end.
            if ($this->client !== AgentClient::Claude || $next === $first) return false;
            $raw = explode("\n",$first[0])[$first[2]];
            $line = preg_replace('/\x1b\[[0-9;:]*m/', '', $raw);
            if ($line === '' && $first[1] === 2 && $first[2] > 0 && str_ends_with($literal,' ')) {
                // Only a space passed the edge of the row above. The key then removes this row above as well.
                $literal = rtrim($literal,' ');
                $line = rtrim(preg_replace('/\x1b\[[0-9;:]*m/', '', explode("\n",$first[0])[$first[2]-1]));
                $raw = $line."\033[7m";
                $line .= ' ';
            }
            if (!str_starts_with($line,'  ')) return false;
            // The trailing cell is the drawn cursor, absent without focus.
            // Without it, the cursor position alone shows the spaces that tmux drops at the end of the row.
            $suffix = str_contains($raw,"\033[7m") ? substr($line,2,-1) : substr($line,2).str_repeat(' ',max(0,$first[1]-mb_strwidth($line)));
            if ($suffix === '' || !str_ends_with($literal,$suffix)) return false;
            $literal = substr($literal,0,-strlen($suffix));
            if (!$this->client->matches(...[...$next,$literal,false,[],null,$columns])) return false;
            $first = $next;
        }
        return false;
    }

    public function submit(HostSession $session, SubmissionRequest $request, NativeTranscript $transcript,
        ?string $running = null, array $queue = [], bool $introduce = false, ?callable $stage = null): Submission
    {
        $guiding = $running !== null;
        $valid = function () use ($session, $request, $transcript, $running): bool {
            $transcript->verify(beforeWrite: true);
            return $transcript->editor === $this && ($running === null
                ? $transcript->idle() : $transcript->running($request->guideAt ?? (time()+1), beforeWrite: true) === $running)
                && $session->active() && $session->binding === $this->target
                && $request->contact === $session->contact && $request->instance === $session->instance
                && time() < $request->deadline;
        };
        $literal = $this->literal($request, $introduce);
        if ($literal === null || !$valid() || !$this->matches(null, $guiding, $queue)) {
            return Submission::Deferred;
        }
        // Claude hides a long paste behind a marker. Keep each paste
        // visible, verifying the entire accumulated draft between chunks.
        $chunks = $this->client === AgentClient::Claude ? self::chunks($literal) : [$literal];
        $draft = null;
        foreach ($chunks as $chunk) {
            $result = $this->paste($draft, $chunk, $valid, $guiding, $queue, $stage);
            if ($result !== null) {
                return $result;
            }
            $draft .= $chunk;
        }
        if (!$this->matches($literal, $guiding, $queue) || !$valid()) return Submission::Unknown;
        if ($stage) $stage(null);
        if (!$this->matches($literal, $guiding, $queue) || !$valid()) {
            if ($stage) $stage($literal);
            return Submission::Unknown;
        }
        // Only ordinary follow-ups use Tab. Explicit guidance joins the verified running turn.
        $sent = $this->write(null, $guiding && $request->guideAt === null);
        // The terminal itself refused the key, for example because someone just opened its history. Withdraw the paste.
        if ($sent === false && $stage) $stage($literal);
        return $sent ? Submission::Transmitted : Submission::Unknown;
    }

    /**
     * Never end a part with a space: a space at the edge of a row leaves nothing to verify on the screen.
     *
     * @return list<string>
     */
    public static function chunks(string $literal): array
    {
        $chunks = [];
        while ($literal !== '') {
            $part = mb_substr($literal, 0, 160);
            $kept = rtrim($part, ' ');
            if ($kept !== '' && $part !== $literal) $part = $kept;
            $chunks[] = $part;
            $literal = substr($literal, strlen($part));
        }
        return $chunks;
    }

    private function paste(?string $before, string $chunk, callable $valid, bool $guiding, array $queue, ?callable $stage): ?Submission
    {
        $name = 'sohub-'.bin2hex(random_bytes(16));
        $unchanged = $before === null ? Submission::Deferred : Submission::Unknown;
        try {
            if (TmuxCommand::run($this->socket, ['load-buffer', '-b', $name, '-'], $chunk) === null) {
                return $unchanged;
            }
            usleep(80000);
            if (!$this->matches($before, $guiding, $queue) || !$valid()) {
                return $unchanged;
            }
            if ($stage) $stage($before.$chunk);
            $sent = $this->write($name);
            if ($sent === false) {
                // tmux refused atomically, for example history was just opened. This part never left.
                if ($stage) $stage($before);
                return $unchanged;
            }
            if ($sent === null) {
                return Submission::Unknown;
            }
            $limit = hrtime(true) + 1_500_000_000;
            do {
                usleep(60000);
                if ($this->matches($before.$chunk, $guiding, $queue)) {
                    usleep(60000);
                    return null;
                }
            } while (hrtime(true) < $limit && $valid());
            return Submission::Unknown;
        } finally {
            TmuxCommand::run($this->socket, ['delete-buffer', '-b', $name]);
        }
    }
}
