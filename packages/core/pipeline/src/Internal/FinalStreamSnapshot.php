<?php

declare(strict_types=1);

namespace StreamPreprocess\Pipeline\Internal;

use RuntimeException;
use StreamPreprocess\Pipeline\FileStreamWrapper;
use function fclose;
use function is_resource;
use function is_string;
use function stream_get_meta_data;

/**
 * Owns a temporary file for as long as any content value or runner needs it.
 *
 * @internal
 */
final readonly class FinalStreamSnapshot
{
    private string $path;

    /**
     * @param resource $owner
     * @param int<0, max> $size
     */
    public function __construct(
        private mixed $owner,
        private int $size,
    ) {
        $path = stream_get_meta_data($owner)['uri'] ?? null;
        if (!is_string($path)) {
            throw new RuntimeException('Final stream snapshot has no file path.');
        }
        $this->path = $path;
    }

    /**
     * @return int<0, max>
     */
    public function size(): int
    {
        return $this->size;
    }

    /**
     * @return resource
     */
    public function openReader(): mixed
    {
        $stream = @FileStreamWrapper::nativeOpen($this->path, 'rb');
        if ($stream === false) {
            throw new RuntimeException('Unable to open final stream snapshot.');
        }

        return $stream;
    }

    public function __destruct()
    {
        if (is_resource($this->owner)) {
            fclose($this->owner);
        }
    }
}
