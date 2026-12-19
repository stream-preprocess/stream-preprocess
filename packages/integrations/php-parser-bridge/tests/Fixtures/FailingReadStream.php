<?php

declare(strict_types=1);

namespace StreamPreprocess\PhpParserBridge\Fixtures;

use RuntimeException;

final class FailingReadStream
{
    public mixed $context;

    public static int $restores = 0;

    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        return true;
    }

    public function stream_tell(): int
    {
        return 0;
    }

    /**
     * @return array{}
     */
    public function stream_stat(): array
    {
        return [];
    }

    public function stream_seek(int $offset, int $whence): bool
    {
        ++self::$restores;

        return true;
    }

    public function stream_read(int $count): string
    {
        throw new RuntimeException('Read failed');
    }

    public function stream_eof(): bool
    {
        return false;
    }
}
