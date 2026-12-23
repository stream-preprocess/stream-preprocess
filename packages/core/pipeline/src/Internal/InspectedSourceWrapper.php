<?php

declare(strict_types=1);

namespace StreamPreprocess\Pipeline\Internal;

use RuntimeException;
use function bin2hex;
use function fclose;
use function feof;
use function fread;
use function fseek;
use function fstat;
use function ftell;
use function is_resource;
use function random_bytes;
use function stream_wrapper_register;
use function stream_wrapper_unregister;
use function strstr;

/**
 * Scoped local wrapper for an inspected snapshot. The opened path identifies
 * the original file to PHP, while reads come exclusively from the snapshot.
 *
 * @internal
 */
final class InspectedSourceWrapper
{
    /** @var array<string, array{path: string, snapshot: FinalStreamSnapshot}> */
    private static array $sources = [];

    /** @var ?resource */
    public mixed $context = null;

    /** @var resource */
    private mixed $stream;

    public static function requireOnce(string $path, FinalStreamSnapshot $snapshot): void
    {
        $scheme = 'spinspect' . bin2hex(random_bytes(12));
        self::$sources[$scheme] = [
            'path' => $path,
            'snapshot' => $snapshot,
        ];
        if (!stream_wrapper_register($scheme, self::class)) {
            unset(self::$sources[$scheme]);
            throw new RuntimeException('Unable to register inspected source wrapper.');
        }
        try {
            require_once $scheme . '://source';
        } finally {
            stream_wrapper_unregister($scheme);
            unset(self::$sources[$scheme]);
        }
    }

    public function stream_open(string $path, string $mode, int $options, ?string &$opened_path): bool
    {
        $scheme = strstr($path, '://', true);
        if ($scheme === false || !isset(self::$sources[$scheme]) || $mode !== 'rb') {
            return false;
        }
        $source = self::$sources[$scheme];
        $this->stream = $source['snapshot']->openReader();
        $opened_path = $source['path'];

        return true;
    }

    /**
     * @param positive-int $count
     */
    public function stream_read(int $count): string|false
    {
        return fread($this->stream, $count);
    }

    public function stream_eof(): bool
    {
        return feof($this->stream);
    }

    public function stream_tell(): int|false
    {
        return ftell($this->stream);
    }

    public function stream_seek(int $offset, int $whence): bool
    {
        return fseek($this->stream, $offset, $whence) === 0;
    }

    /**
     * @return array<int|string, int>|false
     */
    public function stream_stat(): array|false
    {
        return fstat($this->stream);
    }

    public function stream_set_option(int $option, int $arg1, int $arg2): bool
    {
        return false;
    }

    public function stream_close(): void
    {
        if (is_resource($this->stream)) {
            fclose($this->stream);
        }
    }
}
