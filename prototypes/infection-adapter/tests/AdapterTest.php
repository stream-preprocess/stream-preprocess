<?php

declare(strict_types=1);

namespace StreamPreprocess\InfectionAdapter;

use Fiber;
use InvalidArgumentException;
use RuntimeException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use StreamPreprocess\Pipeline\HandlerInterface;
use StreamPreprocess\Pipeline\Pipe;
use StreamPreprocess\Pipeline\StreamRequest;
use StreamPreprocess\Pipeline\StreamResponse;
use function chdir;
use function file_get_contents;
use function file_put_contents;
use function get_include_path;
use function getcwd;
use function mkdir;
use function realpath;
use function rmdir;
use function set_include_path;
use function rewind;
use function stream_get_contents;
use function sys_get_temp_dir;
use function tempnam;
use function unlink;
use const PATH_SEPARATOR;

#[RunTestsInSeparateProcesses]
final class AdapterTest extends TestCase
{
    public function testMutantIsUsedOnlyForIncludesAndRemainsComposable(): void
    {
        $original = tempnam(sys_get_temp_dir(), 'infection-original-');
        $mutant = tempnam(sys_get_temp_dir(), 'infection-mutant-');
        $this->assertNotFalse($original);
        $this->assertNotFalse($mutant);
        file_put_contents($original, '<?php return "original";');
        file_put_contents($mutant, '<?php return "mutant";');
        $seen = [];
        try {
            self::install($original, $mutant);
            Pipe::transform(static function (StreamResponse $response) use (&$seen): StreamResponse {
                $stream = $response->getStream();
                $seen[] = stream_get_contents($stream);
                rewind($stream);

                return $response;
            }, pattern: new MutantPattern((string) realpath($original)));

            self::assertSame('<?php return "original";', file_get_contents($original));
            self::assertSame('mutant', include $original);
            self::assertSame('<?php return "mutant";', $seen[1]);
            self::assertSame('original', include $this->otherFile());
        } finally {
            unlink($original);
            unlink($mutant);
        }
    }

    #[DataProvider('includePathTargets')]
    public function testIncludePathResolvesTheActualFile(bool $targetIsOnIncludePath): void
    {
        $dir = tempnam(sys_get_temp_dir(), 'infection-include-path-');
        $this->assertNotFalse($dir);
        unlink($dir);
        mkdir($dir);
        mkdir($dir . '/cwd');
        mkdir($dir . '/include');
        $original = $dir . '/cwd/subject.php';
        $other = $dir . '/include/subject.php';
        $mutant = $dir . '/mutant.php';
        file_put_contents($original, '<?php return "original";');
        file_put_contents($other, '<?php return "other";');
        file_put_contents($mutant, '<?php return "mutant";');
        $cwd = getcwd();
        $this->assertNotFalse($cwd);
        $includePath = get_include_path();
        try {
            chdir($dir . '/cwd');
            set_include_path($dir . '/include' . PATH_SEPARATOR . '.');
            self::assertSame('other', include 'subject.php');
            self::install($targetIsOnIncludePath ? $other : $original, $mutant);
            self::assertSame($targetIsOnIncludePath ? 'mutant' : 'other', include 'subject.php');
            if (!$targetIsOnIncludePath) {
                self::assertSame('mutant', include $original);
            }
        } finally {
            chdir($cwd);
            set_include_path($includePath);
            unlink($original);
            unlink($other);
            unlink($mutant);
            rmdir($dir . '/cwd');
            rmdir($dir . '/include');
            rmdir($dir);
        }
    }

    /**
     * @return iterable<string, list{bool}>
     */
    public static function includePathTargets(): iterable
    {
        yield 'target is not resolved' => [false];
        yield 'target is resolved' => [true];
    }

