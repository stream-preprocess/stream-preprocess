<?php

declare(strict_types=1);

namespace StreamPreprocess\PhpParserBridge;

use PhpParser\Error;
use PhpParser\Node\Stmt\Class_;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use StreamPreprocess\PhpParserBridge\Fixtures\FailingReadStream;
use StreamPreprocess\PhpParserBridge\Internal\StreamWriter;
use StreamPreprocess\Pipeline\HandlerInterface;
use StreamPreprocess\Pipeline\StreamRequest;
use StreamPreprocess\Pipeline\StreamResponse;
use function fclose;
use function fopen;
use function fseek;
use function ftell;
use function fwrite;
use function rewind;
use function stream_get_contents;
use function stream_wrapper_register;
use function stream_wrapper_unregister;

#[CoversClass(AstTransformer::class)]
#[CoversClass(AstMiddleware::class)]
#[CoversClass(AstDocument::class)]
#[CoversClass(StreamWriter::class)]
#[UsesClass(StreamRequest::class)]
#[UsesClass(StreamResponse::class)]
final class AstPipelineTest extends TestCase
{
    public function testCleanResponseRemainsLazy(): void
    {
        $calls = new class() {
            public int $count = 0;
        };
        $response = StreamResponse::fromLazy(static function () use ($calls) {
            ++$calls->count;
            $stream = fopen('php://temp', 'w+');
            if ($stream === false) {
                throw new RuntimeException('Cannot open temporary stream.');
            }

            return $stream;
        });
        $handler = new class($response) implements HandlerInterface {
            public function __construct(
                private readonly StreamResponse $response,
            ) {
            }

            public function handle(StreamRequest $request): StreamResponse
            {
                return (new AstTransformer())->transform($this->response);
            }
        };
        $result = (new AstMiddleware())->process(new StreamRequest('example.php'), $handler);
        $this->assertSame(0, $calls->count);
        $this->assertInstanceOf(AstDocument::class, $result->getAttribute(AstDocument::ATTRIBUTE));
        $stream = $result->getStream();
        $this->assertSame(1, $calls->count);
        fclose($stream);
    }

    public function testParsingRestoresPositionAndCleanMiddlewareReturnsSameResponse(): void
    {
        $stream = fopen('php://temp', 'w+');
        $this->assertNotFalse($stream);
        fwrite($stream, 'prefix<?php class Example {}');
        $this->assertSame(0, fseek($stream, 6));
        $response = (new AstTransformer())->transform(StreamResponse::fromResource($stream));
        $document = $response->getAttribute(AstDocument::ATTRIBUTE);
        $this->assertInstanceOf(AstDocument::class, $document);
        $this->assertInstanceOf(Class_::class, $document->nodes()[0]);
        $this->assertSame(6, ftell($stream));
        $handler = new class($response) implements HandlerInterface {
            public function __construct(
                private readonly StreamResponse $response,
            ) {
            }

            public function handle(StreamRequest $request): StreamResponse
            {
                return $this->response;
            }
        };
        $this->assertSame($response, (new AstMiddleware())->process(new StreamRequest('example.php'), $handler));
        fclose($stream);
    }

    public function testDirtyDocumentIsRenderedAndAttributesArePreserved(): void
    {
        $stream = fopen('php://temp', 'w+');
        $this->assertNotFalse($stream);
        fwrite($stream, "<?php\nfinal class Example {  }\n");
        rewind($stream);
        $response = (new AstTransformer())->transform(StreamResponse::fromResource($stream)->withAttribute('marker', 'present'));
        $document = $response->getAttribute(AstDocument::ATTRIBUTE);
        $this->assertInstanceOf(AstDocument::class, $document);
        $class = $document->nodes()[0];
        $this->assertInstanceOf(Class_::class, $class);
        $class->flags &= ~Class_::MODIFIER_FINAL;
        $document->markDirty();
        $handler = new class($response) implements HandlerInterface {
            public function __construct(
                private readonly StreamResponse $response,
            ) {
            }

            public function handle(StreamRequest $request): StreamResponse
            {
                return $this->response;
            }
        };
        $result = (new AstMiddleware())->process(new StreamRequest('example.php'), $handler);
        $this->assertNotSame($response, $result);
        $this->assertFalse($document->isDirty());
        $this->assertSame($result, (new AstMiddleware())->process(new StreamRequest('example.php'), new class($result) implements HandlerInterface {
            public function __construct(
                private readonly StreamResponse $response,
            ) {
            }

            public function handle(StreamRequest $request): StreamResponse
            {
                return $this->response;
            }
        }));
        $this->assertSame('present', $result->getAttribute('marker'));
        $this->assertSame("<?php\nclass Example {  }\n", stream_get_contents($result->getStream()));
        fclose($result->getStream());
        fclose($stream);
    }

    public function testParseErrorLeavesOriginalStreamPositionUnchanged(): void
    {
        $stream = fopen('php://temp', 'w+');
        $this->assertNotFalse($stream);
        fwrite($stream, 'prefix<?php class {');
        $this->assertSame(0, fseek($stream, 6));
        $response = (new AstTransformer())->transform(StreamResponse::fromResource($stream));
        $document = $response->getAttribute(AstDocument::ATTRIBUTE);
        $this->assertInstanceOf(AstDocument::class, $document);
        try {
            $document->nodes();
            self::fail('Invalid source must fail to parse.');
        } catch (Error) {
            $this->assertSame(6, ftell($stream));
        } finally {
            fclose($stream);
        }
    }

    public function testNonSeekableSourceIsRejectedOnlyWhenParsed(): void
    {
        $stream = fopen('php://output', 'w');
        $this->assertNotFalse($stream);
        $response = (new AstTransformer())->transform(StreamResponse::fromResource($stream));
        $document = $response->getAttribute(AstDocument::ATTRIBUTE);
        $this->assertInstanceOf(AstDocument::class, $document);
        try {
            $document->nodes();
            self::fail('Non-seekable source must be rejected.');
        } catch (RuntimeException $error) {
            $this->assertSame('AST parsing requires a seekable stream.', $error->getMessage());
        } finally {
            fclose($stream);
        }
    }

    public function testPositionIsRestoredWhenReadingThrows(): void
    {
        FailingReadStream::$restores = 0;
        $this->assertTrue(stream_wrapper_register('ast-failing-read', FailingReadStream::class));
        try {
            $stream = fopen('ast-failing-read://source', 'r');
            $this->assertNotFalse($stream);
            try {
                $response = (new AstTransformer())->transform(StreamResponse::fromResource($stream));
                $document = $response->getAttribute(AstDocument::ATTRIBUTE);
                $this->assertInstanceOf(AstDocument::class, $document);
                try {
                    $document->nodes();
                    self::fail('The read error must propagate.');
                } catch (RuntimeException $error) {
                    $this->assertSame('Read failed', $error->getMessage());
                }
                $this->assertSame(1, FailingReadStream::$restores);
            } finally {
                fclose($stream);
            }
        } finally {
            stream_wrapper_unregister('ast-failing-read');
        }
    }
}
