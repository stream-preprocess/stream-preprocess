<?php

declare(strict_types=1);

namespace StreamPreprocess\TypePhp\Tests;

use LogicException;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use StreamPreprocess\PhpParserBridge\AstBridge;
use StreamPreprocess\PhpParserBridge\AstDocument;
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
use StreamPreprocess\PowerAssert\PowerAssertTransformer;
use StreamPreprocess\TypePhp\TypePhpBridge;
use StreamPreprocess\TypePhp\TypePhpMiddleware;
use StreamPreprocess\Unfinal\UnfinalTransformer;
use TypePHP\Exception\TypeError as TypePhpError;
use TypePHP\Internal\Io\StreamWrapper;
use TypePHP\Internal\Reporting\ViolationCollector;
use TypePHP\Internal\Util\FileFilter;
use TypePHP\TypePHP;
use function bin2hex;
use function file_get_contents;
use function file_put_contents;
use function fopen;
use function is_dir;
use function is_file;
use function mkdir;
use function random_bytes;
use function realpath;
use function rmdir;
use function scandir;
use function spl_autoload_register;
use function spl_autoload_unregister;
use function str_replace;
use function substr_count;
use function sys_get_temp_dir;
use function unlink;

final class TypePhpAdapterTest extends TestCase
{
    private string $tempDir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tempDir = sys_get_temp_dir() . '/sp-typephp-proto-' . bin2hex(random_bytes(6));
        mkdir($this->tempDir . '/src', 0777, true);
        mkdir($this->tempDir . '/build', 0777, true);
        mkdir($this->tempDir . '/cache', 0777, true);

