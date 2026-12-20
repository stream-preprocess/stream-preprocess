<?php

declare(strict_types=1);

namespace StreamPreprocess\PowerAssert;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use StreamPreprocess\PhpParserBridge\AstBridge;
use StreamPreprocess\PhpParserBridge\AstDocument;
use StreamPreprocess\PhpParserBridge\AstMiddleware;
use StreamPreprocess\PhpParserBridge\AstTransformer;
use StreamPreprocess\Pipeline\HandlerInterface;
use StreamPreprocess\Pipeline\Pattern;
use StreamPreprocess\Pipeline\Pipeline;
use StreamPreprocess\Pipeline\Priority;
use StreamPreprocess\Pipeline\Runner\AutoloaderRunner;
use StreamPreprocess\Pipeline\StreamRequest;
use StreamPreprocess\Pipeline\StreamResponse;
use StreamPreprocess\PowerAssert\Internal\PowerAssertVisitor;
use Throwable;
use function array_diff;
use function class_exists;
use function fclose;
use function file_put_contents;
use function fopen;
use function fwrite;
use function implode;
use function is_dir;
use function mkdir;
use function rewind;
use function rmdir;
use function scandir;
use function stream_get_contents;
use function sys_get_temp_dir;
use function uniqid;
use function unlink;

#[CoversClass(PowerAssertTransformer::class)]
#[CoversClass(PowerAssertVisitor::class)]
#[CoversClass(PowerAssertTrait::class)]
#[UsesClass(DiagramFormatter::class)]
#[UsesClass(AstBridge::class)]
#[UsesClass(AstDocument::class)]
#[UsesClass(AstMiddleware::class)]
#[UsesClass(AstTransformer::class)]
final class PowerAssertTransformerTest extends TestCase
{
    use PowerAssertTrait;

    public function testTransformsAssertCallIntoExpectedInlineCaptureAndCompactForm(): void
    {
        $source = <<<'PHP'
<?php
final class SampleTest
{
    public function run(): void
    {
        $this->assert($foo === $bar->buz, 'message');
    }
}
PHP;

        $transformed = $this->transformSource($source);

        $this->assertStringContainsString(
            '$this->assert($foo === ${"\x00result"}[0] = $bar->buz, \'message\', @\compact(\'foo\', \'bar\', "\x00result"),',
            $transformed,
        );
    }

    public function testResolvesNamedArgumentsAndSkipsCapturedOrUnknownNamedArguments(): void
    {
        $source = <<<'PHP'
<?php
final class NamedArgsTest
{
    public function run(): void
    {
        $this->assert(message: 'msg', condition: $a === $b);
        $this->assert($a === $b, captured: []);
    }
}
PHP;

        $transformed = $this->transformSource($source);

        $this->assertStringContainsString(
            '$this->assert($a === $b, \'msg\', @\compact(\'a\', \'b\'),',
            $transformed,
        );
        $this->assertStringContainsString('$this->assert($a === $b, captured: []);', $transformed);
    }

    public function testLeavesResponseUnchangedWithoutSharedAstDocument(): void
    {
        $stream = fopen('php://temp', 'w+');
        $this->assertNotFalse($stream);
        fwrite($stream, '<?php $this->assert($a === $b);');
        rewind($stream);

        try {
            $response = StreamResponse::fromResource($stream);
            $this->assertSame($response, (new PowerAssertTransformer())->transform($response));
        } finally {
            fclose($stream);
        }
    }

    public function testLeavesUnrelatedCallsAndAlreadyExpandedCallsUntouched(): void
    {
        $source = <<<'PHP'
<?php
final class SampleTest
{
    public function run(): void
    {
        $other->assert($a === $b);
        $this->assertTrue($a === $b);
        $this->assert($a === $b, 'msg', compact('a', 'b'));
    }
}
PHP;

        $transformed = $this->transformSource($source);

        $this->assertSame($source, $transformed);
    }

    public function testPowerAssertWithoutPreprocessingBehavesAsStandardAssert(): void
    {
        $this->assert(true);

        try {
            $this->assert(false, 'plain failure');
            self::fail('Expected assertion failure.');
        } catch (Throwable $error) {
            $this->assertSame('plain failure', $error->getMessage());
        }
    }

