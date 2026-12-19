<?php

declare(strict_types=1);

namespace StreamPreprocess\Unfinal\Fixtures;

final class ZeroWriteStream
{
    public mixed $context;

    public static int $calls = 0;

    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        return true;
    }

    public function stream_write(string $data): int
    {
        ++self::$calls;

        return 0;
    }
}
