<?php

declare(strict_types=1);

namespace StreamPreprocess\Pipeline;

use Fiber;
use InvalidArgumentException;
use LengthException;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use StreamPreprocess\Pipeline\Internal\FileWrapperState;
use StreamPreprocess\Pipeline\Internal\FinalStreamContent;
use StreamPreprocess\Pipeline\Internal\FinalStreamObserver;
use StreamPreprocess\Pipeline\Pattern\ExtRegistry;
use function clearstatcache;
use function fclose;
use function file_get_contents;
use function file_put_contents;
use function fopen;
use function fseek;
use function ftell;
use function fwrite;
use function is_file;
use function is_string;
use function rename;
use function rewind;
use function stream_get_contents;
use function stream_get_meta_data;
use function stream_socket_pair;
use function strlen;
use function substr;
use const PHP_INT_MIN;
use const STREAM_IPPROTO_IP;
use const STREAM_PF_UNIX;
use const STREAM_SOCK_STREAM;

#[CoversClass(Pipeline::class)]
#[CoversClass(Pipe::class)]
#[CoversClass(Internal\Pipeline::class)]
#[CoversClass(FinalStreamObserver::class)]
#[CoversClass(FinalStreamContent::class)]
#[UsesClass(FileStreamWrapper::class)]
#[UsesClass(Internal\FinalStreamInspectorSet::class)]
#[UsesClass(Internal\FinalStreamSnapshot::class)]
#[UsesClass(Pattern::class)]
#[UsesClass(Pattern\AllOf::class)]
#[UsesClass(Pattern\Ext::class)]
#[UsesClass(Pattern\ExtRegistry::class)]
#[UsesClass(Pattern\Not::class)]
#[UsesClass(Pattern\Suffix::class)]
#[UsesClass(StreamRequest::class)]
#[UsesClass(StreamResponse::class)]
#[RunTestsInSeparateProcesses]
final class StandalonePipelineTest extends TestCase
{
    use CreatesTemporaryFiles;

    protected function tearDown(): void
    {
        Pipe::reset();
    }

    public function testFluentRegistrationOrderingAndExecutionWithoutWrapper(): void
    {
        $events = new class() {
            /** @var list<string> */
            public array $items = [];
        };

        $pipeline = (new Pipeline())
            ->before(static function (StreamRequest $request) use ($events): StreamRequest {
                $events->items[] = 'before';

                return $request->withAttribute('flag', 'yes');
            }, pattern: Pattern::ext('php'))
            ->middleware(static function (StreamRequest $request, HandlerInterface $next) use ($events): StreamResponse {
                $events->items[] = 'mw:before:' . (is_string($request->getAttribute('flag')) ? $request->getAttribute('flag') : '');
                $response = $next->handle($request);
                $events->items[] = 'mw:after';

                return $response;
            }, pattern: Pattern::ext('php'))
            ->transform(function (StreamResponse $response) use ($events): StreamResponse {
                $events->items[] = 'transform:final';
                $contents = stream_get_contents($response->getStream());
                $this->assertNotFalse($contents);

                return $response->withResource($this->memoryStream($contents . ':final'));
            }, Priority::Final, Pattern::ext('php'))
            ->transform(function (StreamResponse $response) use ($events): StreamResponse {
                $events->items[] = 'transform:macro';
                $contents = stream_get_contents($response->getStream());
                $this->assertNotFalse($contents);

                return $response->withResource($this->memoryStream($contents . ':macro'));
            }, Priority::Macro, Pattern::ext('php'));

        $this->assertFalse(FileWrapperState::$registered);

        $response = $pipeline->process(new StreamRequest('/app/Service.php'), $this->memoryLoader('src'));
        $this->assertSame('src:macro:final', $this->readResponse($response));
        $this->assertSame([
            'before',
            'mw:before:yes',
            'transform:macro',
            'transform:final',
            'mw:after',
        ], $events->items);
        $this->assertFalse(FileWrapperState::$registered);
    }

