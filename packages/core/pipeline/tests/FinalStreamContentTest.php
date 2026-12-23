<?php

declare(strict_types=1);

namespace StreamPreprocess\Pipeline;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use StreamPreprocess\Pipeline\Internal\FinalStreamContent;
use StreamPreprocess\Pipeline\Internal\FinalStreamObserver;
use StreamPreprocess\Pipeline\Internal\FinalStreamSnapshot;
use function clearstatcache;
use function fclose;
use function fread;
use function fwrite;
use function is_file;
use function proc_close;
use function proc_open;
use function rewind;
use function stream_get_contents;
use function stream_get_meta_data;
use function tmpfile;
use const PHP_BINARY;

#[CoversClass(FinalStreamContent::class)]
#[CoversClass(FinalStreamSnapshot::class)]
#[UsesClass(FinalStreamObserver::class)]
#[UsesClass(Internal\FinalStreamInspectorSet::class)]
#[UsesClass(FileStreamWrapper::class)]
#[UsesClass(Internal\FileWrapperState::class)]
#[UsesClass(StreamRequest::class)]
final class FinalStreamContentTest extends TestCase
{
    public function testLargeSnapshotCanBeInspectedUnderLowMemoryLimit(): void
    {
        $process = proc_open([
            PHP_BINARY,
            '-d',
            'memory_limit=16M',
            __DIR__ . '/fixtures/low-memory-final-stream.php',
        ], [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ], $pipes);
        $this->assertIsResource($process);
        fclose($pipes[0]);
        $output = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $error = stream_get_contents($pipes[2]);
        fclose($pipes[2]);
        $exitCode = proc_close($process);
        $this->assertSame(0, $exitCode, $error === false ? 'Could not read stderr.' : $error);
        $this->assertSame('ok', $output);
    }

    protected function tearDown(): void
    {
        FinalStreamObserver::clear();
    }

    public function testReadersCanReopenSnapshotIndependentlyWhileOwnerIsOpen(): void
    {
        $owner = tmpfile();
        $this->assertNotFalse($owner);
        $this->assertSame(6, fwrite($owner, 'abcdef'));
        $snapshot = new FinalStreamSnapshot($owner, 6);
        $first = $snapshot->openReader();
        $second = $snapshot->openReader();
        $snapshotPath = stream_get_meta_data($first)['uri'] ?? null;
        $this->assertNotNull($snapshotPath);
        try {
            $this->assertSame('ab', fread($first, 2));
            $this->assertSame('abc', fread($second, 3));
            $this->assertSame('cdef', stream_get_contents($first));
            $this->assertSame('def', stream_get_contents($second));
        } finally {
            fclose($first);
            fclose($second);
        }
        clearstatcache(true, $snapshotPath);
        $this->assertTrue(is_file($snapshotPath));
        unset($snapshot);
        clearstatcache(true, $snapshotPath);
        $this->assertFalse(is_file($snapshotPath));
    }

    public function testRetainedContentOwnsSnapshotEvenWhenInspectionFails(): void
    {
        $source = tmpfile();
        $this->assertNotFalse($source);
        $this->assertSame(4, fwrite($source, 'data'));
        rewind($source);
        $retained = null;
        $snapshotOwner = null;
        try {
            FinalStreamObserver::register(static function (StreamRequest $request, FinalStreamContent $content) use (&$retained): void {
                $retained = $content;
                $content->forEachChunk(static function (string $chunk): void {
                    throw new RuntimeException('inspection failed');
                }, 2);
            }, static function (StreamRequest $request): void {});
            try {
                FinalStreamObserver::observe(FinalStreamObserver::snapshot(), new StreamRequest('/failure'), $source, $snapshotOwner);
                self::fail('Expected the inspector to fail.');
            } catch (RuntimeException $exception) {
                $this->assertSame('inspection failed', $exception->getMessage());
            }
            unset($exception);
            $this->assertInstanceOf(FinalStreamContent::class, $retained);
            $this->assertInstanceOf(FinalStreamSnapshot::class, $snapshotOwner);
            $reader = $snapshotOwner->openReader();
            $snapshotPath = stream_get_meta_data($reader)['uri'] ?? null;
            $this->assertNotNull($snapshotPath);
            fclose($reader);
            $snapshotOwner = null;
            clearstatcache(true, $snapshotPath);
            $this->assertTrue(is_file($snapshotPath));
            $this->assertSame('data', $retained->readAll(4));
            $retained = null;
            clearstatcache(true, $snapshotPath);
            $this->assertFalse(is_file($snapshotPath));
        } finally {
            fclose($source);
        }
    }

    public function testNegativeReadAllLimitIsRejected(): void
    {
        $owner = tmpfile();
        $this->assertNotFalse($owner);
        $content = new FinalStreamContent(new FinalStreamSnapshot($owner, 0));
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Maximum byte count must not be negative.');
        $content->readAll(-1);
    }

    public function testEmptyContentFitsZeroByteLimit(): void
    {
        $owner = tmpfile();
        $this->assertNotFalse($owner);
        $content = new FinalStreamContent(new FinalStreamSnapshot($owner, 0));
        $this->assertSame('', $content->readAll(0));
    }

    public function testUnavailableSnapshotReadFails(): void
    {
        $owner = tmpfile();
        $this->assertNotFalse($owner);
        $snapshot = new FinalStreamSnapshot($owner, 0);
        $content = new FinalStreamContent($snapshot);
        // Simulate an unavailable backing file.
        fclose($owner);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Unable to open final stream snapshot.');
        $content->forEachChunk(static function (string $chunk): void {});
    }
}
