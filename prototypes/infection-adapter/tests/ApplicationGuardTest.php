<?php

declare(strict_types=1);

namespace StreamPreprocess\InfectionAdapter;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use function file_get_contents;
use function file_put_contents;
use function function_exists;
use function posix_geteuid;
use function sys_get_temp_dir;
use function tempnam;
use function unlink;
use const PHP_BINARY;

final class ApplicationGuardTest extends TestCase
{
    /** @param list<bool> $outcomes */
    #[DataProvider('finalResults')]
    public function testFinalValidationMustSucceedForEveryObservedRead(array $outcomes, bool $expected): void
    {
        $receipt = tempnam(sys_get_temp_dir(), 'guard-check-');
        $this->assertNotFalse($receipt);
        try {
            $code = <<<'PHP'
                require $argv[1];
                $guard = new \StreamPreprocess\InfectionAdapter\ApplicationGuard($argv[2], true);
                $guard->register();
                $guard->markApplied();
                foreach (json_decode($argv[3], true, flags: JSON_THROW_ON_ERROR) as $outcome) {
                    $guard->recordFinalResult($outcome);
                }
                PHP;
            $process = new Process([PHP_BINARY, '-r', $code, __DIR__ . '/../vendor/autoload.php', $receipt, json_encode($outcomes, JSON_THROW_ON_ERROR)]);
            $process->mustRun();
            self::assertSame($expected ? 'applied' : '', file_get_contents($receipt));
        } finally {
            unlink($receipt);
        }
    }

    public function testVerifierExceptionAfterSuccessfulReadInvalidatesReceipt(): void
    {
        $receipt = tempnam(sys_get_temp_dir(), 'guard-receipt-');
        $original = tempnam(sys_get_temp_dir(), 'guard-source-');
        $mutant = tempnam(sys_get_temp_dir(), 'guard-mutant-');
        $this->assertNotFalse($receipt);
        $this->assertNotFalse($original);
        $this->assertNotFalse($mutant);
        file_put_contents($original, '<?php return 1;');
        file_put_contents($mutant, '<?php return 2;');
        try {
            $code = <<<'PHP'
                require $argv[1];
                $calls = 0;
                \StreamPreprocess\InfectionAdapter\Adapter::install($argv[3], $argv[4], $argv[2], static function ($stream) use (&$calls): bool {
                    if (++$calls === 2) {
                        throw new \RuntimeException('verifier failure');
                    }
                    return true;
                });
                include $argv[3];
                try {
                    include $argv[3];
                    throw new \RuntimeException('exception was not raised');
                } catch (\RuntimeException $exception) {
                    if ($exception->getMessage() !== 'verifier failure') {
                        throw $exception;
                    }
                }
                PHP;
            $process = new Process([PHP_BINARY, '-r', $code, __DIR__ . '/../vendor/autoload.php', $receipt, $original, $mutant]);
            $process->mustRun();
            self::assertSame('', file_get_contents($receipt));
        } finally {
            unlink($receipt);
            unlink($original);
            unlink($mutant);
        }
    }

    public function testPipelineExceptionAfterSuccessfulReadInvalidatesReceipt(): void
    {
        $receipt = tempnam(sys_get_temp_dir(), 'guard-receipt-');
        $original = tempnam(sys_get_temp_dir(), 'guard-source-');
        $mutant = tempnam(sys_get_temp_dir(), 'guard-mutant-');
        $this->assertNotFalse($receipt);
        $this->assertNotFalse($original);
        $this->assertNotFalse($mutant);
        file_put_contents($original, '<?php return 1;');
        file_put_contents($mutant, '<?php return 2;');
        try {
            $code = <<<'PHP'
                require $argv[1];
                \StreamPreprocess\InfectionAdapter\Adapter::install($argv[3], $argv[4], $argv[2], static fn ($stream): bool => true);
                $calls = 0;
                \StreamPreprocess\Pipeline\Pipe::transform(static function ($response) use (&$calls) {
                    if (++$calls === 2) {
                        throw new \RuntimeException('pipeline failure');
                    }
                    return $response;
                });
                include $argv[3];
                try {
                    include $argv[3];
                    throw new \RuntimeException('exception was not raised');
                } catch (\RuntimeException $exception) {
                    if ($exception->getMessage() !== 'pipeline failure') {
                        throw $exception;
                    }
                }
                PHP;
            $process = new Process([PHP_BINARY, '-r', $code, __DIR__ . '/../vendor/autoload.php', $receipt, $original, $mutant]);
            $process->mustRun();
            self::assertSame('', file_get_contents($receipt));
        } finally {
            unlink($receipt);
            unlink($original);
            unlink($mutant);
        }
    }

