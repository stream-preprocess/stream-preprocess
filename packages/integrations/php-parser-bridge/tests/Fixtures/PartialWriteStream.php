<?php

declare(strict_types=1);

namespace StreamPreprocess\PhpParserBridge\Fixtures;

use RuntimeException;
use function min;
use function strlen;
use function substr;

final class PartialWriteStream
{
    public mixed $context;

    public static string $contents = '';

    public static int $calls = 0;

    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        return true;
    }

    public function stream_write(string $data): int
    {
        ++self::$calls;
        if (self::$calls > 20) {
            throw new RuntimeException('Too many write attempts.');
        }
        if (self::$calls % 2 === 0) {
            return 0;
        }
        $length = min(2, strlen($data));
        self::$contents .= substr($data, 0, $length);

        return $length;
    }
}
