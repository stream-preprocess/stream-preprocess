<?php

declare(strict_types=1);

namespace StreamPreprocess\PhpParserBridge;

use PhpParser\Node\Stmt\Class_;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use StreamPreprocess\PhpParserBridge\Internal\StreamWriter;
use StreamPreprocess\Pipeline\HandlerInterface;
use StreamPreprocess\Pipeline\Pattern;
use StreamPreprocess\Pipeline\Pipe;
use StreamPreprocess\Pipeline\Pipeline;
use StreamPreprocess\Pipeline\Priority;
use StreamPreprocess\Pipeline\StreamRequest;
use StreamPreprocess\Pipeline\StreamResponse;
use function fclose;
use function file_get_contents;
use function file_put_contents;
use function fopen;
use function fwrite;
use function rewind;
use function stream_get_contents;
use function sys_get_temp_dir;
use function tempnam;
use function unlink;

#[CoversClass(AstBridge::class)]
#[UsesClass(AstDocument::class)]
#[UsesClass(AstMiddleware::class)]
#[UsesClass(AstTransformer::class)]
#[UsesClass(StreamWriter::class)]
final class AstBridgeTest extends TestCase
{
    protected function tearDown(): void
    {
        Pipe::reset();
    }

    public function testRegisterOrdersTransformerBeforeMacroAndFlushesBeforeOuterMiddleware(): void
    {
        $cachedContents = null;
        $pipeline = (new Pipeline())
            // Registered BEFORE AstBridge::register(), at Priority::Macro — still receives AstDocument.
            ->transform(static function (StreamResponse $response): StreamResponse {
                $document = $response->getAttribute(AstDocument::ATTRIBUTE);
                self::assertInstanceOf(AstDocument::class, $document);
                $class = $document->nodes()[0];
                self::assertInstanceOf(Class_::class, $class);
                $class->flags &= ~Class_::MODIFIER_FINAL;
                $document->markDirty();

                return $response;
            }, Priority::Macro, Pattern::ext('php'))
            // Outer middleware at Priority::Normal receives the already-flushed stream.
            ->middleware(static function (StreamRequest $request, HandlerInterface $next) use (&$cachedContents): StreamResponse {
                $response = $next->handle($request);
                $document = $response->getAttribute(AstDocument::ATTRIBUTE);
                self::assertInstanceOf(AstDocument::class, $document);
                self::assertFalse($document->isDirty());
                $stream = $response->getStream();
                $cachedContents = stream_get_contents($stream);
                rewind($stream);

                return $response;
            }, Priority::Normal, Pattern::ext('php'));

        $this->assertSame($pipeline, AstBridge::register($pipeline));

        $source = fopen('php://temp', 'w+');
        $this->assertNotFalse($source);
        fwrite($source, '<?php final class MacroTarget {}');
        rewind($source);

        $loader = new class($source) implements HandlerInterface {
            /**
             * @param resource $stream
             */
            public function __construct(
                private mixed $stream,
            ) {
            }

            public function handle(StreamRequest $request): StreamResponse
            {
                return StreamResponse::fromResource($this->stream);
            }
        };

        $response = $pipeline->process(new StreamRequest('/app/MacroTarget.php'), $loader);
        $resultStream = $response->getStream();
        try {
            $this->assertSame('<?php class MacroTarget {}', stream_get_contents($resultStream));
            $this->assertSame('<?php class MacroTarget {}', $cachedContents);
        } finally {
            fclose($resultStream);
            fclose($source);
        }

        // Non-PHP files are not matched by the default Pattern::ext('php').
        $this->assertNull($pipeline->resolve('/app/readme.txt', $loader));
    }

