<?php

declare(strict_types=1);

namespace StreamPreprocess\Unfinal\Internal;

use RuntimeException;
use function fwrite;
use function strlen;
use function substr;

/** @internal */
final class StreamWriter
{
    /**
     * @param resource $stream
     */
    public static function writeAll(mixed $stream, string $source): void
    {
        $offset = 0;
        $length = strlen($source);
        while ($offset < $length) {
            $written = fwrite($stream, substr($source, $offset));
            if ($written === false || $written === 0) {
                throw new RuntimeException('Unable to write transformed source.');
            }
            $previousOffset = $offset;
            $offset += $written;
            if ($offset <= $previousOffset) {
                throw new RuntimeException('Write position did not advance.');
            }
        }
    }
}
