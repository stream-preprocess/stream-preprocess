<?php

declare(strict_types=1);

namespace StreamPreprocess\Pipeline\Internal;

use Closure;
use InvalidArgumentException;
use LengthException;
use RuntimeException;
use function fclose;
use function feof;
use function fread;
use function strlen;

/**
 * Experimental immutable content for final-stream inspectors.
 *
 * @internal
 */
final readonly class FinalStreamContent
{
    public function __construct(
        private FinalStreamSnapshot $snapshot,
    ) {
    }

    /**
     * @param Closure(string): void $consumer
     */
    public function forEachChunk(Closure $consumer, int $chunkSize = 65536): void
    {
        if ($chunkSize <= 0) {
            throw new InvalidArgumentException('Chunk size must be positive.');
        }
        $stream = $this->snapshot->openReader();
        try {
            while (!feof($stream)) {
                $chunk = fread($stream, $chunkSize);
                if ($chunk === false) {
                    throw new RuntimeException('Unable to read final stream snapshot.');
                }
                if ($chunk === '') {
                    if (!feof($stream)) {
                        throw new RuntimeException('Final stream snapshot made no read progress.');
                    }
                    break;
                }
                $consumer($chunk);
            }
        } finally {
            fclose($stream);
        }
    }

    public function readAll(int $maxBytes): string
    {
        if ($maxBytes < 0) {
            throw new InvalidArgumentException('Maximum byte count must not be negative.');
        }
        if ($this->snapshot->size() > $maxBytes) {
            throw new LengthException('Final stream exceeds the maximum byte count.');
        }
        $contents = '';
        $this->forEachChunk(static function (string $chunk) use (&$contents, $maxBytes): void {
            if (strlen($chunk) > $maxBytes - strlen($contents)) {
                throw new LengthException('Final stream exceeds the maximum byte count.');
            }
            $contents .= $chunk;
        });

        return $contents;
    }
}