        Pipe::reset();
        StreamWrapper::unregister();
        StreamWrapper::reset();
        FileFilter::reset();
        TypePHP::resetConfig();
        TypePHP::clearViolations();
        TypePHP::setConfig([
            'enabled' => true,
            'auto_boot' => false,
            'on_violation' => 'throw',
            'cache' => false,
            'include' => [$this->tempDir . '/src/**'],
            'exclude' => ['vendor/**', 'cache/**', 'build/**'],
        ]);
    }

    protected function tearDown(): void
    {
        Pipe::reset();
        StreamWrapper::unregister();
        StreamWrapper::reset();
        FileFilter::reset();
        TypePHP::clearViolations();
        TypePHP::resetConfig();
        $this->removeDirectory($this->tempDir);

        parent::tearDown();
    }

    public function testPipeEnforcesPhpDocTypesWithoutRegisteringTypePhpWrapper(): void
    {
        $file = $this->writeFixture('src/PipeMath.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace Proto\PipeMath;

            final class PipeMath
            {
                /**
                 * @param list<int> $numbers
                 */
                public static function sum(array $numbers): int
                {
                    $total = 0;
                    foreach ($numbers as $n) {
                        $total += $n;
                    }

                    return $total;
                }
            }
            PHP);

        TypePhpBridge::registerGlobal();

        self::assertFalse(StreamWrapper::isRegistered());

        require_once $file;

        self::assertFalse(StreamWrapper::isRegistered());
        self::assertSame(6, \Proto\PipeMath\PipeMath::sum([1, 2, 3]));

        $this->expectException(TypePhpError::class);
        /** @phpstan-ignore argument.type */
        \Proto\PipeMath\PipeMath::sum([1, 'bad', 3]);
    }

    public function testIncludeOnlyBypassesRawFileReads(): void
    {
        $file = $this->writeFixture('src/RawRead.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace Proto\RawRead;

            final class RawRead
            {
                /**
                 * @param list<int> $items
                 */
                public static function count(array $items): int
                {
                    return \count($items);
                }
            }
            PHP);

        TypePhpBridge::registerGlobal(includeOnly: true);

        $raw = file_get_contents($file);
        self::assertIsString($raw);
        self::assertStringNotContainsString('RuntimeTypeChecker', $raw);
    }

    public function testThrowsWhenTypePhpNativeStreamWrapperIsRegistered(): void
    {
        $file = $this->writeFixture('src/Conflict.php', "<?php\nreturn 1;\n");

        StreamWrapper::register();
        try {
            TypePhpBridge::registerGlobal();

            $this->expectException(LogicException::class);
            $this->expectExceptionMessage('auto-boot');

            require $file;
        } finally {
            Pipe::reset();
            StreamWrapper::unregister();
        }
    }

    public function testCoexistsWithAstBridgeAndPowerAssertOnSameFile(): void
    {
        $file = $this->writeFixture('src/CombinedPowerAssert.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace Proto\Combined;

            use PHPUnit\Framework\TestCase;
            use StreamPreprocess\PowerAssert\PowerAssertTrait;

            final class CombinedPowerAssert extends TestCase
            {
                use PowerAssertTrait;

                /**
                 * @param array{name: string, count: int} $payload
                 */
                public function checkPayload(array $payload): void
                {
                    $expected = 'world';
                    $this->assert($payload['name'] === $expected, 'name mismatch');
                }
            }
            PHP);

        // TypePhpMiddleware (priority 0) sits OUTSIDE AstMiddleware (priority 1000),
        // so PowerAssertTransformer (priority 100) expands AST first, AstMiddleware flushes it,
        // and then TypePHP injects contract checks and prints with TypePHPPrinter.
        AstBridge::registerGlobal();
        Pipe::transform(new PowerAssertTransformer(), Priority::Instrument, Pattern::ext('php'));
        TypePhpBridge::registerGlobal();

        require_once $file;

        $instance = new \Proto\Combined\CombinedPowerAssert('test');

        // 1. Power Assert diagram works for valid typed input that fails the assertion.
        try {
            $instance->checkPayload(['name' => 'hello', 'count' => 1]);
            self::fail('Expected PowerAssert AssertionFailedError.');
        } catch (AssertionFailedError $e) {
            self::assertStringContainsString('name mismatch', $e->getMessage());
            self::assertStringContainsString('"hello"', $e->getMessage());
            self::assertStringContainsString('"world"', $e->getMessage());
        }

        // 2. TypePHP runtime type error still triggers on invalid array shape.
        $this->expectException(TypePhpError::class);
        $instance->checkPayload(['name' => 'hello', 'count' => 'oops']);
    }

    public function testCoexistsWithUnfinalTransformer(): void
    {
        $baseFile = $this->writeFixture('src/FinalService.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace Proto\UnfinalCombo;

            final class FinalService
            {
                /**
                 * @param positive-int $value
                 */
                public function double(int $value): int
                {
                    return $value * 2;
                }
            }
            PHP);

        $subFile = $this->writeFixture('src/SubService.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace Proto\UnfinalCombo;

            class SubService extends FinalService
            {
            }
            PHP);

        // Run Unfinal OUTSIDE TypePhpMiddleware (priority -50 < 0) so TypePHP still sees `final`,
        // and Unfinal strips `final` from the final source stream using its tokenizer fallback.
        Pipe::middleware(static function (StreamRequest $request, HandlerInterface $handler): StreamResponse {
            $response = $handler->handle($request);

            return (new UnfinalTransformer())->transform($response);
        }, priority: -50, pattern: Pattern::ext('php'));
        TypePhpBridge::registerGlobal(priority: Priority::Normal);

        require_once $baseFile;
        require_once $subFile;

        $service = new \Proto\UnfinalCombo\SubService();
        self::assertSame(10, $service->double(5));

        $this->expectException(TypePhpError::class);
        $service->double(0);
    }

    public function testPreservesLineNumbersAndCoalesceAssignParentheses(): void
    {
        $source = <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace Proto\Lines;

            final class CoalesceBox
            {
                /**
                 * @var int|null
                 */
                public ?int $value = null;

                public function ensure(int $fallback): int
                {
                    $result = ($this->value ??= $fallback) + 1;

                    return $result;
                }

                /**
                 * @param positive-int $x
                 */
                public function checkLine(int $x): int
                {
                    return $x;
                }
            }
            PHP;

        $file = $this->writeFixture('src/CoalesceBox.php', $source);
        $fileContents = file_get_contents($file);
        self::assertIsString($fileContents);
        $originalNewlines = substr_count($fileContents, "\n");

        TypePhpBridge::registerGlobal(includeOnly: true);

        $transformed = $this->transformViaPipeline($file);
        self::assertSame($originalNewlines, substr_count($transformed, "\n"));

        require_once $file;

        $box = new \Proto\Lines\CoalesceBox();
        self::assertSame(6, $box->ensure(5));
        self::assertSame(5, $box->value);
        self::assertSame(3, $box->checkLine(3));

        $this->expectException(TypePhpError::class);
        $box->checkLine(-1);
    }

    public function testWorksWithBuildRunnerWithoutStreamWrapper(): void
    {
        $this->writeFixture('src/BuiltGreeter.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace Proto\Build;

            final class BuiltGreeter
            {
                /**
                 * @param non-empty-string $name
                 */
                public static function greet(string $name): string
                {
                    return 'Hello, ' . $name;
                }
            }
            PHP);

        $pipeline = TypePhpBridge::register(new Pipeline());
        $runner = new BuildRunner($pipeline);
        $outcome = $runner->buildFile(
            $this->tempDir . '/src/BuiltGreeter.php',
            $this->tempDir . '/build/BuiltGreeter.php',
        );

        self::assertSame(BuildFileOutcome::Transformed, $outcome);
        self::assertFalse(StreamWrapper::isRegistered());

        require_once $this->tempDir . '/build/BuiltGreeter.php';

        self::assertSame('Hello, world', \Proto\Build\BuiltGreeter::greet('world'));

        $this->expectException(TypePhpError::class);
        \Proto\Build\BuiltGreeter::greet('');
    }

    public function testWorksWithAutoloaderRunnerWithoutStreamWrapper(): void
    {
        $classFile = $this->writeFixture('src/AutoloadedCalc.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace Proto\Autoload;

            final class AutoloadedCalc
            {
                /**
                 * @param positive-int $n
                 */
                public static function inc(int $n): int
                {
                    return $n + 1;
                }
            }
            PHP);

        $pipeline = TypePhpBridge::register(new Pipeline());
        $runner = new AutoloaderRunner(
            $pipeline,
            static fn (string $class): ?string => $class === \Proto\Autoload\AutoloadedCalc::class ? $classFile : null,
            $this->tempDir . '/cache',
        );
        $runner->register();

        try {
            self::assertFalse(StreamWrapper::isRegistered());
            self::assertSame(2, \Proto\Autoload\AutoloadedCalc::inc(1));

            $this->expectException(TypePhpError::class);
            \Proto\Autoload\AutoloadedCalc::inc(0);
        } finally {
            $runner->unregister();
        }
    }

    public function testCrossFileTypeAliasResolutionDoesNotRecurse(): void
    {
        $aliasFile = $this->writeFixture('src/Types.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace Proto\CrossFile;

            /**
             * @phpstan-type UserShape array{id: positive-int, name: non-empty-string}
             */
            final class Types
            {
            }
            PHP);

        $consumerFile = $this->writeFixture('src/Consumer.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace Proto\CrossFile;

            /**
             * @phpstan-import-type UserShape from Types
             */
            final class Consumer
            {
                /**
                 * @param UserShape $user
                 */
                public static function userName(array $user): string
                {
                    return $user['name'];
                }
            }
            PHP);

        $autoloader = static function (string $class) use ($aliasFile, $consumerFile): void {
            if ($class === \Proto\CrossFile\Types::class) {
                require_once $aliasFile;
            } elseif ($class === \Proto\CrossFile\Consumer::class) {
                require_once $consumerFile;
            }
        };
        spl_autoload_register($autoloader);

        try {
            TypePhpBridge::registerGlobal();

            self::assertSame('Alice', \Proto\CrossFile\Consumer::userName(['id' => 1, 'name' => 'Alice']));

            $this->expectException(TypePhpError::class);
            \Proto\CrossFile\Consumer::userName(['id' => 0, 'name' => 'Alice']);
        } finally {
            spl_autoload_unregister($autoloader);
        }
    }

    public function testReportModeRecordsViolationsWithoutThrowing(): void
    {
        TypePHP::setConfig([
            'enabled' => true,
            'auto_boot' => false,
            'on_violation' => 'report',
            'cache' => false,
            'include' => [$this->tempDir . '/src/**'],
            'exclude' => ['vendor/**', 'cache/**', 'build/**'],
        ]);

        $file = $this->writeFixture('src/ReportTarget.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace Proto\Report;

            final class ReportTarget
            {
                /**
                 * @param positive-int $n
                 */
                public static function accept(int $n): int
                {
                    return $n;
                }
            }
            PHP);

        TypePhpBridge::registerGlobal();

        require_once $file;

        self::assertSame(-5, \Proto\Report\ReportTarget::accept(-5));
        $violations = ViolationCollector::getViolations();
        self::assertCount(1, $violations);
    }

    public function testInvalidatesAstDocumentAttributeAfterReplacingStream(): void
    {
        $file = $this->writeFixture('src/InvalidateAst.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace Proto\AstInvalidate;

            final class InvalidateAst
            {
                /**
                 * @param positive-int $n
                 */
                public static function run(int $n): int
                {
                    return $n;
                }
            }
            PHP);

        $pipeline = new Pipeline();
        $middleware = new TypePhpMiddleware(includeOnly: false);

        $seenAttribute = 'not-run';
        $result = $pipeline
            ->middleware(static function (StreamRequest $request, HandlerInterface $handler) use (&$seenAttribute): StreamResponse {
                $response = $handler->handle($request);
                $seenAttribute = $response->getAttribute(AstDocument::ATTRIBUTE);

                return $response;
            }, priority: -10, pattern: Pattern::ext('php'))
            ->middleware($middleware, priority: 0, pattern: Pattern::ext('php'))
            ->transform(static function (StreamResponse $response): StreamResponse {
                return $response->withAttribute(
                    AstDocument::ATTRIBUTE,
                    new AstDocument(static fn (): string => ''),
                );
            }, priority: -100, pattern: Pattern::ext('php'))
            ->process(
                new StreamRequest($file, 'rb'),
                new class() implements HandlerInterface {
                    public function handle(StreamRequest $request): StreamResponse
                    {
                        $fh = fopen($request->path, 'rb');
                        if ($fh === false) {
                            throw new RuntimeException('Cannot open fixture.');
                        }

                        return StreamResponse::fromResource($fh);
                    }
                },
            );

        self::assertNull($seenAttribute);
        self::assertNull($result->getAttribute(AstDocument::ATTRIBUTE));
    }

    public function testSkipsExcludedBladeAndIgnoreFilePaths(): void
    {
        $bladeFile = $this->writeFixture('src/template.blade.php', "<?php echo 'blade';\n");
        $ignoredFile = $this->writeFixture('src/Ignored.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            // @typephp-ignore-file

            namespace Proto\Ignored;

            final class Ignored
            {
                /**
                 * @param positive-int $n
                 */
                public static function pass(int $n): int
                {
                    return $n;
                }
            }
            PHP);

        $bladeTransformed = $this->transformViaPipeline($bladeFile);
        self::assertStringNotContainsString('RuntimeTypeChecker', $bladeTransformed);

        TypePhpBridge::registerGlobal();
        require_once $ignoredFile;

        // Ignored file must NOT throw even for an invalid positive-int.
        self::assertSame(-42, \Proto\Ignored\Ignored::pass(-42));
    }

    private function writeFixture(string $relativePath, string $contents): string
    {
        $path = $this->tempDir . '/' . $relativePath;
        $dir = \dirname($path);
        if (!is_dir($dir)) {
            mkdir($dir, 0777, true);
        }
        file_put_contents($path, $contents . "\n");
        $real = realpath($path);

        return str_replace('\\', '/', $real !== false ? $real : $path);
    }

    private function transformViaPipeline(string $file): string
    {
        $pipeline = TypePhpBridge::register(new Pipeline());
        $response = $pipeline->process(
            new StreamRequest($file, 'rb'),
            new class() implements HandlerInterface {
                public function handle(StreamRequest $request): StreamResponse
                {
                    $fh = fopen($request->path, 'rb');
                    if ($fh === false) {
                        throw new RuntimeException('Cannot open fixture.');
                    }

                    return StreamResponse::fromResource($fh);
                }
            },
        );

        $stream = $response->getStream();
        $contents = stream_get_contents($stream);
        self::assertIsString($contents);

        return $contents;
    }

    private function removeDirectory(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $entries = scandir($dir);
        if ($entries === false) {
            return;
        }
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . '/' . $entry;
            if (is_dir($path)) {
                $this->removeDirectory($path);
            } elseif (is_file($path)) {
                unlink($path);
            }
        }
        rmdir($dir);
    }
}
