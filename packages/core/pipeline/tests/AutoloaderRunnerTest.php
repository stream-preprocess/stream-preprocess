<?php

declare(strict_types=1);

namespace StreamPreprocess\Pipeline;

use Closure;
use Fiber;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use RuntimeException;
use StreamPreprocess\Pipeline\Internal\AtomicFileWriter;
use StreamPreprocess\Pipeline\Internal\FileLoader;
use StreamPreprocess\Pipeline\Internal\FileWrapperState;
use StreamPreprocess\Pipeline\Internal\FinalStreamContent;
use StreamPreprocess\Pipeline\Internal\FinalStreamInspectorSet;
use StreamPreprocess\Pipeline\Internal\FinalStreamObserver;
use StreamPreprocess\Pipeline\Internal\FinalStreamSnapshot;
use StreamPreprocess\Pipeline\Internal\InspectedSourceWrapper;
use StreamPreprocess\Pipeline\Runner\AutoloaderRunner;
use function array_diff;
use function array_values;
use function class_exists;
use function file_exists;
use function file_get_contents;
use function file_put_contents;
use function fopen;
use function fwrite;
use function is_dir;
use function mkdir;
use function realpath;
use function rewind;
use function rmdir;
use function scandir;
use function spl_autoload_register;
use function spl_autoload_unregister;
use function str_repeat;
use function str_replace;
use function stream_get_contents;
use function stream_get_wrappers;
use function strlen;
use function sys_get_temp_dir;
use function uniqid;
use function unlink;
use function var_export;

#[CoversClass(AutoloaderRunner::class)]
#[UsesClass(AtomicFileWriter::class)]
#[UsesClass(FileLoader::class)]
#[UsesClass(FileStreamWrapper::class)]
#[UsesClass(FinalStreamContent::class)]
#[UsesClass(FinalStreamInspectorSet::class)]
#[UsesClass(FinalStreamObserver::class)]
#[UsesClass(FinalStreamSnapshot::class)]
#[UsesClass(InspectedSourceWrapper::class)]
#[UsesClass(Pipe::class)]
#[UsesClass(Pipeline::class)]
#[UsesClass(Internal\Pipeline::class)]
#[UsesClass(Pattern::class)]
#[UsesClass(Pattern\Ext::class)]
#[UsesClass(Pattern\ExtRegistry::class)]
#[UsesClass(StreamRequest::class)]
#[UsesClass(StreamResponse::class)]
#[RunTestsInSeparateProcesses]
final class AutoloaderRunnerTest extends TestCase
{
    /** @var list<string> */
    private array $temporaryDirectories = [];

    protected function tearDown(): void
    {
        foreach ($this->temporaryDirectories as $directory) {
            $this->removeDirectory($directory);
        }
        $this->temporaryDirectories = [];
    }

