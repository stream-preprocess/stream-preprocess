<?php

declare(strict_types=1);

namespace StreamPreprocess\Unfinal;

use PhpParser\Node\Stmt\Class_;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use StreamPreprocess\PhpParserBridge\AstDocument;
use StreamPreprocess\PhpParserBridge\AstMiddleware;
use StreamPreprocess\PhpParserBridge\AstTransformer;
use StreamPreprocess\PhpParserBridge\Internal\StreamWriter as AstStreamWriter;
use StreamPreprocess\Pipeline\FileStreamWrapper;
use StreamPreprocess\Pipeline\HandlerInterface;
use StreamPreprocess\Pipeline\Pattern;
use StreamPreprocess\Pipeline\Pipe;
use StreamPreprocess\Pipeline\Pipeline;
use StreamPreprocess\Pipeline\Priority;
use StreamPreprocess\Pipeline\Runner\AutoloaderRunner;
use StreamPreprocess\Pipeline\Runner\BuildFileOutcome;
use StreamPreprocess\Pipeline\Runner\BuildRunner;
use StreamPreprocess\Pipeline\StreamRequest;
use StreamPreprocess\Pipeline\StreamResponse;
use StreamPreprocess\Unfinal\Internal\StreamWriter;
use StreamPreprocess\Unfinal\Internal\UnfinalVisitor;
use function array_diff;
use function class_exists;
use function fclose;
use function file_exists;
use function file_get_contents;
use function file_put_contents;
use function fopen;
use function fwrite;
use function is_dir;
use function mkdir;
use function rename;
use function rewind;
use function rmdir;
use function scandir;
use function stream_get_contents;
use function sys_get_temp_dir;
use function tempnam;
use function uniqid;
use function unlink;

#[CoversClass(UnfinalTransformer::class)]
#[CoversClass(UnfinalVisitor::class)]
#[CoversClass(StreamWriter::class)]
#[UsesClass(AstDocument::class)]
#[UsesClass(AstMiddleware::class)]
#[UsesClass(AstTransformer::class)]
#[UsesClass(AstStreamWriter::class)]
#[UsesClass(FileStreamWrapper::class)]
#[UsesClass(Pattern::class)]
#[UsesClass(Pattern\ExtRegistry::class)]
#[UsesClass(Pattern\Suffix::class)]
#[UsesClass(Pipe::class)]
#[UsesClass(Pipeline::class)]
#[UsesClass(AutoloaderRunner::class)]
#[UsesClass(BuildRunner::class)]
#[UsesClass(StreamRequest::class)]
#[UsesClass(StreamResponse::class)]
final class UnfinalTransformerTest extends TestCase
{
    use EnsuresClassesLoaded;

    #[DataProvider('tokenCases')]
    public function testTokenTransformPreservesOtherText(string $source, string $expected): void
    {
        $stream = fopen('php://temp', 'w+');
        $this->assertNotFalse($stream);
        fwrite($stream, $source);
        rewind($stream);
        try {
            $original = StreamResponse::fromResource($stream)->withAttribute('marker', 'present');
            $result = (new UnfinalTransformer())->transform($original);
            try {
                $this->assertSame($expected, stream_get_contents($result->getStream()));
                $this->assertSame('present', $result->getAttribute('marker'));
            } finally {
                fclose($result->getStream());
            }
        } finally {
            fclose($stream);
        }
    }

    /**
     * @return iterable<string, list{string, string}>
     */
    public static function tokenCases(): iterable
    {
        yield 'class method and constant' => [
            '<?php final class A { final public function f() {} final public const C = 1; }',
            '<?php       class A {       public function f() {}       public const C = 1; }',
        ];
        yield 'comment between modifier and class' => ['<?php final /* keep */ class A {}', '<?php       /* keep */ class A {}'];
        yield 'strings and comments' => ["<?php // final class A\n\$x = 'final';", "<?php // final class A\n\$x = 'final';"];
        yield 'static method named final' => ['<?php A::final(); A::final;', '<?php A::final(); A::final;'];
        yield 'static final method with closure argument' => ['<?php A::final(function() {});', '<?php A::final(function() {});'];
        yield 'unfinished final keyword' => ['<?php final', '<?php final'];
        yield 'method named final' => ['<?php class A { function final() {} }', '<?php class A { function final() {} }'];
        yield 'unchanged mixed text' => ['hello final <?php echo "final"; ?> final', 'hello final <?php echo "final"; ?> final'];
    }

