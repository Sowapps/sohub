<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Infrastructure;

use Sowapps\SoHub\Application\ImageStorage;
use Sowapps\SoHub\Http\ImageGateway;
use Sowapps\SoHub\Protocol\Fault;

final readonly class FilesystemImages implements ImageStorage, ImageGateway
{
    public function enabled(): bool
    {
        return (bool) getenv('SOHUB_IMAGE_DIR');
    }

    private function path(string $id): string
    {
        $root = getenv('SOHUB_IMAGE_DIR');
        if (!$root || !is_dir($root)) {
            throw Fault::unavailable();
        }
        return $root.'/'.$id;
    }

    public function write(string $id, int $offset, string $chunk, bool $create): void
    {
        $path = $this->path($id);
        $file = fopen($path, $create ? 'x+b' : 'c+b');
        if (!$file) {
            throw Fault::unavailable();
        }
        try {
            try {
                if (!ftruncate($file, $offset) || fseek($file, $offset) !== 0
                    || fwrite($file, $chunk) !== strlen($chunk) || !fsync($file)) {
                    throw Fault::unavailable();
                }
            } finally {
                fclose($file);
            }
        } catch (\Throwable $error) {
            if ($create) {
                @unlink($path);
            }
            throw $error;
        }
    }

    public function read(string $id): string
    {
        $bytes = file_get_contents($this->path($id));
        if ($bytes === false) {
            throw Fault::unavailable();
        }
        return $bytes;
    }

    public function delete(string $id): bool
    {
        $path = $this->path($id);
        return !file_exists($path) || @unlink($path);
    }

    public function internalUri(string $id): string
    {
        return '/_sohub_images/'.$id;
    }
}
