<?php

declare(strict_types=1);

namespace StreamPreprocess\Unfinal;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use StreamPreprocess\Unfinal\Fixtures\PartialWriteStream;
use StreamPreprocess\Unfinal\Fixtures\ZeroWriteStream;
use StreamPreprocess\Unfinal\Internal\StreamWriter;
use function fclose;
use function fopen;
use function stream_wrapper_register;
use function stream_wrapper_unregister;

#[CoversClass(StreamWriter::class)]
final class StreamWriterTest extends TestCase
{
    public function testWritesAllBytesWhenStreamAcceptsPartialWrites(): void
    {
        PartialWriteStream::$contents = '';
        PartialWriteStream::$calls = 0;
        $this->assertTrue(stream_wrapper_register('ast-partial-write', PartialWriteStream::class));
        try {
            $stream = fopen('ast-partial-write://destination', 'w');
            $this->assertNotFalse($stream);
            try {
                StreamWriter::writeAll($stream, 'abcdefg');
                $this->assertSame('abcdefg', PartialWriteStream::$contents);
                $this->assertGreaterThan(2, PartialWriteStream::$calls);
            } finally {
                fclose($stream);
            }
        } finally {
            stream_wrapper_unregister('ast-partial-write');
        }
    }

    public function testEmptySourceDoesNotWriteAndZeroByteWriteFails(): void
    {
        ZeroWriteStream::$calls = 0;
        $this->assertTrue(stream_wrapper_register('unfinal-zero-write', ZeroWriteStream::class));
        try {
            $stream = fopen('unfinal-zero-write://destination', 'w');
            $this->assertNotFalse($stream);
            try {
                StreamWriter::writeAll($stream, '');
                $this->assertSame(0, ZeroWriteStream::$calls);
                try {
                    StreamWriter::writeAll($stream, 'data');
                    self::fail('A zero-byte write must fail.');
                } catch (RuntimeException $exception) {
                    $this->assertSame('Unable to write transformed source.', $exception->getMessage());
                }
                $this->assertSame(1, ZeroWriteStream::$calls);
            } finally {
                fclose($stream);
            }
        } finally {
            stream_wrapper_unregister('unfinal-zero-write');
        }
    }
}