    public function testAstChangesAreSharedAndFlushedWithFormattingPreserved(): void
    {
        $stream = fopen('php://temp', 'w+');
        $this->assertNotFalse($stream);
        fwrite($stream, "<?php\n// keep\nfinal class Example {  final public function f() {} }\n");
        rewind($stream);
        $response = (new AstTransformer())->transform(StreamResponse::fromResource($stream)->withAttribute('marker', 'present'));
        $document = $response->getAttribute(AstDocument::ATTRIBUTE);
        $this->assertInstanceOf(AstDocument::class, $document);
        $class = $document->nodes()[0];
        $this->assertInstanceOf(Class_::class, $class);
        $transformed = (new UnfinalTransformer())->transform($response);
        $this->assertSame($response, $transformed);
        $this->assertSame($class, $document->nodes()[0]);
        $this->assertTrue($document->isDirty());
        $handler = new class($transformed) implements HandlerInterface {
            public function __construct(
                private readonly StreamResponse $response,
            ) {
            }

            public function handle(StreamRequest $request): StreamResponse
            {
                return $this->response;
            }
        };
        $result = (new AstMiddleware())->process(new StreamRequest('test.php'), $handler);
        $this->assertSame('present', $result->getAttribute('marker'));
        $this->assertSame("<?php\n// keep\nclass Example {  public function f() {} }\n", stream_get_contents($result->getStream()));
        fclose($result->getStream());
        fclose($stream);
    }

    public function testAstWithoutFinalDoesNotBecomeDirty(): void
    {
        $stream = fopen('php://temp', 'w+');
        $this->assertNotFalse($stream);
        fwrite($stream, '<?php class Example { public function f() {} }');
        rewind($stream);
        $response = (new AstTransformer())->transform(StreamResponse::fromResource($stream));
        $document = $response->getAttribute(AstDocument::ATTRIBUTE);
        $this->assertInstanceOf(AstDocument::class, $document);
        (new UnfinalTransformer())->transform($response);
        $this->assertFalse($document->isDirty());
        fclose($stream);
    }

    public function testPipelineComposesAstBridgeAndUnfinal(): void
    {
        $this->ensureClassesLoaded([UnfinalTransformer::class, UnfinalVisitor::class, StreamWriter::class]);
        $path = tempnam(sys_get_temp_dir(), 'unfinal-');
        $this->assertNotFalse($path);
        $this->assertNotFalse(file_put_contents($path, '<?php final class Example {}'));
        $pattern = Pattern::suffix($path);
        try {
            Pipe::middleware(new AstMiddleware(), pattern: $pattern);
            Pipe::transform(new AstTransformer(), Priority::Macro, $pattern);
            Pipe::transform(new UnfinalTransformer(), Priority::Final, $pattern);
            $this->assertSame('<?php class Example {}', file_get_contents($path));
        } finally {
            Pipe::reset();
            unlink($path);
        }
    }