    public function testExplicitNullPatternMatchesAllPathsAndDuplicateRegistrationPreservesDocument(): void
    {
        $pipeline = AstBridge::register(new Pipeline(), pattern: null);
        // Duplicate registration at a later priority must not overwrite an existing AstDocument.
        AstBridge::register($pipeline, pattern: null, transformPriority: Priority::Normal);

        $pipeline->transform(static function (StreamResponse $response): StreamResponse {
            $document = $response->getAttribute(AstDocument::ATTRIBUTE);
            self::assertInstanceOf(AstDocument::class, $document);
            $class = $document->nodes()[0];
            self::assertInstanceOf(Class_::class, $class);
            $class->flags &= ~Class_::MODIFIER_FINAL;
            $document->markDirty();

            return $response;
        }, Priority::Macro);

        $source = fopen('php://temp', 'w+');
        $this->assertNotFalse($source);
        fwrite($source, '<?php final class ExtensionlessScript {}');
        rewind($source);

        $loader = new class($source) implements HandlerInterface {
            /**
             * @param resource $stream
             */
            public function __construct(
                private mixed $stream,
            ) {
            }

            public function handle(StreamRequest $request): StreamResponse
            {
                return StreamResponse::fromResource($this->stream);
            }
        };

        // Extensionless path matches when pattern: null is passed explicitly.
        $response = $pipeline->process(new StreamRequest('/usr/local/bin/my-cli'), $loader);
        $stream = $response->getStream();
        try {
            $this->assertSame('<?php class ExtensionlessScript {}', stream_get_contents($stream));
        } finally {
            fclose($stream);
            fclose($source);
        }
    }

    public function testInvalidatingAstAttributeAllowsRawStreamTransformerToCoexist(): void
    {
        $pipeline = AstBridge::register(new Pipeline());
        $pipeline->transform(static function (StreamResponse $response): StreamResponse {
            $document = $response->getAttribute(AstDocument::ATTRIBUTE);
            self::assertInstanceOf(AstDocument::class, $document);
            $document->markDirty();

            $replacement = fopen('php://temp', 'w+');
            self::assertNotFalse($replacement);
            fwrite($replacement, '<?php class RawReplacement {}');
            rewind($replacement);

            // Invalidate the shared AST attribute so AstMiddleware does not overwrite the raw stream.
            return $response
                ->withAttribute(AstDocument::ATTRIBUTE, null)
                ->withResource($replacement);
        }, Priority::Normal, Pattern::ext('php'));

        $source = fopen('php://temp', 'w+');
        $this->assertNotFalse($source);
        fwrite($source, '<?php final class Original {}');
        rewind($source);

        $loader = new class($source) implements HandlerInterface {
            /**
             * @param resource $stream
             */
            public function __construct(
                private mixed $stream,
            ) {
            }

            public function handle(StreamRequest $request): StreamResponse
            {
                return StreamResponse::fromResource($this->stream);
            }
        };

        $response = $pipeline->process(new StreamRequest('/app/Original.php'), $loader);
        $stream = $response->getStream();
        try {
            $this->assertSame('<?php class RawReplacement {}', stream_get_contents($stream));
        } finally {
            fclose($stream);
            fclose($source);
        }
    }

    public function testRegisterGlobalComposesWithGlobalPipe(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'ast-bridge-global-');
        $this->assertNotFalse($path);
        $this->assertNotFalse(file_put_contents($path, '<?php final class GlobalTarget {}'));
        $pattern = Pattern::suffix($path);

        try {
            Pipe::transform(static function (StreamResponse $response): StreamResponse {
                $document = $response->getAttribute(AstDocument::ATTRIBUTE);
                self::assertInstanceOf(AstDocument::class, $document);
                $class = $document->nodes()[0];
                self::assertInstanceOf(Class_::class, $class);
                $class->flags &= ~Class_::MODIFIER_FINAL;
                $document->markDirty();

                return $response;
            }, Priority::Macro, $pattern);
            AstBridge::registerGlobal($pattern);

            $this->assertSame('<?php class GlobalTarget {}', file_get_contents($path));
        } finally {
            Pipe::reset();
            unlink($path);
        }
    }
}