    public function testEndToEndAutoloadedTestRendersPowerAssertDiagramOnFailure(): void
    {
        $baseDir = sys_get_temp_dir() . '/power-assert-e2e-' . uniqid('', true);
        $srcDir = $baseDir . '/src';
        $cacheDir = $baseDir . '/cache';
        $this->assertTrue(mkdir($srcDir, 0777, true));
        $this->assertTrue(mkdir($cacheDir, 0777, true));

        $className = 'StreamPreprocess\\PowerAssert\\GeneratedPowerAssertSubject';
        $sourceFile = $srcDir . '/GeneratedPowerAssertSubject.php';
        $this->assertNotFalse(file_put_contents($sourceFile, <<<'PHP'
<?php

declare(strict_types=1);

namespace StreamPreprocess\PowerAssert;

use stdClass;

final class GeneratedPowerAssertSubject
{
    use PowerAssertTrait;

    public function checkPass(): void
    {
        $foo = 'same';
        $bar = new stdClass();
        $bar->buz = 'same';
        $this->assert($foo === $bar->buz, 'should pass');
    }

    public function checkFail(): void
    {
        $foo = 'hello';
        $bar = new stdClass();
        $bar->buz = 'world';
        $this->assert($foo === $bar->buz, 'message');
    }

    public function checkShortCircuitFail(): void
    {
        $flag = false;
        $this->assert($flag && $this->mustNotBeCalled());
    }

    private function mustNotBeCalled(): bool
    {
        throw new \RuntimeException('Right-hand side must not be evaluated.');
    }

    public function checkArrayAndFuncCallFail(): void
    {
        $ary = [1, 2, 3];
        $two = 2;
        $this->assert(count($ary) === $two);
    }

    public function checkByRefArgumentAndUndefinedCompactPass(): void
    {
        $obj = new stdClass();
        $obj->ary = [3, 1, 2];
        $nested = new stdClass();
        $nested->inner = $obj;
        $this->assert(sort($obj->ary));
        $this->assert(sort($nested->inner->ary));
        $this->assert($obj->ary[0] === 1);
        $this->assert(($missing ?? 'ok') === 'ok');
        $this->assert(!isset($undef));
    }

    public function checkTernaryFail(): void
    {
        $flag = false;
        $b = new stdClass();
        $b->y = 'right';
        $this->assert(($flag ? $this->mustNotBeCalled() : $b->y) === 'left');
    }
}
PHP));

        $pipeline = AstBridge::register(new Pipeline());
        $pipeline->transform(new PowerAssertTransformer(), Priority::Instrument, Pattern::ext('php'));

        $runner = new AutoloaderRunner(
            $pipeline,
            static fn (string $class): ?string => $class === $className ? $sourceFile : null,
            $cacheDir,
        );

        $runner->register();
        try {
            $this->assertTrue(class_exists($className));
            $subject = new $className();
            $this->assertIsObject($subject);

            $this->invokeMethod($subject, 'checkPass');

            try {
                $this->invokeMethod($subject, 'checkFail');
                self::fail('Expected assertion failure for checkFail.');
            } catch (Throwable $error) {
                $expected = implode("\n", [
                    'message',
                    '',
                    'assert($foo === $bar->buz)',
                    '       |    |   |     |',
                    '       |    |   |     "world"',
                    '       |    |   stdClass{buz:"world"}',
                    '       |    false',
                    '       "hello"',
                ]);
                $this->assertSame($expected, $error->getMessage());
            }

            try {
                $this->invokeMethod($subject, 'checkShortCircuitFail');
                self::fail('Expected assertion failure for checkShortCircuitFail.');
            } catch (Throwable $error) {
                $this->assertStringContainsString('assert($flag && $this->mustNotBeCalled())', $error->getMessage());
                $this->assertStringContainsString('false', $error->getMessage());
            }

            try {
                $this->invokeMethod($subject, 'checkArrayAndFuncCallFail');
                self::fail('Expected assertion failure for checkArrayAndFuncCallFail.');
            } catch (Throwable $error) {
                $this->assertStringContainsString('assert(count($ary) === $two)', $error->getMessage());
                $this->assertStringContainsString('[1,2,3]', $error->getMessage());
                $this->assertStringContainsString('3', $error->getMessage());
                $this->assertStringContainsString('2', $error->getMessage());
            }

            // By-reference arguments (sort($obj->ary)) and undefined vars in ??/isset must pass without warnings or fatal errors.
            $this->invokeMethod($subject, 'checkByRefArgumentAndUndefinedCompactPass');

            try {
                $this->invokeMethod($subject, 'checkTernaryFail');
                self::fail('Expected assertion failure for checkTernaryFail.');
            } catch (Throwable $error) {
                $this->assertStringContainsString('"right"', $error->getMessage());
                $this->assertStringContainsString('stdClass{y:"right"}', $error->getMessage());
            }
        } finally {
            $runner->unregister();
            $this->removeDirectory($baseDir);
        }
    }

    private function invokeMethod(object $subject, string $method): void
    {
        $callback = [$subject, $method];
        $this->assertIsCallable($callback);
        $callback();
    }

    private function transformSource(string $source): string
    {
        $stream = fopen('php://temp', 'w+');
        $this->assertNotFalse($stream);
        fwrite($stream, $source);
        rewind($stream);

        $pipeline = AstBridge::register(new Pipeline());
        $pipeline->transform(new PowerAssertTransformer(), Priority::Instrument, Pattern::ext('php'));

        $loader = new class($stream) implements HandlerInterface {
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

        $response = $pipeline->process(new StreamRequest('/app/SampleTest.php'), $loader);
        $out = $response->getStream();
        try {
            $contents = stream_get_contents($out);
            $this->assertNotFalse($contents);

            return $contents;
        } finally {
            if ($out !== $stream) {
                fclose($out);
            }
            fclose($stream);
        }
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