    public function testRegisterPrependTransformsMatchedClassBypassesUnmatchedAndDelegatesUnknown(): void
    {
        $sourceDir = $this->createTemporaryDirectory('autoload-runner-src-');
        $cacheDir = $this->createTemporaryDirectory('autoload-runner-cache-');

        $matchedClass = 'StreamPreprocess\\Pipeline\\AutoloadMatchedSample';
        $unmatchedClass = 'StreamPreprocess\\Pipeline\\AutoloadUnmatchedSample';
        $fallbackClass = 'StreamPreprocess\\Pipeline\\AutoloadFallbackSample';

        $matchedFile = $sourceDir . '/AutoloadMatchedSample.php';
        $unmatchedFile = $sourceDir . '/AutoloadUnmatchedSample.inc';
        $fallbackFile = $sourceDir . '/AutoloadFallbackSample.php';

        $this->assertNotFalse(file_put_contents(
            $matchedFile,
            "<?php\nnamespace StreamPreprocess\\Pipeline;\nfinal class AutoloadMatchedSample { public const FILE = __FILE__; }\n",
        ));
        $this->assertNotFalse(file_put_contents(
            $unmatchedFile,
            "<?php\nnamespace StreamPreprocess\\Pipeline;\nfinal class AutoloadUnmatchedSample { public const FILE = __FILE__; }\n",
        ));
        $this->assertNotFalse(file_put_contents(
            $fallbackFile,
            "<?php\nnamespace StreamPreprocess\\Pipeline;\nfinal class AutoloadFallbackSample {}\n",
        ));

        $fallbackInvoked = new class() {
            /** @var list<string> */
            public array $classes = [];
        };
        $fallbackLoader = static function (string $class) use ($fallbackClass, $fallbackFile, $matchedClass, $matchedFile, $fallbackInvoked): void {
            $fallbackInvoked->classes[] = $class;
            if ($class === $fallbackClass) {
                require_once $fallbackFile;
            } elseif ($class === $matchedClass) {
                require_once $matchedFile;
            }
        };

        $classMap = [
            $matchedClass => $matchedFile,
            $unmatchedClass => $unmatchedFile,
        ];
        $pipeline = (new Pipeline())
            ->transform(function (StreamResponse $response): StreamResponse {
                $source = stream_get_contents($response->getStream());
                $this->assertNotFalse($source);

                return $response->withResource($this->memoryStream(str_replace('final class ', 'class ', $source)));
            }, pattern: Pattern::ext('php'));

        $runner = new AutoloaderRunner(
            $pipeline,
            static fn (string $class): string|false => $classMap[$class] ?? false,
            $cacheDir,
        );

        spl_autoload_register($fallbackLoader);
        $this->assertFalse($runner->isRegistered());
        $runner->register();
        // Calling register() twice is idempotent.
        $runner->register();
        $this->assertTrue($runner->isRegistered());
        try {
            $this->assertTrue(class_exists($matchedClass));
            $this->assertTrue(class_exists($unmatchedClass));
            $this->assertTrue(class_exists($fallbackClass));
            $this->assertFalse(class_exists('StreamPreprocess\\Pipeline\\CompletelyMissingSample'));
        } finally {
            $runner->unregister();
            // Calling unregister() twice is safe.
            $runner->unregister();
            spl_autoload_unregister($fallbackLoader);
        }

        $this->assertFalse($runner->isRegistered());
        $this->assertFalse(FileWrapperState::$registered);
        // Matched class was intercepted before fallbackLoader could run.
        $matchedReflection = $this->reflectLoadedClass($matchedClass);
        $this->assertFalse($matchedReflection->isFinal());
        $matchedConstFile = $matchedReflection->getConstant('FILE');
        $this->assertIsString($matchedConstFile);
        $this->assertNotSame(realpath($matchedFile), $matchedConstFile);

        // Unmatched class was required directly from its original path.
        $unmatchedReflection = $this->reflectLoadedClass($unmatchedClass);
        $this->assertTrue($unmatchedReflection->isFinal());
        $this->assertSame(realpath($unmatchedFile), $unmatchedReflection->getConstant('FILE'));

        // Fallback class was delegated to the existing autoloader; matched/unmatched did not leak to fallback.
        $this->assertTrue($this->reflectLoadedClass($fallbackClass)->isFinal());
        $this->assertContains($fallbackClass, $fallbackInvoked->classes);
        $this->assertNotContains($matchedClass, $fallbackInvoked->classes);
        $this->assertNotContains($unmatchedClass, $fallbackInvoked->classes);
    }

