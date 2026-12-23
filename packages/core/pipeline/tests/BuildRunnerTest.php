<?php

declare(strict_types=1);

namespace StreamPreprocess\Pipeline;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use StreamPreprocess\Pipeline\Internal\AtomicFileWriter;
use StreamPreprocess\Pipeline\Internal\FileLoader;
use StreamPreprocess\Pipeline\Internal\FileWrapperState;
use StreamPreprocess\Pipeline\Internal\FinalStreamContent;
use StreamPreprocess\Pipeline\Internal\FinalStreamInspectorSet;
use StreamPreprocess\Pipeline\Internal\FinalStreamObserver;
use StreamPreprocess\Pipeline\Internal\FinalStreamSnapshot;
use StreamPreprocess\Pipeline\Runner\BuildFileOutcome;
use StreamPreprocess\Pipeline\Runner\BuildResult;
use StreamPreprocess\Pipeline\Runner\BuildRunner;
use StreamPreprocess\Pipeline\Runner\UnmatchedFilePolicy;
use function array_diff;
use function array_values;
use function basename;
use function chmod;
use function dirname;
use function file_exists;
use function file_get_contents;
use function file_put_contents;
use function fileperms;
use function fopen;
use function fwrite;
use function is_dir;
use function is_int;
use function is_resource;
use function mkdir;
use function rewind;
use function rmdir;
use function scandir;
use function str_replace;
use function stream_context_create;
use function stream_get_contents;
use function strlen;
use function sys_get_temp_dir;
use function umask;
use function uniqid;
use function unlink;

