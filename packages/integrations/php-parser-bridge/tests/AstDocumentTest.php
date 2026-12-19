<?php

declare(strict_types=1);

namespace StreamPreprocess\PhpParserBridge;

use PhpParser\Error;
use PhpParser\Node\Stmt\Class_;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(AstDocument::class)]
final class AstDocumentTest extends TestCase
{
    public function testParsingIsLazyAndNodesAreShared(): void
    {
        $calls = new class() {
            public int $count = 0;
        };
        $document = new AstDocument(static function () use ($calls): string {
            ++$calls->count;

            return '<?php final class Example {}';
        });
        $this->assertSame(0, $calls->count);
        $first = $document->nodes()[0];
        $this->assertInstanceOf(Class_::class, $first);
        $this->assertSame($first, $document->nodes()[0]);
        $this->assertSame(1, $calls->count);
        $this->assertFalse($document->isDirty());
    }

    public function testRenderingPreservesUnchangedFormatting(): void
    {
        $document = new AstDocument(static fn (): string => "<?php\n// kept\nfinal class Example {  public function value( ) { return 1; } }\n");
        $class = $document->nodes()[0];
        $this->assertInstanceOf(Class_::class, $class);
        $class->flags &= ~Class_::MODIFIER_FINAL;
        $document->markDirty();
        $this->assertTrue($document->isDirty());
        $this->assertSame("<?php\n// kept\nclass Example {  public function value( ) { return 1; } }\n", $document->render());
    }

    public function testParseFailureDoesNotCacheFailedParse(): void
    {
        $calls = new class() {
            public int $count = 0;
        };
        $document = new AstDocument(static function () use ($calls): string {
            ++$calls->count;

            return $calls->count === 1 ? '<?php class {' : '<?php class Example {}';
        });
        try {
            $document->nodes();
            self::fail('Invalid PHP must raise a parser error.');
        } catch (Error) {
            $this->assertSame(1, $calls->count);
        }
        $this->assertInstanceOf(Class_::class, $document->nodes()[0]);
        $this->assertSame(2, $calls->count);
    }
}