    public function testGlobalGenerationTracksAttachAndReset(): void
    {
        $original = FileWrapperState::$generation;
        Pipe::before(static fn (StreamRequest $request): StreamRequest => $request);
        $this->assertSame($original, FileWrapperState::$generation);

        Pipe::attach(new Pipeline());
        $this->assertSame($original + 1, FileWrapperState::$generation);

        $path = $this->createTemporaryFile('pipeline-generation-');
        file_put_contents($path, 'content');
        $this->assertSame('content', file_get_contents($path));
        $this->assertSame($original + 1, FileWrapperState::$generation);

        Pipe::reset();
        $this->assertSame($original + 2, FileWrapperState::$generation);
    }

    public function testFinalStreamObserverRunsAfterOutermostMiddlewareAndClearsOnResetOrAttach(): void
    {
        $path = $this->createTemporaryFile('pipeline-final-observer-');
        file_put_contents($path, 'original');
        $events = new class() {
            /** @var list<string> */
            public array $seen = [];
        };
        Pipe::middleware(function (StreamRequest $request, HandlerInterface $next): StreamResponse {
            $response = $next->handle($request);

            return $response->withResource($this->memoryStream('replaced'));
        }, PHP_INT_MIN);
        FinalStreamObserver::register(static function (StreamRequest $request, FinalStreamContent $content) use ($events): void {
            $events->seen[] = $content->readAll(1048576);
        }, static function (StreamRequest $request): void {});
        $this->assertSame('replaced', file_get_contents($path));
        $this->assertSame(['replaced'], $events->seen);
        file_put_contents($path, 'written');
        $this->assertSame(['replaced'], $events->seen);
        Pipe::reset();
        $this->assertSame('written', file_get_contents($path));
        $this->assertSame(['replaced'], $events->seen);
        FinalStreamObserver::register(static function (StreamRequest $request, FinalStreamContent $content) use ($events): void {
            $events->seen[] = 'unexpected';
        }, static function (StreamRequest $request): void {});
        Pipe::attach(new Pipeline());
        $this->assertSame('written', file_get_contents($path));
        $this->assertSame(['replaced'], $events->seen);
    }

    public function testFinalInspectorsReceiveImmutableContentInOrder(): void
    {
        $path = $this->createTemporaryFile('pipeline-inspect-order-');
        file_put_contents($path, 'unused');
        $events = new class() {
            /** @var list<string> */
            public array $items = [];

            public ?FinalStreamContent $retained = null;
        };
        Pipe::transform(function (StreamResponse $response): StreamResponse {
            $stream = $this->memoryStream('abcdef');
            $this->assertSame(0, fseek($stream, 2));

            return $response->withResource($stream);
        }, pattern: Pattern::suffix($path));
        FinalStreamObserver::register(static function (StreamRequest $request, FinalStreamContent $content) use ($events, $path): void {
            if ($request->path === $path) {
                $events->retained = $content;
                $local = $content->readAll(1048576);
                $events->items[] = substr($local, 0, 2);
                $local[0] = 'X';
                $events->items[] = $local;
                $events->items[] = $content->readAll(1048576);
            }
        }, static function (StreamRequest $request): void {});
        FinalStreamObserver::register(static function (StreamRequest $request, FinalStreamContent $content) use ($events, $path): void {
            if ($request->path === $path) {
                $events->items[] = $content->readAll(1048576);
            }
        }, static function (StreamRequest $request): void {});
        $this->assertSame('cdef', file_get_contents($path));
        $this->assertSame(['cd', 'Xdef', 'cdef', 'cdef'], $events->items);
        $this->assertSame('cdef', $events->retained?->readAll(1048576));
    }

    public function testFinalInspectorContentPreservesBinaryBytes(): void
    {
        $path = $this->createTemporaryFile('pipeline-inspect-binary-');
        $binary = "\x00\xffA";
        file_put_contents($path, $binary);
        $events = new class() {
            /** @var list<string> */
            public array $items = [];
        };
        Pipe::before(static fn (StreamRequest $request): StreamRequest => $request, pattern: Pattern::suffix($path));
        FinalStreamObserver::register(static function (StreamRequest $request, FinalStreamContent $content) use ($events, $path): void {
            if ($request->path === $path) {
                $local = $content->readAll(1048576);
                $local[1] = 'X';
                $events->items[] = $local;
                $events->items[] = $content->readAll(1048576);
            }
        }, static function (StreamRequest $request): void {});
        $this->assertSame($binary, file_get_contents($path));
        $this->assertSame(["\x00XA", $binary], $events->items);
    }