    public function testReentrancyDuringTransformDelegatesDependencyWhileTransformingParentClass(): void
    {
        $sourceDir = $this->createTemporaryDirectory('autoload-reenter-src-');
        $cacheDir = $this->createTemporaryDirectory('autoload-reenter-cache-');

        $depClass = 'StreamPreprocess\\Pipeline\\AutoloadTransformDep';
        $parentClass = 'StreamPreprocess\\Pipeline\\AutoloadParentSample';
        $childClass = 'StreamPreprocess\\Pipeline\\AutoloadChildSample';

        $depFile = $sourceDir . '/AutoloadTransformDep.php';
        $parentFile = $sourceDir . '/AutoloadParentSample.php';
        $childFile = $sourceDir . '/AutoloadChildSample.php';

        $this->assertNotFalse(file_put_contents(
            $depFile,
            "<?php\nnamespace StreamPreprocess\\Pipeline;\nfinal class AutoloadTransformDep { public static function strip(string \$s): string { return str_replace('final class ', 'class ', \$s); } }\n",
        ));
        $this->assertNotFalse(file_put_contents(
            $parentFile,
            "<?php\nnamespace StreamPreprocess\\Pipeline;\nfinal class AutoloadParentSample {}\n",
        ));
        $this->assertNotFalse(file_put_contents(
            $childFile,
            "<?php\nnamespace StreamPreprocess\\Pipeline;\nfinal class AutoloadChildSample extends AutoloadParentSample {}\n",
        ));

        $classMap = [
            $depClass => $depFile,
            $parentClass => $parentFile,
            $childClass => $childFile,
        ];
        $composerLikeLoader = static function (string $class) use ($classMap): void {
            if (isset($classMap[$class])) {
                require_once $classMap[$class];
            }
        };

        $pipeline = (new Pipeline())
            ->transform(function (StreamResponse $response) use ($depClass): StreamResponse {
                $source = stream_get_contents($response->getStream());
                $this->assertNotFalse($source);
                // Triggers autoloading of $depClass while inside transform().
                $this->assertTrue(class_exists($depClass));
                /** @var callable(string): string $stripper */
                $stripper = [$depClass, 'strip'];

                return $response->withResource($this->memoryStream($stripper($source)));
            }, pattern: Pattern::ext('php'));

        $runner = new AutoloaderRunner(
            $pipeline,
            static fn (string $class): string|false => $classMap[$class] ?? false,
            $cacheDir,
        );

        spl_autoload_register($composerLikeLoader);
        $runner->register();
        try {
            $this->assertTrue(class_exists($childClass));
        } finally {
            $runner->unregister();
            spl_autoload_unregister($composerLikeLoader);
        }

        // Dependency loaded during transform bypassed preprocessing (remained final).
        $this->assertTrue($this->reflectLoadedClass($depClass)->isFinal());
        // Both child and its parent (loaded during require_once after transform finished) were transformed.
        $this->assertFalse($this->reflectLoadedClass($parentClass)->isFinal());
        $this->assertFalse($this->reflectLoadedClass($childClass)->isFinal());
    }

    public function testContentAddressedCacheAvoidsCollisionsHandlesLongFilenamesAndReturnsFalseWhenUndeclared(): void
    {
        $sourceDir = $this->createTemporaryDirectory('autoload-cache-src-');
        $cacheDir = $this->createTemporaryDirectory('autoload-cache-out-');

        $longBase = str_repeat('a', 200) . '.php';
        $longFile = $sourceDir . '/' . $longBase;
        $longClass = 'StreamPreprocess\\Pipeline\\AutoloadLongFileSample';
        $this->assertNotFalse(file_put_contents(
            $longFile,
            "<?php\nnamespace StreamPreprocess\\Pipeline;\nfinal class AutoloadLongFileSample {}\n",
        ));

        $emptyFile = $sourceDir . '/EmptyDeclaration.php';
        $this->assertNotFalse(file_put_contents($emptyFile, "<?php\n// declares nothing\n"));

        $pipelineA = (new Pipeline())
            ->transform(function (StreamResponse $response): StreamResponse {
                $source = stream_get_contents($response->getStream());
                $this->assertNotFalse($source);

                return $response->withResource($this->memoryStream(str_replace('final class ', 'class ', $source)));
            }, pattern: Pattern::ext('php'));

        $pipelineB = (new Pipeline())
            ->transform(function (StreamResponse $response): StreamResponse {
                $source = stream_get_contents($response->getStream());
                $this->assertNotFalse($source);

                return $response->withResource($this->memoryStream($source . "\n// variant B\n"));
            }, pattern: Pattern::ext('php'));

        $runnerA = new AutoloaderRunner(
            $pipelineA,
            static fn (string $class): ?string => match ($class) {
                $longClass => $longFile,
                'StreamPreprocess\\Pipeline\\MissingDecl' => $emptyFile,
                default => null,
            },
            $cacheDir,
        );
        $runnerB = new AutoloaderRunner(
            $pipelineB,
            static fn (string $class): ?string => $class === 'StreamPreprocess\\Pipeline\\MissingDecl' ? $emptyFile : null,
            $cacheDir,
        );

        $this->assertTrue($runnerA->loadClass($longClass));
        $this->assertFalse($this->reflectLoadedClass($longClass)->isFinal());

        // File included without declaring the requested class returns false, and different transforms use distinct cache entries.
        $this->assertFalse($runnerA->loadClass('StreamPreprocess\\Pipeline\\MissingDecl'));
        $this->assertFalse($runnerB->loadClass('StreamPreprocess\\Pipeline\\MissingDecl'));

        $entries = scandir($cacheDir);
        $this->assertNotFalse($entries);
        $cachedFiles = array_values(array_diff($entries, ['.', '..']));
        $this->assertCount(3, $cachedFiles);
    }

