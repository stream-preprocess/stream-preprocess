<?php

declare(strict_types=1);

namespace StreamPreprocess\Pipeline;

use Closure;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use function dirname;
use function fclose;
use function file_get_contents;
use function file_put_contents;
use function function_exists;
use function http_build_query;
use function is_dir;
use function json_decode;
use function mkdir;
use function posix_geteuid;
use function proc_close;
use function proc_open;
use function proc_terminate;
use function realpath;
use function rmdir;
use function scandir;
use function stream_get_contents;
use function stream_socket_client;
use function stream_socket_get_name;
use function stream_socket_server;
use function unlink;
use function usleep;
use const JSON_THROW_ON_ERROR;
use const PHP_BINARY;

#[CoversNothing]
final class OpCacheTest extends TestCase
{
    use CreatesTemporaryFiles;

    #[DataProvider('cacheModes')]
    public function testIncludeAndRequireOnceWithOpcache(bool $warm): void
    {
        if (!function_exists('opcache_get_status')) {
            self::markTestSkipped('The OPcache extension is unavailable.');
        }
        $includePath = $this->createTemporaryFile('pipeline-opcache-include-');
        $requirePath = $this->createTemporaryFile('pipeline-opcache-require-');
        $includeSource = '<?php $GLOBALS["opcache_fixture_events"][] = "original-include"; return ["original-include", __FILE__];';
        $requireSource = '<?php $GLOBALS["opcache_fixture_events"][] = "original-require"; return ["original-require", __FILE__];';
        $this->assertNotFalse(file_put_contents($includePath, $includeSource));
        $this->assertNotFalse(file_put_contents($requirePath, $requireSource));
        $canonicalInclude = realpath($includePath);
        $canonicalRequire = realpath($requirePath);
        $this->assertNotFalse($canonicalInclude);
        $this->assertNotFalse($canonicalRequire);

        $process = proc_open([
            PHP_BINARY,
            '-d', 'opcache.enable=1',
            '-d', 'opcache.enable_cli=1',
            '-d', 'opcache.file_update_protection=0',
            '-d', 'opcache.validate_timestamps=1',
            __DIR__ . '/fixtures/opcache-scenario.php',
            $canonicalInclude,
            $canonicalRequire,
            $warm ? 'warm' : 'cold',
        ], [
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ], $pipes);
        $this->assertIsResource($process);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exitCode = proc_close($process);
        $this->assertSame(0, $exitCode, $stderr === false ? '' : $stderr);
        $this->assertNotFalse($stdout);

        $prefix = $warm ? 'original' : 'transformed';
        $this->assertSame([
            'enabled' => true,
            'cached_before' => [$warm, $warm],
            'includes' => [[$prefix . '-include', $canonicalInclude], [$prefix . '-include', $canonicalInclude]],
            'requires' => [[$prefix . '-require', $canonicalRequire], true],
            'events' => [$prefix . '-include', $prefix . '-include', $prefix . '-require'],
            'transforms' => $warm ? 0 : 3,
        ], json_decode($stdout, true, flags: JSON_THROW_ON_ERROR));
    }

    public function testInspectedAutoloadWithFileCachedOriginal(): void
    {
        if (!function_exists('opcache_get_status')) {
            self::markTestSkipped('The OPcache extension is unavailable.');
        }
        $file = $this->createTemporaryFile('inspected-opcache-');
        $cache = $file . '-cache';
        $this->assertTrue(mkdir($cache));
        $this->assertNotFalse(file_put_contents($file, "<?php class OpcacheInspectedSample { const VALUE = 'verified'; const FILE = __FILE__; const DIR = __DIR__; }"));
        $run = function (array $command): string {
            $process = proc_open($command, [
                1 => ['pipe', 'w'],
                2 => ['pipe', 'w'],
            ], $pipes);
            $this->assertIsResource($process);
            $out = stream_get_contents($pipes[1]);
            $err = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $this->assertSame(0, proc_close($process), $err === false ? '' : $err);
            $this->assertNotFalse($out);

            return $out;
        };
        $args = [PHP_BINARY, '-d', 'opcache.enable_cli=1', '-d', 'opcache.file_cache_only=1', '-d', 'opcache.file_cache=' . $cache, '-d', 'opcache.file_update_protection=0'];
        try {
            $run([...$args, '-r', 'require $argv[1];', $file]);
            $entries = scandir($cache);
            $this->assertNotFalse($entries);
            $this->assertNotSame(['.', '..'], $entries);
            $result = $run([...$args, __DIR__ . '/fixtures/opcache-inspected-autoload.php', $file]);
            $this->assertSame(['verified', realpath($file), realpath(dirname($file))], json_decode($result, true, flags: JSON_THROW_ON_ERROR));
        } finally {
            $remove = static function (string $path) use (&$remove): void {
                if (is_dir($path)) {
                    $entries = scandir($path);
                    foreach ($entries === false ? [] : $entries as $entry) {
                        if ($entry !== '.' && $entry !== '..') {
                            $remove($path . '/' . $entry);
                        }
                    }
                    rmdir($path);
                } else {
                    unlink($path);
                }
            };
            $remove($cache);
        }
    }

