<?php

declare(strict_types=1);

namespace StreamPreprocess\PhpParserBridge;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use StreamPreprocess\PhpParserBridge\Fixtures\PartialWriteStream;
use StreamPreprocess\PhpParserBridge\Internal\StreamWriter;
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
}
