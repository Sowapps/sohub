<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Link;

use RuntimeException;
use Symfony\Component\Uid\Uuid;

// Linux, host only. Open the selected existing file once. Start each turn
// at its current EOF, including when a session has extensive local history.
final class NativeTranscript
{
    private const int LINE_LIMIT = 2097152;
    private readonly mixed $stream;
    private readonly string $thread;
    private int $position = 0;

    public function __construct(public readonly TmuxEditor $editor, private readonly string $file)
    {
        clearstatcache(true);
        if (realpath($file) !== $file || !is_file($file) || !str_ends_with($file, '.jsonl')
            || !Uuid::isValid($id = substr($file, -42, 36)) || !($stream = @fopen($file, 'rb'))) {
            throw new RuntimeException('An existing local client transcript is required.');
        }
        $this->stream = $stream;
        $this->thread = $id;
        $this->verify();
    }

    public function verify(): void
    {
        clearstatcache(true);
        $named = @lstat($this->file);
        $open = fstat($this->stream);
        if (!$named || !$open || $open['dev'] !== $named['dev'] || $open['ino'] !== $named['ino']
            || $open['size'] < $this->position || $open['nlink'] !== 1 || realpath($this->file) !== $this->file
            || !$this->editor->owns($this->file, $this->thread)) {
            throw new RuntimeException('Client transcript binding changed.');
        }
    }

    public function begin(SubmissionRequest $request, string $literal): ClientTurn
    {
        $this->verify();
        $size = fstat($this->stream)['size'];
        if (!$size || fseek($this->stream, $size - 1) !== 0 || fgetc($this->stream) !== "\n") {
            throw new RuntimeException('Incomplete transcript boundary.');
        }
        $this->position = $size;
        return new ClientTurn($request->message, $this->editor->client, $this->thread, $literal);
    }

    public function read(ClientTurn $turn): void
    {
        $this->verify();
        if (fseek($this->stream, $this->position) !== 0) {
            throw new RuntimeException('Unreadable client log.');
        }
        for ($count = 0; $count < 128 && $turn->answer() === null; ++$count) {
            $line = fgets($this->stream, self::LINE_LIMIT + 1);
            if ($line === false || !str_ends_with($line, "\n")) {
                if ($line !== false && strlen($line) >= self::LINE_LIMIT) {
                    throw new RuntimeException('Client event too large.');
                }
                break;
            }
            $this->position += strlen($line);
            $turn->append(json_decode($line, true, 64, JSON_THROW_ON_ERROR));
        }
    }
}