    public function testInspectedAutoloadWithSharedOpcache(): void
    {
        if (!function_exists('opcache_get_status')) {
            self::markTestSkipped('The OPcache extension is unavailable.');
        }
        $file = $this->createTemporaryFile('shared-opcache-source-');
        $source = "<?php class SharedCacheSample { const VALUE = 'verified'; const FILE = __FILE__; const DIR = __DIR__; }";
        $this->assertNotFalse(file_put_contents($file, $source));
        $this->withOpcacheServer(null, function (Closure $request) use ($file): void {
            $warm = $request([
                'action' => 'warm',
                'file' => $file,
            ]);
            $this->assertSame([
                'enabled' => true,
                'compiled' => true,
                'cached' => true,
            ], $warm);
            $result = $request([
                'action' => 'load',
                'file' => $file,
                'class' => 'SharedCacheSample',
            ]);
            $this->assertSame([
                'cached_before' => true,
                'declared_before' => false,
                'loaded' => true,
                'inspections' => 1,
                'value' => 'verified',
                'file' => realpath($file),
                'dir' => realpath(dirname($file)),
            ], $result);
            $this->assertSame("<?php class SharedCacheSample { const VALUE = 'changed'; }", file_get_contents($file));
        });
    }

    public function testPreloadedClassCannotBeInspectedByAutoloader(): void
    {
        if (!function_exists('opcache_get_status')) {
            self::markTestSkipped('The OPcache extension is unavailable.');
        }
        $preloaded = $this->createTemporaryFile('preloaded-source-');
        $ordinary = $this->createTemporaryFile('preload-other-source-');
        $this->assertNotFalse(file_put_contents($preloaded, "<?php class PreloadedSample { const VALUE = 'verified'; const FILE = __FILE__; const DIR = __DIR__; }"));
        $this->assertNotFalse(file_put_contents($ordinary, "<?php class NonPreloadedSample { const VALUE = 'verified'; const FILE = __FILE__; const DIR = __DIR__; }"));
        $this->withOpcacheServer($preloaded, function (Closure $request) use ($preloaded, $ordinary): void {
            $this->assertNotFalse(file_put_contents($preloaded, "<?php class PreloadedSample { const VALUE = 'changed'; }"));
            $result = $request([
                'action' => 'load',
                'file' => $preloaded,
                'class' => 'PreloadedSample',
            ]);
            $this->assertTrue($result['declared_before']);
            $this->assertFalse($result['loaded']);
            $this->assertSame(0, $result['inspections']);
            $this->assertSame('verified', $result['value']);
            $this->assertSame(realpath($preloaded), $result['file']);
            $result = $request([
                'action' => 'load',
                'file' => $ordinary,
                'class' => 'NonPreloadedSample',
            ]);
            $this->assertFalse($result['declared_before']);
            $this->assertTrue($result['loaded']);
            $this->assertSame(1, $result['inspections']);
            $this->assertSame('verified', $result['value']);
            $this->assertSame(realpath($ordinary), $result['file']);
        });
    }

    /**
     * @param Closure(Closure(array<string, string>): array<array-key, mixed>): void $test
     */
    private function withOpcacheServer(?string $preload, Closure $test): void
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $this->assertIsResource($socket);
        $address = stream_socket_get_name($socket, false);
        $this->assertIsString($address);
        fclose($socket);
        $command = [PHP_BINARY, '-d', 'opcache.enable=1', '-d', 'opcache.enable_cli=1', '-d', 'opcache.file_update_protection=0', '-d', 'opcache.validate_timestamps=0'];
        if ($preload !== null) {
            $command[] = '-d';
            $command[] = 'opcache.preload=' . $preload;
            if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
                $command[] = '-d';
                $command[] = 'opcache.preload_user=root';
            }
        }
        $command[] = '-S';
        $command[] = $address;
        $command[] = __DIR__ . '/fixtures/opcache-shared-router.php';
        $process = proc_open($command, [
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ], $pipes);
        $this->assertIsResource($process);
        try {
            $ready = false;
            for ($attempt = 0; $attempt < 100; ++$attempt) {
                $connection = @stream_socket_client('tcp://' . $address, timeout: 0.1);
                if ($connection !== false) {
                    fclose($connection);
                    $ready = true;
                    break;
                }
                usleep(50000);
            }
            $this->assertTrue($ready, 'PHP server did not start.');
            $request = function (array $query) use ($address): array {
                $body = file_get_contents('http://' . $address . '/?' . http_build_query($query));
                $this->assertNotFalse($body);
                $result = json_decode($body, true, flags: JSON_THROW_ON_ERROR);
                $this->assertIsArray($result);

                return $result;
            };
            $test($request);
        } finally {
            proc_terminate($process);
            fclose($pipes[1]);
            fclose($pipes[2]);
            proc_close($process);
        }
    }

    /**
     * @return iterable<string, list{bool}>
     */
    public static function cacheModes(): iterable
    {
        yield 'not cached before registration' => [false];
        yield 'cached before registration' => [true];
    }
}