    #[DataProvider('preloadCases')]
    public function testPreloadConfigurationReportsUnverified(bool $preloadTarget, bool $enableOpcache): void
    {
        if (!function_exists('opcache_get_status')) {
            self::markTestSkipped('The OPcache extension is unavailable.');
        }
        $receipt = tempnam(sys_get_temp_dir(), 'guard-preload-receipt-');
        $original = tempnam(sys_get_temp_dir(), 'guard-preload-source-');
        $mutant = tempnam(sys_get_temp_dir(), 'guard-preload-mutant-');
        $unrelated = tempnam(sys_get_temp_dir(), 'guard-preload-other-');
        $this->assertNotFalse($receipt);
        $this->assertNotFalse($original);
        $this->assertNotFalse($mutant);
        $this->assertNotFalse($unrelated);
        file_put_contents($original, "<?php if (!class_exists('PreloadedConditional', false)) { class PreloadedConditional { static function value() { return 'original'; } } }");
        file_put_contents($mutant, "<?php if (!class_exists('PreloadedConditional', false)) { class PreloadedConditional { static function value() { return 'mutant'; } } }");
        file_put_contents($unrelated, '<?php class UnrelatedPreloaded {}');
        try {
            $code = <<<'PHP'
                require $argv[1];
                $loaded = class_exists('PreloadedConditional', false);
                try {
                    \StreamPreprocess\InfectionAdapter\Adapter::install($argv[2], $argv[3], $argv[4], static fn ($content): bool => str_contains($content->readAll(4096), "'mutant'"));
                    include $argv[2];
                    echo 'accepted';
                } catch (\RuntimeException $e) {
                    echo ($loaded ? 'preloaded:' : 'not-preloaded:') . $e->getMessage();
                }
                PHP;
            $command = [PHP_BINARY, '-d', 'opcache.enable_cli=' . ($enableOpcache ? '1' : '0'), '-d', 'opcache.preload=' . ($preloadTarget ? $original : $unrelated)];
            if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
                $command[] = '-d';
                $command[] = 'opcache.preload_user=root';
            }
            $process = new Process([...$command, '-r', $code, __DIR__ . '/../vendor/autoload.php', $original, $mutant, $receipt]);
            $process->mustRun();
            $expected = $preloadTarget && $enableOpcache ? 'preloaded:' : 'not-preloaded:';
            self::assertSame($expected . 'Mutant application cannot be verified when OPcache preload is configured.', $process->getOutput());
            self::assertSame('unverified:opcache-preload', file_get_contents($receipt));
        } finally {
            unlink($receipt);
            unlink($original);
            unlink($mutant);
            unlink($unrelated);
        }
    }

    public function testFailedPreloadReportDoesNotProduceSuccessReceipt(): void
    {
        if (!function_exists('opcache_get_status')) {
            self::markTestSkipped('The OPcache extension is unavailable.');
        }
        $path = tempnam(sys_get_temp_dir(), 'guard-preload-unwritable-');
        $this->assertNotFalse($path);
        try {
            $code = <<<'PHP'
                require $argv[1];
                try {
                    \StreamPreprocess\InfectionAdapter\Adapter::install('unused', 'unused', $argv[2] . '/receipt');
                    echo 'accepted';
                } catch (\RuntimeException $e) {
                    echo $e->getMessage();
                }
                PHP;
            $process = new Process([PHP_BINARY, '-d', 'opcache.enable_cli=0', '-d', 'opcache.preload=' . __FILE__, '-r', $code, __DIR__ . '/../vendor/autoload.php', $path]);
            $process->mustRun();
            self::assertSame('Unable to report that OPcache preload prevents mutant verification.', $process->getOutput());
            self::assertSame('', file_get_contents($path));
        } finally {
            unlink($path);
        }
    }

    /** @return iterable<string, list{bool, bool}> */
    public static function preloadCases(): iterable
    {
        yield 'conditionally declared target preloaded' => [true, true];
        yield 'unrelated preload' => [false, true];
        yield 'preload configured while CLI OPcache is disabled' => [true, false];
    }

    /** @return iterable<string, list{list<bool>, bool}> */
    public static function finalResults(): iterable
    {
        yield 'missing' => [[], false];
        yield 'verified' => [[true], true];
        yield 'failure stays invalid after later success' => [[true, false, true], false];
    }
}