    public function testInspectedSnapshotIsReturnedEvenIfOriginalChanges(): void
    {
        $path = $this->createTemporaryFile('pipeline-inspect-source-change-');
        file_put_contents($path, 'unused');
        $source = $this->memoryStream('original');
        try {
            Pipe::transform(static fn (StreamResponse $response): StreamResponse => $response->withResource($source), pattern: Pattern::suffix($path));
            FinalStreamObserver::register(static function (StreamRequest $request, FinalStreamContent $content) use ($path, $source): void {
                if ($request->path !== $path) {
                    return;
                }
                rewind($source);
                fwrite($source, 'modified');
                rewind($source);
            }, static function (StreamRequest $request): void {});
            $this->assertSame('original', file_get_contents($path));
            $this->assertSame('modified', stream_get_contents($source));
        } finally {
            fclose($source);
        }
    }

    public function testFinalInspectorFailureStopsInspectionAndNotifiesEveryRegistration(): void
    {
        $path = $this->createTemporaryFile('pipeline-inspect-failure-');
        file_put_contents($path, 'unused');
        $events = new class() {
            /** @var list<string> */
            public array $items = [];

            /** @var resource */
            public mixed $stream;
        };
        Pipe::transform(function (StreamResponse $response) use ($events): StreamResponse {
            $events->stream = $this->memoryStream('abcdef');
            $this->assertSame(0, fseek($events->stream, 2));

            return $response->withResource($events->stream);
        }, pattern: Pattern::suffix($path));
        FinalStreamObserver::register(static function (StreamRequest $request, FinalStreamContent $content) use ($events, $path): void {
            if ($request->path === $path) {
                $events->items[] = 'first';
                throw new RuntimeException('inspection failed');
            }
        }, static function (StreamRequest $request) use ($events, $path): void {
            if ($request->path === $path) {
                $events->items[] = 'first failed';
            }
        });
        FinalStreamObserver::register(static function (StreamRequest $request, FinalStreamContent $content) use ($events, $path): void {
            if ($request->path === $path) {
                $events->items[] = 'unexpected';
            }
        }, static function (StreamRequest $request) use ($events, $path): void {
            if ($request->path === $path) {
                $events->items[] = 'second failed';
            }
        });
        try {
            file_get_contents($path);
            self::fail('The failed inspection must prevent the stream from being returned.');
        } catch (RuntimeException $exception) {
            $this->assertSame('inspection failed', $exception->getMessage());
        }
        $this->assertSame(['first', 'first failed', 'second failed'], $events->items);
        $this->assertSame(2, ftell($events->stream));
        fclose($events->stream);
    }

    public function testFailureNotificationExceptionsDoNotSkipOtherNotifications(): void
    {
        $path = $this->createTemporaryFile('pipeline-inspect-notification-');
        file_put_contents($path, 'contents');
        $events = new class() {
            /** @var list<string> */
            public array $items = [];
        };
        Pipe::before(static fn (StreamRequest $request): StreamRequest => $request, pattern: Pattern::suffix($path));
        FinalStreamObserver::register(static function (StreamRequest $request, FinalStreamContent $content) use ($path): void {
            if ($request->path === $path) {
                throw new RuntimeException('inspection failed');
            }
        }, static function (StreamRequest $request) use ($events, $path): void {
            if ($request->path === $path) {
                $events->items[] = 'first';
                throw new RuntimeException('notification failed');
            }
        });
        FinalStreamObserver::register(static function (StreamRequest $request, FinalStreamContent $content): void {}, static function (StreamRequest $request) use ($events, $path): void {
            if ($request->path === $path) {
                $events->items[] = 'second';
            }
        });
        try {
            file_get_contents($path);
            self::fail('Expected the inspection to fail.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Final stream failure observer failed: notification failed', $exception->getMessage());
            $this->assertSame('inspection failed', $exception->getPrevious()?->getMessage());
        }
        $this->assertSame(['first', 'second'], $events->items);
    }