    public function testLoadClassSkipsAlreadyDeclaredClassAndMissingFiles(): void
    {
        $cacheDir = $this->createTemporaryDirectory('autoload-declared-cache-');
        $counter = new class() {
            public int $calls = 0;
        };

        $runner = new AutoloaderRunner(
            new Pipeline(),
            static function (string $class) use ($counter): string {
                ++$counter->calls;

                return '/path/that/does/not/exist.php';
            },
            $cacheDir,
        );

        // Already declared class must not invoke resolver.
        $this->assertFalse($runner->loadClass(self::class));
        $this->assertSame(0, $counter->calls);

        // Missing file returned by resolver delegates safely by returning false.
        $this->assertFalse($runner->loadClass('StreamPreprocess\\Pipeline\\NeverExistsClass'));
        $this->assertSame(1, $counter->calls);
    }

    public function testTransformFailurePropagatesWithoutWritingCacheFile(): void
    {
        $sourceDir = $this->createTemporaryDirectory('autoload-fail-src-');
        $cacheDir = $this->createTemporaryDirectory('autoload-fail-cache-');
        $brokenClass = 'StreamPreprocess\\Pipeline\\AutoloadBrokenSample';
        $brokenFile = $sourceDir . '/AutoloadBrokenSample.php';
        $this->assertNotFalse(file_put_contents($brokenFile, "<?php\nnamespace StreamPreprocess\\Pipeline;\nclass AutoloadBrokenSample {}\n"));

        $pipeline = (new Pipeline())
            ->transform(static function (StreamResponse $response): never {
                $response->getStream();
                throw new RuntimeException('autoload transform failed');
            }, pattern: Pattern::ext('php'));

        $runner = new AutoloaderRunner(
            $pipeline,
            static fn (string $class): ?string => $class === $brokenClass ? $brokenFile : null,
            $cacheDir,
        );

        try {
            $runner->loadClass($brokenClass);
            self::fail('Transform failure must propagate.');
        } catch (RuntimeException $caught) {
            $this->assertSame('autoload transform failed', $caught->getMessage());
        }

        $entries = scandir($cacheDir);
        $this->assertNotFalse($entries);
        $this->assertSame([], array_diff($entries, ['.', '..']));
    }