    public function testStandalonePipelineComposesAstBridgeAndUnfinalWithoutWrapper(): void
    {
        $sourceStream = fopen('php://temp', 'w+');
        $this->assertNotFalse($sourceStream);
        fwrite($sourceStream, '<?php final class Example { final public function run(): void {} }');
        rewind($sourceStream);

        $pipeline = (new Pipeline())
            ->middleware(new AstMiddleware(), pattern: Pattern::ext('php'))
            ->transform(new AstTransformer(), Priority::Macro, Pattern::ext('php'))
            ->transform(new UnfinalTransformer(), Priority::Final, Pattern::ext('php'));

        $loader = new class($sourceStream) implements HandlerInterface {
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

        $response = $pipeline->process(new StreamRequest('/app/Example.php'), $loader);
        $resultStream = $response->getStream();
        try {
            $this->assertSame('<?php class Example { public function run(): void {} }', stream_get_contents($resultStream));
        } finally {
            fclose($resultStream);
            fclose($sourceStream);
        }
    }

    public function testBuildRunnerComposesAstBridgeAndUnfinal(): void
    {
        $sourcePath = tempnam(sys_get_temp_dir(), 'unfinal-build-src-');
        $targetPath = tempnam(sys_get_temp_dir(), 'unfinal-build-out-');
        $this->assertNotFalse($sourcePath);
        $this->assertNotFalse($targetPath);
        $phpSource = $sourcePath . '.php';
        $phpTarget = $targetPath . '.php';
        $this->assertTrue(rename($sourcePath, $phpSource));
        unlink($targetPath);
        $this->assertNotFalse(file_put_contents($phpSource, "<?php\nfinal class BuiltExample { final public function go(): void {} }\n"));

        try {
            $pipeline = (new Pipeline())
                ->middleware(new AstMiddleware(), pattern: Pattern::ext('php'))
                ->transform(new AstTransformer(), Priority::Macro, Pattern::ext('php'))
                ->transform(new UnfinalTransformer(), Priority::Final, Pattern::ext('php'));

            $runner = new BuildRunner($pipeline);
            $this->assertSame(BuildFileOutcome::Transformed, $runner->buildFile($phpSource, $phpTarget));
            $this->assertSame("<?php\nclass BuiltExample { public function go(): void {} }\n", file_get_contents($phpTarget));
        } finally {
            if (file_exists($phpSource)) {
                unlink($phpSource);
            }
            if (file_exists($phpTarget)) {
                unlink($phpTarget);
            }
        }
    }

    public function testAutoloaderRunnerComposesAstBridgeAndUnfinal(): void
    {
        $baseDir = sys_get_temp_dir() . '/unfinal-autoload-' . uniqid('', true);
        $sourceDir = $baseDir . '/src';
        $cacheDir = $baseDir . '/cache';
        $this->assertTrue(mkdir($sourceDir, 0777, true));
        $this->assertTrue(mkdir($cacheDir, 0777, true));

        $className = 'StreamPreprocess\\Unfinal\\AutoloadedBridgeTarget';
        $sourceFile = $sourceDir . '/AutoloadedBridgeTarget.php';
        $this->assertNotFalse(file_put_contents(
            $sourceFile,
            "<?php\nnamespace StreamPreprocess\\Unfinal;\nfinal class AutoloadedBridgeTarget { final public function ping(): string { return 'ok'; } }\n",
        ));

        $pipeline = (new Pipeline())
            ->middleware(new AstMiddleware(), pattern: Pattern::ext('php'))
            ->transform(new AstTransformer(), Priority::Macro, Pattern::ext('php'))
            ->transform(new UnfinalTransformer(), Priority::Final, Pattern::ext('php'));

        $runner = new AutoloaderRunner(
            $pipeline,
            static fn (string $class): ?string => $class === $className ? $sourceFile : null,
            $cacheDir,
        );

        $runner->register();
        try {
            $this->assertTrue(class_exists($className));
            $reflection = $this->reflectLoadedClass($className);
            $this->assertFalse($reflection->isFinal());
            $this->assertFalse($reflection->getMethod('ping')->isFinal());
        } finally {
            $runner->unregister();
            $this->removeDirectory($baseDir);
        }
    }

    /**
     * @return ReflectionClass<object>
     */
    private function reflectLoadedClass(string $class): ReflectionClass
    {
        if (!class_exists($class, false)) {
            self::fail('Class must be loaded: ' . $class);
        }

        return new ReflectionClass($class);
    }

    private function removeDirectory(string $directory): void
    {
        if (!is_dir($directory)) {
            return;
        }
        $entries = scandir($directory);
        if ($entries !== false) {
            foreach (array_diff($entries, ['.', '..']) as $entry) {
                $path = $directory . '/' . $entry;
                if (is_dir($path)) {
                    $this->removeDirectory($path);
                } else {
                    unlink($path);
                }
            }
        }
        rmdir($directory);
    }
}