    public function testExceptionDoesNotLeaveTheMutantScopeActive(): void
    {
        $original = tempnam(sys_get_temp_dir(), 'infection-original-');
        $mutant = tempnam(sys_get_temp_dir(), 'infection-mutant-');
        $this->assertNotFalse($original);
        $this->assertNotFalse($mutant);
        file_put_contents($original, '<?php return "original";');
        file_put_contents($mutant, '<?php return "mutant";');
        $throw = true;
        try {
            self::install($original, $mutant);
            Pipe::transform(static function (StreamResponse $response) use (&$throw): StreamResponse {
                if ($throw) {
                    $throw = false;
                    throw new RuntimeException('fixture failure');
                }

                return $response;
            }, pattern: new MutantPattern((string) realpath($original)));
            try {
                include $original;
                self::fail('Expected the transform to fail.');
            } catch (RuntimeException $exception) {
                self::assertSame('fixture failure', $exception->getMessage());
            }
            self::assertSame('<?php return "original";', file_get_contents($original));
            self::assertSame('mutant', include $original);
        } finally {
            unlink($original);
            unlink($mutant);
        }
    }

    public function testMissingReplacementIsRejected(): void
    {
        $original = tempnam(sys_get_temp_dir(), 'infection-original-');
        $this->assertNotFalse($original);
        try {
            $this->expectException(InvalidArgumentException::class);
            self::install($original, $original . '-missing');
        } finally {
            unlink($original);
        }
    }

    public function testOtherFiberReadsOriginalWhileIncludeIsSuspended(): void
    {
        $original = tempnam(sys_get_temp_dir(), 'infection-original-');
        $mutant = tempnam(sys_get_temp_dir(), 'infection-mutant-');
        $this->assertNotFalse($original);
        $this->assertNotFalse($mutant);
        file_put_contents($original, '<?php return "original";');
        file_put_contents($mutant, '<?php return "mutant";');
        try {
            self::install($original, $mutant);
            Pipe::middleware(static function (StreamRequest $request, HandlerInterface $handler): StreamResponse {
                if (($request->options & 0x80) !== 0 && Fiber::getCurrent() !== null) {
                    Fiber::suspend();
                }

                return $handler->handle($request);
            }, pattern: new MutantPattern((string) realpath($original)));
            $fiber = new Fiber(static fn (): mixed => include $original);
            $fiber->start();
            self::assertTrue($fiber->isSuspended());
            $other = new Fiber(static fn (): string|false => file_get_contents($original));
            $other->start();
            self::assertSame('<?php return "original";', $other->getReturn());
            self::assertSame('<?php return "original";', file_get_contents($original));
            $fiber->resume();
            self::assertSame('mutant', $fiber->getReturn());
        } finally {
            unlink($original);
            unlink($mutant);
        }
    }

    public function testScopeIsIsolatedBetweenFibers(): void
    {
        $scope = new MutationScope();
        $first = new Fiber(static function () use ($scope): void {
            $scope->enter();
            Fiber::suspend($scope->active());
            self::assertTrue($scope->active());
            $scope->leave();
        });
        self::assertTrue($first->start());
        self::assertFalse($scope->active());
        $other = new Fiber(static fn (): bool => $scope->active());
        $other->start();
        self::assertFalse($other->getReturn());
        $first->resume();
        self::assertFalse($scope->active());
    }

    private static function install(string $original, string $mutant): void
    {
        $receipt = tempnam(sys_get_temp_dir(), 'infection-receipt-');
        if ($receipt === false) {
            throw new RuntimeException('Unable to create receipt.');
        }
        Adapter::install($original, $mutant, $receipt);
        register_shutdown_function(static function () use ($receipt): void {
            register_shutdown_function(static function () use ($receipt): void {
                if (is_file($receipt)) {
                    unlink($receipt);
                }
            });
        });
    }

    private function otherFile(): string
    {
        $path = tempnam(sys_get_temp_dir(), 'infection-other-');
        $this->assertNotFalse($path);
        file_put_contents($path, '<?php return "original";');
        $this->otherPaths[] = $path;

        return $path;
    }

    /** @var list<string> */
    private array $otherPaths = [];

    protected function tearDown(): void
    {
        foreach ($this->otherPaths as $path) {
            unlink($path);
        }
    }
}
