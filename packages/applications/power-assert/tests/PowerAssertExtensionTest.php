<?php

declare(strict_types=1);

namespace StreamPreprocess\PowerAssert;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use PHPUnit\Runner\Extension\Facade;
use PHPUnit\Runner\Extension\ParameterCollection;
use PHPUnit\TextUI\Configuration\Builder;
use StreamPreprocess\PhpParserBridge\AstBridge;
use StreamPreprocess\PhpParserBridge\AstDocument;
use StreamPreprocess\PhpParserBridge\AstMiddleware;
use StreamPreprocess\PhpParserBridge\AstTransformer;
use StreamPreprocess\Pipeline\Pipe;
use StreamPreprocess\PowerAssert\Internal\PowerAssertVisitor;
use StreamPreprocess\PowerAssert\PHPUnit\PowerAssertExtension;
use function file_get_contents;
use function file_put_contents;
use function rename;
use function sys_get_temp_dir;
use function tempnam;
use function unlink;

#[CoversClass(PowerAssertExtension::class)]
#[UsesClass(PowerAssertTransformer::class)]
#[UsesClass(PowerAssertVisitor::class)]
#[UsesClass(DiagramFormatter::class)]
#[UsesClass(AstBridge::class)]
#[UsesClass(AstDocument::class)]
#[UsesClass(AstMiddleware::class)]
#[UsesClass(AstTransformer::class)]
#[RunTestsInSeparateProcesses]
final class PowerAssertExtensionTest extends TestCase
{
    protected function tearDown(): void
    {
        Pipe::reset();
    }

    public function testBootstrapDefaultsToTestPhpSuffixAndSupportsCustomSuffix(): void
    {
        $tmpTest = tempnam(sys_get_temp_dir(), 'pa-ext-');
        $tmpOther = tempnam(sys_get_temp_dir(), 'pa-ext-other-');
        $this->assertNotFalse($tmpTest);
        $this->assertNotFalse($tmpOther);
        $testFile = $tmpTest . 'Test.php';
        $otherFile = $tmpOther . '.php';
        $this->assertTrue(rename($tmpTest, $testFile));
        $this->assertTrue(rename($tmpOther, $otherFile));

        $source = '<?php final class X { public function f(): void { $this->assert($a === $b); } }';
        $this->assertNotFalse(file_put_contents($testFile, $source));
        $this->assertNotFalse(file_put_contents($otherFile, $source));

        $configuration = (new Builder())->build([]);
        $facade = new Facade();
        $extension = new PowerAssertExtension();

        try {
            $extension->bootstrap($configuration, $facade, ParameterCollection::fromArray([]));
            $transformedTest = file_get_contents($testFile);
            $untouchedOther = file_get_contents($otherFile);

            $this->assertNotFalse($transformedTest);
            $this->assertStringContainsString('@\compact(', $transformedTest);
            $this->assertSame($source, $untouchedOther);

            Pipe::reset();
            $extension->bootstrap($configuration, $facade, ParameterCollection::fromArray([
                'suffix' => $otherFile,
            ]));
            $transformedOther = file_get_contents($otherFile);
            $this->assertNotFalse($transformedOther);
            $this->assertStringContainsString('@\compact(', $transformedOther);
        } finally {
            Pipe::reset();
            unlink($testFile);
            unlink($otherFile);
        }
    }
}