    public function testConstructorRejectsEmptyOrFileCacheDirectory(): void
    {
        $dir = $this->createTemporaryDirectory('autoload-invalid-cache-');
        $existingFile = $dir . '/not-a-dir';
        $this->assertNotFalse(file_put_contents($existingFile, 'x'));

        try {
            new AutoloaderRunner(new Pipeline(), static fn (string $class): ?string => null, '   ');
            self::fail('Whitespace-only cache directory must be rejected.');
        } catch (InvalidArgumentException $error) {
            $this->assertStringContainsString('must not be empty', $error->getMessage());
        }

        $this->expectException(InvalidArgumentException::class);
        new AutoloaderRunner(new Pipeline(), static fn (string $class): ?string => null, $existingFile);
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

    public function testFinalInspectorFailurePreventsCacheWriteAndClassExecution(): void
    {
        $sourceDir = $this->createTemporaryDirectory('autoload-inspect-src-');
        $cacheDir = $this->createTemporaryDirectory('autoload-inspect-cache-');
        $file = $sourceDir . '/InspectedClass.php';
        $marker = $sourceDir . '/executed.txt';
        $class = 'StreamPreprocess\\Pipeline\\InspectedClass';
        $source = '<?php namespace StreamPreprocess\\Pipeline; \\file_put_contents(' . var_export($marker, true) . ", 'executed'); class InspectedClass {}";
        file_put_contents($file, $source);
        $state = new class() {
            public bool $reject = true;

            public int $calls = 0;
        };
        $inspectors = new FinalStreamInspectorSet();
        $inspectors->register(static function (StreamRequest $request, FinalStreamContent $content) use ($state, $source): void {
            ++$state->calls;
            if ($content->readAll(4096) !== $source) {
                throw new RuntimeException('wrong final content');
            }
            if ($state->reject) {
                throw new RuntimeException('class rejected');
            }
        }, static function (StreamRequest $request): void {});
        $pipeline = (new Pipeline())->before(static fn (StreamRequest $request): StreamRequest => $request, pattern: Pattern::ext('php'));
        $runner = new AutoloaderRunner($pipeline, static fn (string $name): string => $file, $cacheDir, $inspectors);
        try {
            $runner->loadClass($class);
            self::fail('Expected inspection to prevent class loading.');
        } catch (RuntimeException $exception) {
            $this->assertSame('class rejected', $exception->getMessage());
        }
        $this->assertFalse(class_exists($class, false));
        $this->assertFalse(file_exists($marker));
        $entries = scandir($cacheDir);
        $this->assertNotFalse($entries);
        $this->assertSame([], array_values(array_diff($entries, ['.', '..'])));
        $state->reject = false;
        $this->assertTrue($runner->loadClass($class));
        $this->assertTrue(file_exists($marker));
        $this->assertSame(2, $state->calls);
    }

    public function testUnmatchedClassIsInspectedBeforeExecutionWhenInspectorsArePresent(): void
    {
        $sourceDir = $this->createTemporaryDirectory('autoload-inspect-unmatched-src-');
        $cacheDir = $this->createTemporaryDirectory('autoload-inspect-unmatched-cache-');
        $file = $sourceDir . '/UnmatchedInspected.php';
        $marker = $sourceDir . '/executed.txt';
        $class = 'StreamPreprocess\\Pipeline\\UnmatchedInspected';
        $source = '<?php namespace StreamPreprocess\\Pipeline; \\file_put_contents(' . var_export($marker, true) . ", 'executed'); class UnmatchedInspected {}";
        file_put_contents($file, $source);
        $state = new class() {
            public bool $reject = true;
        };
        $inspectors = new FinalStreamInspectorSet();
        $inspectors->register(static function (StreamRequest $request, FinalStreamContent $content) use ($source, $state): void {
            if ($content->readAll(4096) !== $source) {
                throw new RuntimeException('wrong unmatched content');
            }
            if ($state->reject) {
                throw new RuntimeException('unmatched rejected');
            }
        }, static function (StreamRequest $request): void {});
        $runner = new AutoloaderRunner(new Pipeline(), static fn (string $name): string => $file, $cacheDir, $inspectors);
        try {
            $runner->loadClass($class);
            self::fail('Expected inspection to prevent unmatched class loading.');
        } catch (RuntimeException $exception) {
            $this->assertSame('unmatched rejected', $exception->getMessage());
        }
        $this->assertFalse(class_exists($class, false));
        $this->assertFalse(file_exists($marker));
        $entries = scandir($cacheDir);
        $this->assertNotFalse($entries);
        $this->assertSame([], array_values(array_diff($entries, ['.', '..'])));
        $state->reject = false;
        $this->assertTrue($runner->loadClass($class));
        $this->assertTrue(file_exists($marker));
        $reflection = $this->reflectLoadedClass($class);
        $this->assertSame(realpath($file), $reflection->getFileName());
    }

    public function testFailedInspectionDoesNotModifyOrExecuteAnExistingCacheFile(): void
    {
        $sourceDir = $this->createTemporaryDirectory('autoload-inspect-rejected-src-');
        $cacheDir = $this->createTemporaryDirectory('autoload-inspect-rejected-cache-');
        $file = $sourceDir . '/RejectedCache.php';
        $marker = $sourceDir . '/executed.txt';
        $class = 'StreamPreprocess\\Pipeline\\RejectedCache';
        $source = "<?php namespace StreamPreprocess\\Pipeline; class RejectedCache {}";
        $stale = '<?php \\file_put_contents(' . var_export($marker, true) . ", 'executed');";
        file_put_contents($file, $source);
        $inspectors = new FinalStreamInspectorSet();
        $inspectors->register(static function (StreamRequest $request, FinalStreamContent $content): void {
            throw new RuntimeException('cache inspection rejected');
        }, static function (StreamRequest $request): void {});
        $runner = new AutoloaderRunner(new Pipeline(), static fn (string $name): string => $file, $cacheDir, $inspectors);
        $cachePath = Closure::bind(static function (AutoloaderRunner $runner, string $file, string $contents): string {
            return $runner->cachedFilePath($file, $contents);
        }, null, AutoloaderRunner::class);
        $cachedFile = $cachePath($runner, $file, $source);
        file_put_contents($cachedFile, $stale);
        try {
            $runner->loadClass($class);
            self::fail('Expected inspection to prevent cached class loading.');
        } catch (RuntimeException $exception) {
            $this->assertSame('cache inspection rejected', $exception->getMessage());
        }
        $this->assertFalse(class_exists($class, false));
        $this->assertFalse(file_exists($marker));
        $this->assertSame($stale, file_get_contents($cachedFile));
    }

    public function testInspectedOutputReplacesAnExistingCacheFileBeforeExecution(): void
    {
        $sourceDir = $this->createTemporaryDirectory('autoload-inspect-stale-src-');
        $cacheDir = $this->createTemporaryDirectory('autoload-inspect-stale-cache-');
        $file = $sourceDir . '/InspectedCache.php';
        $class = 'StreamPreprocess\\Pipeline\\InspectedCache';
        $source = "<?php namespace StreamPreprocess\\Pipeline; class InspectedCache { public const FLAG = 'verified'; }";
        $stale = "<?php namespace StreamPreprocess\\Pipeline; class InspectedCache { public const FLAG = 'stale'; }";
        file_put_contents($file, $source);
        $inspectors = new FinalStreamInspectorSet();
        $inspectors->register(static function (StreamRequest $request, FinalStreamContent $content) use ($source): void {
            if ($content->readAll(4096) !== $source) {
                throw new RuntimeException('wrong final content');
            }
        }, static function (StreamRequest $request): void {});
        $pipeline = (new Pipeline())->before(static fn (StreamRequest $request): StreamRequest => $request, pattern: Pattern::ext('php'));
        $runner = new AutoloaderRunner($pipeline, static fn (string $name): string => $file, $cacheDir, $inspectors);
        $cachePath = Closure::bind(static function (AutoloaderRunner $runner, string $file, string $contents): string {
            return $runner->cachedFilePath($file, $contents);
        }, null, AutoloaderRunner::class);
        $cachedFile = $cachePath($runner, $file, $source);
        file_put_contents($cachedFile, $stale);
        $this->assertTrue($runner->loadClass($class));
        $this->assertSame($source, file_get_contents($cachedFile));
        $reflection = $this->reflectLoadedClass($class);
        $this->assertSame('verified', $reflection->getConstant('FLAG'));
    }

    public function testInspectedSourceRetainsIdentityAndRequireOnce(): void
    {
        $dir = $this->createTemporaryDirectory('inspected-identity-');
        $file = $dir . '/Identity.php';
        $source = <<<'PHP'
<?php
namespace StreamPreprocess\Pipeline;
$GLOBALS['identityExecutions'] = ($GLOBALS['identityExecutions'] ?? 0) + 1;
class InspectedIdentity { public const FILE = __FILE__; public const DIR = __DIR__; }
PHP;
        file_put_contents($file, $source);
        $inspectors = new FinalStreamInspectorSet();
        $inspectors->register(static function (StreamRequest $request, FinalStreamContent $content) use ($source): void {
            if ($content->readAll(4096) !== $source) {
                throw new RuntimeException('Unexpected source');
            }
        }, static function (StreamRequest $request): void {});
        $runner = new AutoloaderRunner(new Pipeline(), static fn (string $name): string => $file, $dir, $inspectors);
        $before = stream_get_wrappers();
        $this->assertTrue($runner->loadClass('StreamPreprocess\\Pipeline\\InspectedIdentity'));
        $reflection = $this->reflectLoadedClass('StreamPreprocess\\Pipeline\\InspectedIdentity');
        $this->assertSame(realpath($file), $reflection->getConstant('FILE'));
        $this->assertSame(realpath($dir), $reflection->getConstant('DIR'));
        $this->assertSame(realpath($file), $reflection->getFileName());
        require_once $file;
        require_once $dir . '/./Identity.php';
        $this->assertSame(1, $GLOBALS['identityExecutions']);
        $this->assertSame($before, stream_get_wrappers());
    }

    public function testOriginalAlreadyRequiredKeepsRequireOnceIdentity(): void
    {
        $dir = $this->createTemporaryDirectory('inspected-already-loaded-');
        $file = $dir . '/Already.php';
        file_put_contents($file, '<?php $GLOBALS["alreadyExecutions"] = ($GLOBALS["alreadyExecutions"] ?? 0) + 1;');
        require_once $file;
        $inspectors = new FinalStreamInspectorSet();
        $inspectors->register(static function (StreamRequest $request, FinalStreamContent $content): void {}, static function (StreamRequest $request): void {});
        $runner = new AutoloaderRunner(new Pipeline(), static fn (string $name): string => $file, $dir, $inspectors);
        $before = stream_get_wrappers();
        $this->assertFalse($runner->loadClass('UnspecifiedClass'));
        $this->assertSame(1, $GLOBALS['alreadyExecutions']);
        $this->assertSame($before, stream_get_wrappers());
    }

    public function testNestedAutoloadAndSuspendedFiberKeepSnapshotsIndependent(): void
    {
        $dir = $this->createTemporaryDirectory('inspected-nested-');
        $parent = $dir . '/Parent.php';
        $child = $dir . '/Child.php';
        $other = $dir . '/Other.php';
        file_put_contents($parent, '<?php namespace StreamPreprocess\\Pipeline; class InspectedParent { public const FILE = __FILE__; }');
        file_put_contents($child, '<?php namespace StreamPreprocess\\Pipeline; \\Fiber::suspend("loading"); class InspectedChild extends InspectedParent { public const CHILD_FILE = __FILE__; }');
        file_put_contents($other, '<?php namespace StreamPreprocess\\Pipeline; class InspectedOther { public const FILE = __FILE__; }');
        $files = [
            'StreamPreprocess\\Pipeline\\InspectedParent' => $parent,
            'StreamPreprocess\\Pipeline\\InspectedChild' => $child,
            'StreamPreprocess\\Pipeline\\InspectedOther' => $other,
        ];
        $seen = new class() {
            /** @var list<string> */
            public array $paths = [];
        };
        $inspectors = new FinalStreamInspectorSet();
        $inspectors->register(static function (StreamRequest $request, FinalStreamContent $content) use ($seen): void {
            $seen->paths[] = $content->readAll(4096);
        }, static function (StreamRequest $request): void {});
        $runner = new AutoloaderRunner(new Pipeline(), static fn (string $name): ?string => $files[$name] ?? null, $dir, $inspectors);
        $before = stream_get_wrappers();
        $runner->register();
        try {
            $fiber = new Fiber(static fn (): bool => class_exists('StreamPreprocess\\Pipeline\\InspectedChild'));
            $this->assertSame('loading', $fiber->start());
            $this->assertTrue(class_exists('StreamPreprocess\\Pipeline\\InspectedOther'));
            $fiber->resume();
            $this->assertTrue($fiber->getReturn());
            $this->assertSame(realpath($parent), $this->reflectLoadedClass('StreamPreprocess\\Pipeline\\InspectedParent')->getConstant('FILE'));
            $this->assertSame(realpath($child), $this->reflectLoadedClass('StreamPreprocess\\Pipeline\\InspectedChild')->getConstant('CHILD_FILE'));
            $this->assertSame(realpath($other), $this->reflectLoadedClass('StreamPreprocess\\Pipeline\\InspectedOther')->getConstant('FILE'));
            $this->assertCount(3, $seen->paths);
        } finally {
            $runner->unregister();
        }
        $this->assertSame($before, stream_get_wrappers());
    }

    public function testInspectedSourceExceptionCleansUpWrapper(): void
    {
        $dir = $this->createTemporaryDirectory('inspected-throw-');
        $file = $dir . '/Throw.php';
        file_put_contents($file, '<?php throw new \\RuntimeException("source failed");');
        $inspectors = new FinalStreamInspectorSet();
        $inspectors->register(static function (StreamRequest $request, FinalStreamContent $content): void {}, static function (StreamRequest $request): void {});
        $runner = new AutoloaderRunner(new Pipeline(), static fn (string $name): string => $file, $dir, $inspectors);
        $before = stream_get_wrappers();
        try {
            $runner->loadClass('MissingThrowClass');
            self::fail('Expected source exception.');
        } catch (RuntimeException $exception) {
            $this->assertSame('source failed', $exception->getMessage());
        }
        $this->assertSame($before, stream_get_wrappers());
    }

    private function createTemporaryDirectory(string $prefix): string
    {
        $directory = sys_get_temp_dir() . '/' . $prefix . uniqid('', true);
        $this->assertTrue(mkdir($directory, 0777, true));
        $this->temporaryDirectories[] = $directory;

        return $directory;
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

    /**
     * @return resource
     */
    private function memoryStream(string $contents): mixed
    {
        $stream = fopen('php://temp', 'w+');
        $this->assertNotFalse($stream);
        $this->assertSame(strlen($contents), fwrite($stream, $contents));
        $this->assertTrue(rewind($stream));

        return $stream;
    }
}