    public function testNonSeekableFinalStreamIsBufferedForInspectorsAndCaller(): void
    {
        $path = $this->createTemporaryFile('pipeline-inspect-nonseekable-');
        file_put_contents($path, 'unused');
        $sockets = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        $this->assertNotFalse($sockets);
        $this->assertFalse(stream_get_meta_data($sockets[0])['seekable']);
        $this->assertSame(8, fwrite($sockets[1], 'contents'));
        fclose($sockets[1]);
        $events = new class() {
            /** @var list<string> */
            public array $items = [];
        };
        try {
            Pipe::transform(static fn (StreamResponse $response): StreamResponse => $response->withResource($sockets[0]), pattern: Pattern::suffix($path));
            FinalStreamObserver::register(static function (StreamRequest $request, FinalStreamContent $content) use ($events, $path): void {
                if ($request->path === $path) {
                    $events->items[] = $content->readAll(1048576);
                }
            }, static function (StreamRequest $request): void {});
            FinalStreamObserver::register(static function (StreamRequest $request, FinalStreamContent $content) use ($events, $path): void {
                if ($request->path === $path) {
                    $events->items[] = $content->readAll(1048576);
                }
            }, static function (StreamRequest $request): void {});
            $this->assertSame('contents', file_get_contents($path));
            $this->assertSame(['contents', 'contents'], $events->items);
        } finally {
            fclose($sockets[0]);
        }
    }

    public function testSnapshotLivesUntilReturnedStreamAndRetainedContentAreReleased(): void
    {
        $source = $this->memoryStream('contents');
        $retained = null;
        try {
            FinalStreamObserver::register(static function (StreamRequest $request, FinalStreamContent $content) use (&$retained): void {
                $retained = $content;
            }, static function (StreamRequest $request): void {});
            $snapshotOwner = null;
            $stream = FinalStreamObserver::observe(FinalStreamObserver::snapshot(), new StreamRequest('/fixture'), $source, $snapshotOwner);
            $snapshotPath = stream_get_meta_data($stream)['uri'] ?? null;
            $this->assertNotNull($snapshotPath);
            $this->assertInstanceOf(FinalStreamContent::class, $retained);
            $this->assertTrue(is_file($snapshotPath));
            fclose($stream);
            $snapshotOwner = null;
            clearstatcache(true, $snapshotPath);
            $this->assertTrue(is_file($snapshotPath));
            $this->assertSame('contents', $retained->readAll(8));
            $retained = null;
            clearstatcache(true, $snapshotPath);
            $this->assertFalse(is_file($snapshotPath));
        } finally {
            fclose($source);
        }
    }

    public function testChunkReadsAreIndependentAcrossInterleavedFibers(): void
    {
        $path = $this->createTemporaryFile('pipeline-inspect-fibers-');
        file_put_contents($path, 'abcdefgh');
        $events = new class() {
            /** @var list<string> */
            public array $first = [];

            /** @var list<string> */
            public array $second = [];
        };
        Pipe::before(static fn (StreamRequest $request): StreamRequest => $request, pattern: Pattern::suffix($path));
        FinalStreamObserver::register(static function (StreamRequest $request, FinalStreamContent $content) use ($events, $path): void {
            if ($request->path !== $path) {
                return;
            }
            $first = new Fiber(static function () use ($content, $events): void {
                $content->forEachChunk(static function (string $chunk) use ($events): void {
                    $events->first[] = $chunk;
                    Fiber::suspend();
                }, 2);
            });
            $second = new Fiber(static function () use ($content, $events): void {
                $content->forEachChunk(static function (string $chunk) use ($events): void {
                    $events->second[] = $chunk;
                    Fiber::suspend();
                }, 3);
            });
            $first->start();
            $second->start();
            while ($first->isSuspended() || $second->isSuspended()) {
                if ($first->isSuspended()) {
                    $first->resume();
                }
                if ($second->isSuspended()) {
                    $second->resume();
                }
            }
        }, static function (StreamRequest $request): void {});
        $this->assertSame('abcdefgh', file_get_contents($path));
        $this->assertSame(['ab', 'cd', 'ef', 'gh'], $events->first);
        $this->assertSame(['abc', 'def', 'gh'], $events->second);
    }

