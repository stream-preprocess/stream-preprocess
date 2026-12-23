<?php

declare(strict_types=1);

namespace StreamPreprocess\Pipeline\Internal;

use Closure;
use RuntimeException;
use StreamPreprocess\Pipeline\StreamRequest;
use Throwable;
use function fclose;
use function fflush;
use function fseek;
use function ftell;
use function stream_copy_to_stream;
use function stream_get_meta_data;
use function tmpfile;

/**
 * Experimental stream-wrapper hook; not a public API.
 *
 * @internal
 * @phpstan-type registration array{observer: Closure(StreamRequest, FinalStreamContent): void, failure: Closure(StreamRequest): void}
 */
final class FinalStreamObserver
{
    private static ?FinalStreamInspectorSet $inspectors = null;

    /**
     * @param Closure(StreamRequest, FinalStreamContent): void $observer
     * @param Closure(StreamRequest): void $onFailure
     */
    public static function register(Closure $observer, Closure $onFailure): void
    {
        self::$inspectors ??= new FinalStreamInspectorSet();
        self::$inspectors->register($observer, $onFailure);
    }

    /**
     * @phpstan-return list<registration>
     */
    public static function snapshot(): array
    {
        return self::$inspectors?->snapshot() ?? [];
    }

    /**
     * @phpstan-param list<registration> $observers
     */
    public static function failed(array $observers, StreamRequest $request): ?Throwable
    {
        $firstFailure = null;
        foreach ($observers as $observer) {
            try {
                ($observer['failure'])($request);
            } catch (Throwable $exception) {
                $firstFailure ??= $exception;
            }
        }

        return $firstFailure;
    }

    /**
     * @phpstan-param list<registration> $observers
     * @param resource $stream
     * @param FinalStreamSnapshot|null $snapshotOwner Receives ownership of the temporary snapshot.
     * @return resource
     */
    public static function observe(array $observers, StreamRequest $request, mixed $stream, ?FinalStreamSnapshot &$snapshotOwner): mixed
    {
        $snapshotOwner = null;
        if ($observers === []) {
            return $stream;
        }
        $metadata = stream_get_meta_data($stream);
        $position = $metadata['seekable'] ? ftell($stream) : null;
        if ($position === false) {
            throw new RuntimeException('Unable to determine final stream position.');
        }
        $snapshot = tmpfile();
        if ($snapshot === false) {
            throw new RuntimeException('Unable to create final stream snapshot.');
        }
        $adopted = false;
        try {
            try {
                $size = stream_copy_to_stream($stream, $snapshot);
                if ($size === false || $size < 0) {
                    throw new RuntimeException('Unable to copy final stream for inspection.');
                }
            } finally {
                if ($position !== null && fseek($stream, $position) !== 0) {
                    throw new RuntimeException('Unable to restore final stream position after copying.');
                }
            }
            if (!fflush($snapshot)) {
                throw new RuntimeException('Unable to flush final stream snapshot.');
            }
            $snapshotOwner = new FinalStreamSnapshot($snapshot, $size);
            $adopted = true;
            $content = new FinalStreamContent($snapshotOwner);
            foreach ($observers as $observer) {
                ($observer['observer'])($request, $content);
            }

            return $snapshotOwner->openReader();
        } finally {
            if (!$adopted) {
                fclose($snapshot);
            }
        }
    }

    public static function clear(): void
    {
        self::$inspectors = null;
    }
}