#[CoversClass(BuildRunner::class)]
#[CoversClass(BuildResult::class)]
#[CoversClass(AtomicFileWriter::class)]
#[CoversClass(FileLoader::class)]
#[UsesClass(FileStreamWrapper::class)]
#[UsesClass(FinalStreamContent::class)]
#[UsesClass(FinalStreamInspectorSet::class)]
#[UsesClass(FinalStreamObserver::class)]
#[UsesClass(FinalStreamSnapshot::class)]
#[UsesClass(Pipe::class)]
#[UsesClass(Pipeline::class)]
#[UsesClass(Internal\Pipeline::class)]
#[UsesClass(Pattern::class)]
#[UsesClass(Pattern\Ext::class)]
#[UsesClass(Pattern\ExtRegistry::class)]
#[UsesClass(Pattern\Suffix::class)]
#[UsesClass(StreamRequest::class)]
#[UsesClass(StreamResponse::class)]
final class BuildRunnerTest extends TestCase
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

    public function testBuildDirectoryTransformsMatchedFilesAndCopiesUnmatchedFilesDeterministically(): void
    {
        $sourceDir = $this->createTemporaryDirectory('build-runner-src-');
        $targetDir = $this->createTemporaryDirectory('build-runner-out-');
        $this->assertTrue(mkdir($sourceDir . '/Nested', 0777, true));

        $this->assertNotFalse(file_put_contents($sourceDir . '/Zeta.php', '<?php final class Zeta {}'));
        $this->assertNotFalse(file_put_contents($sourceDir . '/Nested/Alpha.php', '<?php final class Alpha {}'));
        $this->assertNotFalse(file_put_contents($sourceDir . '/Nested/view.blade.php', '<div>{{ $v }}</div>'));
        $this->assertNotFalse(file_put_contents($sourceDir . '/config.json', '{"env":"prod"}'));

        $pipeline = (new Pipeline())
            ->exclude('php', '.blade.php')
            ->transform(function (StreamResponse $response): StreamResponse {
                $contents = stream_get_contents($response->getStream());
                $this->assertNotFalse($contents);

                return $response->withResource($this->memoryStream(str_replace('final class ', 'class ', $contents)));
            }, pattern: Pattern::ext('php'));

        $runner = new BuildRunner($pipeline);
        $result = $runner->buildDirectory($sourceDir, $targetDir);

        $this->assertFalse(FileWrapperState::$registered);
        $this->assertSame(['Nested/Alpha.php', 'Zeta.php'], $result->transformed);
        $this->assertSame(['Nested/view.blade.php', 'config.json'], $result->copied);
        $this->assertSame([], $result->skipped);

        $this->assertSame('<?php class Alpha {}', file_get_contents($targetDir . '/Nested/Alpha.php'));
        $this->assertSame('<?php class Zeta {}', file_get_contents($targetDir . '/Zeta.php'));
        $this->assertSame('<div>{{ $v }}</div>', file_get_contents($targetDir . '/Nested/view.blade.php'));
        $this->assertSame('{"env":"prod"}', file_get_contents($targetDir . '/config.json'));
    }

    public function testBuildDirectoryWithSkipPolicyOmitsUnmatchedFiles(): void
    {
        $sourceDir = $this->createTemporaryDirectory('build-skip-src-');
        $targetDir = $this->createTemporaryDirectory('build-skip-out-');

        $this->assertNotFalse(file_put_contents($sourceDir . '/Service.php', '<?php final class Service {}'));
        $this->assertNotFalse(file_put_contents($sourceDir . '/view.blade.php', '<div>blade</div>'));
        $this->assertNotFalse(file_put_contents($sourceDir . '/readme.txt', 'hello'));

        $pipeline = (new Pipeline())
            ->exclude('php', '.blade.php')
            ->transform(function (StreamResponse $response): StreamResponse {
                $contents = stream_get_contents($response->getStream());
                $this->assertNotFalse($contents);

                return $response->withResource($this->memoryStream(str_replace('final class ', 'class ', $contents)));
            }, pattern: Pattern::ext('php'));

        $runner = new BuildRunner($pipeline, UnmatchedFilePolicy::Skip);
        $result = $runner->buildDirectory($sourceDir, $targetDir);

        $this->assertSame(['Service.php'], $result->transformed);
        $this->assertSame([], $result->copied);
        $this->assertSame(['readme.txt', 'view.blade.php'], $result->skipped);

        $this->assertSame('<?php class Service {}', file_get_contents($targetDir . '/Service.php'));
        $this->assertFalse(file_exists($targetDir . '/view.blade.php'));
        $this->assertFalse(file_exists($targetDir . '/readme.txt'));
    }

    public function testBuildFileSupportsSingleFileRebuildAndPreservesExistingTargetOnFailure(): void
    {
        $sourceDir = $this->createTemporaryDirectory('build-file-src-');
        $targetDir = $this->createTemporaryDirectory('build-file-out-');
        $sourceFile = $sourceDir . '/Item.php';
        $targetFile = $targetDir . '/deep/Item.php';

        $this->assertNotFalse(file_put_contents($sourceFile, '<?php final class Item {}'));

        $pipeline = (new Pipeline())
            ->transform(function (StreamResponse $response): StreamResponse {
                $contents = stream_get_contents($response->getStream());
                $this->assertNotFalse($contents);

                return $response->withResource($this->memoryStream(str_replace('final class ', 'class ', $contents)));
            }, pattern: Pattern::ext('php'));

        $runner = new BuildRunner($pipeline);
        $this->assertSame(BuildFileOutcome::Transformed, $runner->buildFile($sourceFile, $targetFile));
        $this->assertSame('<?php class Item {}', file_get_contents($targetFile));

        // Rebuild overwrites atomically with new contents.
        $this->assertNotFalse(file_put_contents($sourceFile, '<?php final class Item { public const V = 2; }'));
        $this->assertSame(BuildFileOutcome::Transformed, $runner->buildFile($sourceFile, $targetFile));
        $this->assertSame('<?php class Item { public const V = 2; }', file_get_contents($targetFile));

        // Failed rebuild leaves existing target intact and leaves no temp files behind.
        $failingPipeline = (new Pipeline())
            ->transform(static function (StreamResponse $response): never {
                $response->getStream();
                throw new RuntimeException('boom');
            }, pattern: Pattern::ext('php'));

        $failingRunner = new BuildRunner($failingPipeline);
        try {
            $failingRunner->buildFile($sourceFile, $targetFile);
            self::fail('Transform exception must propagate.');
        } catch (RuntimeException $caught) {
            $this->assertSame('boom', $caught->getMessage());
        }

        $this->assertSame('<?php class Item { public const V = 2; }', file_get_contents($targetFile));
        $entries = scandir($targetDir . '/deep');
        $this->assertNotFalse($entries);
        $this->assertSame(['Item.php'], array_values(array_diff($entries, ['.', '..'])));
    }

    public function testBuildFileRejectsMissingSourceAndSameTargetPath(): void
    {
        $sourceDir = $this->createTemporaryDirectory('build-invalid-file-');
        $existingFile = $sourceDir . '/Example.php';
        $this->assertNotFalse(file_put_contents($existingFile, '<?php'));

        $runner = new BuildRunner(new Pipeline());

        try {
            $runner->buildFile($sourceDir . '/Missing.php', $sourceDir . '/Out.php');
            self::fail('Missing source file must be rejected.');
        } catch (InvalidArgumentException $error) {
            $this->assertStringContainsString('not a readable file', $error->getMessage());
        }

        try {
            $runner->buildFile($existingFile, $existingFile);
            self::fail('In-place overwrite must be rejected.');
        } catch (InvalidArgumentException $error) {
            $this->assertStringContainsString('must not be the same', $error->getMessage());
        }

        try {
            $runner->buildFile($existingFile, '   ');
            self::fail('Empty target path must be rejected.');
        } catch (InvalidArgumentException $error) {
            $this->assertStringContainsString('must not be empty', $error->getMessage());
        }

        try {
            $runner->buildFile($existingFile, $sourceDir);
            self::fail('Directory target path must be rejected.');
        } catch (InvalidArgumentException $error) {
            $this->assertStringContainsString('must not be a directory', $error->getMessage());
        }
    }

    public function testBuildDirectoryRejectsMissingSourceInvalidTargetAndDotDotNesting(): void
    {
        $sourceDir = $this->createTemporaryDirectory('build-invalid-dir-');
        $existingFile = $sourceDir . '/file.txt';
        $this->assertNotFalse(file_put_contents($existingFile, 'x'));
        $runner = new BuildRunner(new Pipeline());

        try {
            $runner->buildDirectory($sourceDir . '/does-not-exist', $sourceDir . '/out');
            self::fail('Missing source directory must be rejected.');
        } catch (InvalidArgumentException $error) {
            $this->assertStringContainsString('does not exist', $error->getMessage());
        }

        try {
            $runner->buildDirectory($sourceDir, '  ');
            self::fail('Empty target directory must be rejected.');
        } catch (InvalidArgumentException $error) {
            $this->assertStringContainsString('must not be empty', $error->getMessage());
        }

        try {
            $runner->buildDirectory($sourceDir, $existingFile);
            self::fail('File target directory must be rejected.');
        } catch (InvalidArgumentException $error) {
            $this->assertStringContainsString('existing file', $error->getMessage());
        }

        try {
            $runner->buildDirectory($sourceDir, $sourceDir);
            self::fail('Same source and target directory must be rejected.');
        } catch (InvalidArgumentException $error) {
            $this->assertStringContainsString('must not be the same', $error->getMessage());
        }

        try {
            $runner->buildDirectory($sourceDir, $sourceDir . '/nested/build');
            self::fail('Target directory inside source directory must be rejected.');
        } catch (InvalidArgumentException $error) {
            $this->assertStringContainsString('must not be the same', $error->getMessage());
        }

        // Dot-dot traversal through a non-existent sibling back into sourceDir must also be rejected.
        $traversalTarget = dirname($sourceDir) . '/nonexistent/../' . basename($sourceDir) . '/out';
        try {
            $runner->buildDirectory($sourceDir, $traversalTarget);
            self::fail('Dot-dot traversal back into source directory must be rejected.');
        } catch (InvalidArgumentException $error) {
            $this->assertStringContainsString('must not be the same', $error->getMessage());
        }
    }

    public function testBuildDirectoryAllowsDotDotEscapeOutsideSourceDirectory(): void
    {
        $sourceDir = $this->createTemporaryDirectory('build-escape-src-');
        $outsideTarget = dirname($sourceDir) . '/build-escape-out-' . uniqid('', true);
        $this->temporaryDirectories[] = $outsideTarget;

        $runner = new BuildRunner(new Pipeline());
        $result = $runner->buildDirectory($sourceDir, $sourceDir . '/nonexistent/../../' . basename($outsideTarget));

        $this->assertTrue(is_dir($outsideTarget));
        $this->assertSame([], $result->transformed);
    }

    public function testBuildPreservesCopyPermissionsRespectsUmaskAndCleansTempFileOnRenameFailure(): void
    {
        $sourceDir = $this->createTemporaryDirectory('build-perms-src-');
        $targetDir = $this->createTemporaryDirectory('build-perms-out-');
        $script = $sourceDir . '/console';
        $phpFile = $sourceDir . '/App.php';
        $this->assertNotFalse(file_put_contents($script, "#!/usr/bin/env php\n"));
        $this->assertTrue(chmod($script, 0755));
        $this->assertNotFalse(file_put_contents($phpFile, '<?php final class App {}'));

        $previousUmask = umask(0022);
        try {
            $pipeline = (new Pipeline())
                ->transform(function (StreamResponse $response): StreamResponse {
                    $contents = stream_get_contents($response->getStream());
                    $this->assertNotFalse($contents);

                    return $response->withResource($this->memoryStream(str_replace('final class ', 'class ', $contents)));
                }, pattern: Pattern::ext('php'));

            $runner = new BuildRunner($pipeline);
            $this->assertSame(BuildFileOutcome::Copied, $runner->buildFile($script, $targetDir . '/console'));
            $this->assertSame(BuildFileOutcome::Transformed, $runner->buildFile($phpFile, $targetDir . '/App.php'));

            $copiedPerms = fileperms($targetDir . '/console');
            $builtPerms = fileperms($targetDir . '/App.php');
            $this->assertTrue(is_int($copiedPerms));
            $this->assertTrue(is_int($builtPerms));
            $this->assertSame(0755, $copiedPerms & 0777);
            $this->assertSame(0644, $builtPerms & 0777);
        } finally {
            umask($previousUmask);
        }

        // Verify AtomicFileWriter cleans up temp file when rename fails (target is an existing directory).
        $blockingDir = $targetDir . '/blocking';
        $this->assertTrue(mkdir($blockingDir));
        try {
            AtomicFileWriter::write($blockingDir, 'data');
            self::fail('Writing over an existing directory must fail.');
        } catch (RuntimeException $error) {
            $this->assertStringContainsString('Unable to move file', $error->getMessage());
        }
        $entries = scandir($targetDir);
        $this->assertNotFalse($entries);
        $this->assertSame(['App.php', 'blocking', 'console'], array_values(array_diff($entries, ['.', '..'])));
    }

    public function testBuildRunnerBypassesActiveGlobalPipeWrapper(): void
    {
        $sourceDir = $this->createTemporaryDirectory('build-bypass-src-');
        $targetDir = $this->createTemporaryDirectory('build-bypass-out-');
        $phpFile = $sourceDir . '/Sample.php';
        $txtFile = $sourceDir . '/note.txt';
        $this->assertNotFalse(file_put_contents($phpFile, 'base'));
        $this->assertNotFalse(file_put_contents($txtFile, 'plain'));

        Pipe::transform(function (StreamResponse $response): StreamResponse {
            $contents = stream_get_contents($response->getStream());
            $this->assertNotFalse($contents);

            return $response->withResource($this->memoryStream($contents . ':global'));
        }, pattern: Pattern::suffix($phpFile));
        Pipe::transform(function (StreamResponse $response): StreamResponse {
            $contents = stream_get_contents($response->getStream());
            $this->assertNotFalse($contents);

            return $response->withResource($this->memoryStream($contents . ':global'));
        }, pattern: Pattern::suffix($txtFile));

        try {
            $pipeline = (new Pipeline())
                ->transform(function (StreamResponse $response): StreamResponse {
                    $contents = stream_get_contents($response->getStream());
                    $this->assertNotFalse($contents);

                    return $response->withResource($this->memoryStream($contents . ':local'));
                }, pattern: Pattern::ext('php'));

            $runner = new BuildRunner($pipeline);
            $runner->buildDirectory($sourceDir, $targetDir);

            $this->assertSame('base:local', file_get_contents($targetDir . '/Sample.php'));
            $this->assertSame('plain', file_get_contents($targetDir . '/note.txt'));
        } finally {
            Pipe::reset();
        }
    }

    public function testBuildDirectoryCreatesNonExistentSiblingTargetForEmptySource(): void
    {
        $sourceDir = $this->createTemporaryDirectory('build-sibling-');
        $siblingTarget = $sourceDir . '-out';
        $this->temporaryDirectories[] = $siblingTarget;

        $runner = new BuildRunner(new Pipeline());
        $result = $runner->buildDirectory($sourceDir, $siblingTarget);

        $this->assertTrue(is_dir($siblingTarget));
        $this->assertSame([], $result->transformed);
        $this->assertSame([], $result->copied);
        $this->assertSame([], $result->skipped);
    }

    public function testFileLoaderOpensLazilySupportsContextClosesAllAndThrowsOnMissingFile(): void
    {
        $sourceDir = $this->createTemporaryDirectory('file-loader-');
        $file = $sourceDir . '/data.txt';
        $this->assertNotFalse(file_put_contents($file, 'hello'));

        $loader = new FileLoader();
        $context = stream_context_create([]);
        $response = $loader->handle(new StreamRequest($file, 'rb', context: $context));
        $stream = $response->getStream();
        $this->assertTrue(is_resource($stream));
        $this->assertSame('hello', stream_get_contents($stream));

        $loader->closeAll();
        $this->assertFalse(is_resource($stream));

        $missingResponse = $loader->handle(new StreamRequest($sourceDir . '/missing.txt', 'rb'));
        $this->expectException(RuntimeException::class);
        $missingResponse->getStream();
    }

    public function testFinalInspectorFailurePreservesExistingTargetAndStopsLaterInspectors(): void
    {
        $sourceDir = $this->createTemporaryDirectory('build-inspect-src-');
        $targetDir = $this->createTemporaryDirectory('build-inspect-target-');
        $source = $sourceDir . '/source.php';
        $target = $targetDir . '/target.php';
        file_put_contents($source, 'source');
        file_put_contents($target, 'existing');
        $events = new class() {
            /** @var list<string> */
            public array $items = [];
        };
        $pipeline = (new Pipeline())->middleware(function (StreamRequest $request, HandlerInterface $next): StreamResponse {
            $response = $next->handle($request);

            return $response->withResource($this->memoryStream('final output'));
        });
        $inspectors = new FinalStreamInspectorSet();
        $inspectors->register(static function (StreamRequest $request, FinalStreamContent $content) use ($events, $source): void {
            $events->items[] = $request->path === $source ? $content->readAll(20) : 'wrong path';
            throw new RuntimeException('inspection rejected');
        }, static function (StreamRequest $request) use ($events): void {
            $events->items[] = 'first failed';
        });
        $inspectors->register(static function (StreamRequest $request, FinalStreamContent $content) use ($events): void {
            $events->items[] = 'unexpected inspection';
        }, static function (StreamRequest $request) use ($events): void {
            $events->items[] = 'second failed';
        });
        $runner = new BuildRunner($pipeline, inspectors: $inspectors);
        try {
            $runner->buildFile($source, $target);
            self::fail('Expected inspection to prevent the write.');
        } catch (RuntimeException $exception) {
            $this->assertSame('inspection rejected', $exception->getMessage());
        }
        $this->assertSame('existing', file_get_contents($target));
        $this->assertSame(['final output', 'first failed', 'second failed'], $events->items);
        $entries = scandir($targetDir);
        $this->assertNotFalse($entries);
        $this->assertSame(['target.php'], array_values(array_diff($entries, ['.', '..'])));
    }

    public function testUnmatchedCopyIsInspectedAndSkipHasNoOutputToInspect(): void
    {
        $sourceDir = $this->createTemporaryDirectory('build-inspect-copy-src-');
        $targetDir = $this->createTemporaryDirectory('build-inspect-copy-out-');
        $source = $sourceDir . '/source.txt';
        $target = $targetDir . '/target.txt';
        file_put_contents($source, 'unmatched');
        $this->assertTrue(chmod($source, 0751));
        $state = new class() {
            public bool $reject = true;

            public int $calls = 0;
        };
        $inspectors = new FinalStreamInspectorSet();
        $inspectors->register(static function (StreamRequest $request, FinalStreamContent $content) use ($state): void {
            ++$state->calls;
            if ($content->readAll(20) !== 'unmatched') {
                throw new RuntimeException('unexpected content');
            }
            if ($state->reject) {
                throw new RuntimeException('copy rejected');
            }
        }, static function (StreamRequest $request): void {});
        $copyRunner = new BuildRunner(new Pipeline(), inspectors: $inspectors);
        try {
            $copyRunner->buildFile($source, $target);
            self::fail('Expected inspection to reject the copy.');
        } catch (RuntimeException $exception) {
            $this->assertSame('copy rejected', $exception->getMessage());
        }
        $this->assertFalse(file_exists($target));
        $state->reject = false;
        $this->assertSame(BuildFileOutcome::Copied, $copyRunner->buildFile($source, $target));
        $this->assertSame('unmatched', file_get_contents($target));
        $sourcePermissions = fileperms($source);
        $targetPermissions = fileperms($target);
        $this->assertIsInt($sourcePermissions);
        $this->assertIsInt($targetPermissions);
        $this->assertSame($sourcePermissions & 0777, $targetPermissions & 0777);
        $skip = new BuildRunner(new Pipeline(), UnmatchedFilePolicy::Skip, $inspectors);
        $this->assertSame(BuildFileOutcome::Skipped, $skip->buildFile($source, $targetDir . '/skip.txt'));
        $this->assertSame(2, $state->calls);
        $this->assertFalse(file_exists($targetDir . '/skip.txt'));
    }

    public function testFailureNotificationsPreserveTheInspectionException(): void
    {
        $sourceDir = $this->createTemporaryDirectory('build-inspect-notify-src-');
        $targetDir = $this->createTemporaryDirectory('build-inspect-notify-out-');
        $source = $sourceDir . '/source.txt';
        $target = $targetDir . '/target.txt';
        file_put_contents($source, 'source');
        file_put_contents($target, 'existing');
        $events = new class() {
            /** @var list<string> */
            public array $items = [];
        };
        $inspectors = new FinalStreamInspectorSet();
        $inspectors->register(static function (StreamRequest $request, FinalStreamContent $content): void {
            throw new RuntimeException('inspection failed');
        }, static function (StreamRequest $request) use ($events): void {
            $events->items[] = 'first';
            throw new RuntimeException('notification failed');
        });
        $inspectors->register(static function (StreamRequest $request, FinalStreamContent $content): void {
            throw new RuntimeException('unexpected inspector');
        }, static function (StreamRequest $request) use ($events): void {
            $events->items[] = 'second';
        });
        try {
            (new BuildRunner(new Pipeline(), inspectors: $inspectors))->buildFile($source, $target);
            self::fail('Expected inspection to fail.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Final stream failure observer failed: notification failed', $exception->getMessage());
            $this->assertSame('inspection failed', $exception->getPrevious()?->getMessage());
        }
        $this->assertSame(['first', 'second'], $events->items);
        $this->assertSame('existing', file_get_contents($target));
    }

    public function testRunnerInspectorsDoNotUseTheGlobalPipeRegistry(): void
    {
        $sourceDir = $this->createTemporaryDirectory('build-inspect-isolated-src-');
        $targetDir = $this->createTemporaryDirectory('build-inspect-isolated-out-');
        $source = $sourceDir . '/source.txt';
        $target = $targetDir . '/target.txt';
        file_put_contents($source, 'source');
        $events = new class() {
            /** @var list<string> */
            public array $items = [];
        };
        Pipe::before(static fn (StreamRequest $request): StreamRequest => $request, pattern: Pattern::suffix($source));
        FinalStreamObserver::register(static function (StreamRequest $request, FinalStreamContent $content) use ($events, $source): void {
            if ($request->path === $source) {
                $events->items[] = 'global';
            }
        }, static function (StreamRequest $request): void {});
        $inspectors = new FinalStreamInspectorSet();
        $inspectors->register(static function (StreamRequest $request, FinalStreamContent $content) use ($events): void {
            $events->items[] = $content->readAll(20);
        }, static function (StreamRequest $request): void {});
        try {
            $runner = new BuildRunner(new Pipeline(), inspectors: $inspectors);
            $this->assertSame(BuildFileOutcome::Copied, $runner->buildFile($source, $target));
        } finally {
            Pipe::reset();
        }
        $this->assertSame(['source'], $events->items);
        $this->assertSame('source', file_get_contents($target));
    }

    public function testInspectorRegistrationsAreSnapshottedForEachBuild(): void
    {
        $sourceDir = $this->createTemporaryDirectory('build-inspect-snapshot-src-');
        $targetDir = $this->createTemporaryDirectory('build-inspect-snapshot-out-');
        $source = $sourceDir . '/source.txt';
        file_put_contents($source, 'source');
        $state = new class() {
            /** @var list<string> */
            public array $calls = [];

            public bool $registered = false;
        };
        $inspectors = new FinalStreamInspectorSet();
        $inspectors->register(static function (StreamRequest $request, FinalStreamContent $content) use ($state, $inspectors): void {
            $state->calls[] = 'first';
            if (!$state->registered) {
                $state->registered = true;
                $inspectors->register(static function (StreamRequest $request, FinalStreamContent $content) use ($state): void {
                    $state->calls[] = 'second';
                }, static function (StreamRequest $request): void {});
            }
        }, static function (StreamRequest $request): void {});
        $runner = new BuildRunner(new Pipeline(), inspectors: $inspectors);
        $this->assertSame(BuildFileOutcome::Copied, $runner->buildFile($source, $targetDir . '/one.txt'));
        $this->assertSame(['first'], $state->calls);
        $this->assertSame(BuildFileOutcome::Copied, $runner->buildFile($source, $targetDir . '/two.txt'));
        $this->assertSame(['first', 'first', 'second'], $state->calls);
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