    public function testChunkReadingSurvivesResetWhileFiberIsSuspended(): void
    {
        $path = $this->createTemporaryFile('pipeline-inspect-fiber-reset-');
        file_put_contents($path, 'abcdef');
        $events = new class() {
            /** @var list<string> */
            public array $chunks = [];
        };
        Pipe::before(static fn (StreamRequest $request): StreamRequest => $request, pattern: Pattern::suffix($path));
        FinalStreamObserver::register(static function (StreamRequest $request, FinalStreamContent $content) use ($path, $events): void {
            if ($request->path !== $path) {
                return;
            }
            $fiber = new Fiber(static function () use ($content, $events): void {
                $content->forEachChunk(static function (string $chunk) use ($events): void {
                    $events->chunks[] = $chunk;
                    Fiber::suspend();
                }, 2);
            });
            $fiber->start();
            Pipe::reset();
            while ($fiber->isSuspended()) {
                $fiber->resume();
            }
        }, static function (StreamRequest $request): void {});
        $this->assertSame('abcdef', file_get_contents($path));
        $this->assertSame(['ab', 'cd', 'ef'], $events->chunks);
    }

    public function testReadAllRespectsLimitsAndChunkConsumerErrorsPropagate(): void
    {
        $source = $this->memoryStream('abcdef');
        $retained = null;
        try {
            FinalStreamObserver::register(static function (StreamRequest $request, FinalStreamContent $content) use (&$retained): void {
                $retained = $content;
            }, static function (StreamRequest $request): void {});
            $snapshotOwner = null;
            $stream = FinalStreamObserver::observe(FinalStreamObserver::snapshot(), new StreamRequest('/fixture'), $source, $snapshotOwner);
            $this->assertInstanceOf(FinalStreamContent::class, $retained);
            $this->assertSame('abcdef', $retained->readAll(6));
            try {
                $retained->readAll(5);
                self::fail('Expected the size limit to be enforced.');
            } catch (LengthException $exception) {
                $this->assertSame('Final stream exceeds the maximum byte count.', $exception->getMessage());
            }
            try {
                $retained->forEachChunk(static function (string $chunk): void {}, 0);
                self::fail('Expected a positive chunk size to be required.');
            } catch (InvalidArgumentException $exception) {
                $this->assertSame('Chunk size must be positive.', $exception->getMessage());
            }
            try {
                $retained->forEachChunk(static function (string $chunk): void {
                    throw new RuntimeException('consumer failed');
                }, 2);
                self::fail('Expected the consumer exception to propagate.');
            } catch (RuntimeException $exception) {
                $this->assertSame('consumer failed', $exception->getMessage());
            }
            $this->assertSame('abcdef', $retained->readAll(6));
            fclose($stream);
            $snapshotOwner = null;
            $retained = null;
        } finally {
            fclose($source);
        }
    }

    public function testFinalInspectorsAreSnapshottedAtStartOfRead(): void
    {
        $path = $this->createTemporaryFile('pipeline-inspect-snapshot-');
        file_put_contents($path, 'contents');
        $events = new class() {
            /** @var list<string> */
            public array $items = [];

            public bool $registered = false;
        };
        Pipe::before(static fn (StreamRequest $request): StreamRequest => $request, pattern: Pattern::suffix($path));
        FinalStreamObserver::register(static function (StreamRequest $request, FinalStreamContent $content) use ($events, $path): void {
            if ($request->path !== $path) {
                return;
            }
            $events->items[] = 'first';
            if (!$events->registered) {
                $events->registered = true;
                FinalStreamObserver::register(static function (StreamRequest $request, FinalStreamContent $content) use ($events, $path): void {
                    if ($request->path === $path) {
                        $events->items[] = 'second';
                    }
                }, static function (StreamRequest $request): void {});
            }
        }, static function (StreamRequest $request): void {});
        $this->assertSame('contents', file_get_contents($path));
        $this->assertSame(['first'], $events->items);
        $this->assertSame('contents', file_get_contents($path));
        $this->assertSame(['first', 'first', 'second'], $events->items);
    }

    public function testMatchesAndExcludeNormalizeCaseAndIgnoreGlobalExtRegistry(): void
    {
        ExtRegistry::get('php')->exclude('.php');

        $pipeline = (new Pipeline())
            ->exclude('.PHP', '.BLADE.PHP');

        $this->assertTrue($pipeline->matches(null, '/any/file.txt'));
        $this->assertTrue($pipeline->matches(Pattern::ext('php'), '/app/Service.php'));
        $this->assertFalse($pipeline->matches(Pattern::ext('php'), '/app/view.blade.php'));
        $this->assertTrue($pipeline->matches(Pattern::allOf(Pattern::not(Pattern::ext('php'))), '/app/view.blade.php'));
    }

    public function testResetClearsHandlersAndLocalExclusions(): void
    {
        $pipeline = (new Pipeline())
            ->exclude('php', '.blade.php')
            ->transform(function (StreamResponse $response): StreamResponse {
                $contents = stream_get_contents($response->getStream());
                $this->assertNotFalse($contents);

                return $response->withResource($this->memoryStream($contents . ':edited'));
            }, pattern: Pattern::ext('php'));

        $this->assertFalse($pipeline->matches(Pattern::ext('php'), '/app/view.blade.php'));
        $this->assertSame('src:edited', $this->readResponse($pipeline->process(new StreamRequest('/app/Model.php'), $this->memoryLoader('src'))));

        $pipeline->reset();

        $this->assertTrue($pipeline->matches(Pattern::ext('php'), '/app/view.blade.php'));
        $this->assertNull($pipeline->resolve('/app/Model.php', $this->memoryLoader('src')));
        $this->assertSame('src', $this->readResponse($pipeline->process(new StreamRequest('/app/Model.php'), $this->memoryLoader('src'))));
    }

    public function testExclusionAndResetDuringPatternEvaluationUseSnapshots(): void
    {
        $pipeline = new Pipeline();
        $mutatingPattern = new class($pipeline) implements PathPatternInterface {
            public function __construct(
                private Pipeline $pipeline,
            ) {
            }

            public function matches(string $path): bool
            {
                $this->pipeline->exclude('php', '.php');
                $this->pipeline->reset();

                return false;
            }
        };

        $pipeline
            ->before(static fn (StreamRequest $request): StreamRequest => $request, pattern: $mutatingPattern)
            ->transform(function (StreamResponse $response): StreamResponse {
                $contents = stream_get_contents($response->getStream());
                $this->assertNotFalse($contents);

                return $response->withResource($this->memoryStream($contents . ':done'));
            }, pattern: Pattern::ext('php'));

        $first = $this->readResponse($pipeline->process(new StreamRequest('/app/File.php'), $this->memoryLoader('body')));
        $second = $this->readResponse($pipeline->process(new StreamRequest('/app/File.php'), $this->memoryLoader('body')));

        $this->assertSame('body:done', $first);
        $this->assertSame('body', $second);
    }

    public function testResolveReturnsReusableHandlerInterfaceOrNull(): void
    {
        $pipeline = (new Pipeline())
            ->transform(function (StreamResponse $response): StreamResponse {
                $contents = stream_get_contents($response->getStream());
                $this->assertNotFalse($contents);

                return $response->withResource($this->memoryStream($contents . '!'));
            }, pattern: Pattern::ext('php'));

        $loader = $this->memoryLoader('hello');

        $this->assertNull($pipeline->resolve('/app/data.json', $loader));

        $handler = $pipeline->resolve('/app/Index.php', $loader);
        $this->assertInstanceOf(HandlerInterface::class, $handler);
        $this->assertSame('hello!', $this->readResponse($handler->handle(new StreamRequest('/app/Index.php'))));
        $this->assertSame('hello!', $this->readResponse($handler->handle(new StreamRequest('/app/Index.php'))));
    }

    public function testPipeAttachActivatesWrapperPreservesPipelineOnResetAndDelegatesMatchesAndProcess(): void
    {
        $temporaryPath = $this->createTemporaryFile('attach-');
        $path = $this->trackTemporaryFile($temporaryPath . '.php');
        $this->assertTrue(rename($temporaryPath, $path));
        $this->assertSame(4, file_put_contents($path, 'base'));

        ExtRegistry::get('php')->exclude('.php');

        $pipeline = (new Pipeline())
            ->exclude('php', '.blade.php')
            ->transform(function (StreamResponse $response): StreamResponse {
                $contents = stream_get_contents($response->getStream());
                $this->assertNotFalse($contents);

                return $response->withResource($this->memoryStream($contents . ':attached'));
            }, pattern: Pattern::allOf(Pattern::ext('php'), Pattern::suffix($path)));

        Pipe::attach($pipeline);
        $this->assertTrue(FileWrapperState::$registered);
        $this->assertTrue(Pipe::matches(Pattern::ext('php'), $path));
        $this->assertFalse(Pipe::matches(Pattern::ext('php'), '/app/view.blade.php'));
        $this->assertSame('base:attached', file_get_contents($path));
        $this->assertSame('mem:attached', $this->readResponse(Pipe::process(new StreamRequest($path), $this->memoryLoader('mem'))));

        Pipe::reset();
        $this->assertFalse(FileWrapperState::$registered);
        $this->assertSame('base', file_get_contents($path));

        // Resetting Pipe detaches without clearing the standalone Pipeline.
        $this->assertSame('mem:attached', $this->readResponse($pipeline->process(new StreamRequest($path), $this->memoryLoader('mem'))));
        Pipe::attach($pipeline);
        $this->assertSame('base:attached', file_get_contents($path));
    }

    public function testPipeAttachClearsPriorStaticRegistrations(): void
    {
        $path = $this->createTemporaryFile('attach-replace-');
        $this->assertSame(4, file_put_contents($path, 'base'));
        $pattern = Pattern::suffix($path);

        Pipe::transform(function (StreamResponse $response): StreamResponse {
            $contents = stream_get_contents($response->getStream());
            $this->assertNotFalse($contents);

            return $response->withResource($this->memoryStream($contents . ':static'));
        }, pattern: $pattern);

        $pipeline = (new Pipeline())
            ->transform(function (StreamResponse $response): StreamResponse {
                $contents = stream_get_contents($response->getStream());
                $this->assertNotFalse($contents);

                return $response->withResource($this->memoryStream($contents . ':attached'));
            }, pattern: $pattern);

        Pipe::attach($pipeline);
        $this->assertSame('base:attached', file_get_contents($path));

        Pipe::reset();
        Pipe::before(static fn (StreamRequest $request): StreamRequest => $request, pattern: $pattern);
        $this->assertSame('base', file_get_contents($path));
    }

    /**
     * @param 'before'|'middleware'|'transform' $method
     */
    #[DataProvider('staticRegistrationMethods')]
    public function testStaticRegistrationThrowsWhilePipelineIsAttached(string $method): void
    {
        Pipe::attach(new Pipeline());

        $this->expectException(LogicException::class);
        match ($method) {
            'before' => Pipe::before(static fn (StreamRequest $request): StreamRequest => $request),
            'middleware' => Pipe::middleware(static fn (StreamRequest $request, HandlerInterface $next): StreamResponse => $next->handle($request)),
            'transform' => Pipe::transform(static fn (StreamResponse $response): StreamResponse => $response),
        };
    }

    /**
     * @return iterable<string, list{'before'|'middleware'|'transform'}>
     */
    public static function staticRegistrationMethods(): iterable
    {
        yield 'before' => ['before'];
        yield 'middleware' => ['middleware'];
        yield 'transform' => ['transform'];
    }

    private function readResponse(StreamResponse $response): string
    {
        $stream = $response->getStream();
        try {
            $contents = stream_get_contents($stream);
            $this->assertNotFalse($contents);

            return $contents;
        } finally {
            fclose($stream);
        }
    }

    private function memoryLoader(string $contents): HandlerInterface
    {
        return new class($contents, $this) implements HandlerInterface {
            public function __construct(
                private string $contents,
                private StandalonePipelineTest $test,
            ) {
            }

            public function handle(StreamRequest $request): StreamResponse
            {
                return StreamResponse::fromLazy(fn () => $this->test->createMemoryStream($this->contents));
            }
        };
    }

    /**
     * @return resource
     */
    public function createMemoryStream(string $contents): mixed
    {
        return $this->memoryStream($contents);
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
