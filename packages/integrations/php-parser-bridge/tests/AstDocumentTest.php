<?php

declare(strict_types=1);

namespace StreamPreprocess\PhpParserBridge;

use PhpParser\Error;
use PhpParser\Node;
use PhpParser\Node\Stmt\Class_;
use PhpParser\Node\Stmt\Nop;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitorAbstract;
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
        $this->assertFalse($document->isParsed());
        $first = $document->nodes()[0];
        $this->assertTrue($document->isParsed());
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

    public function testReplaceNodesMarksDirtyAndRendersWithoutPriorParse(): void
    {
        $calls = 0;
        $document = new AstDocument(static function () use (&$calls): string {
            ++$calls;

            return '<?php class Original {}';
        });

        $document->replaceNodes([new Class_('Replaced')]);

        $this->assertSame(0, $calls);
        $this->assertTrue($document->isParsed());
        $this->assertTrue($document->isDirty());
        $this->assertStringContainsString('class Replaced', $document->render());

        $document->markClean();
        $this->assertFalse($document->isDirty());
    }

    public function testTraverseHandlesNoOpReadOnlyAndTopLevelMutation(): void
    {
        $document = new AstDocument(static fn (): string => "<?php\nfinal class First {}\nclass Second {}\n");

        // No visitors: does not parse or mark dirty.
        $document->traverse();
        $this->assertFalse($document->isParsed());
        $this->assertFalse($document->isDirty());

        // Read-only visitor: parses without marking dirty.
        $seen = [];
        $document->traverse(new class($seen) extends NodeVisitorAbstract {
            /**
             * @param list<string> $seen
             */
            public function __construct(
                private array &$seen,
            ) {
            }

            public function enterNode(Node $node): null
            {
                if ($node instanceof Class_ && $node->name !== null) {
                    $this->seen[] = $node->name->toString();
                }

                return null;
            }
        });
        $this->assertTrue($document->isParsed());
        $this->assertFalse($document->isDirty());
        $this->assertSame(['First', 'Second'], $seen);

        // Top-level removal marks dirty automatically.
        $document->traverse(new class() extends NodeVisitorAbstract {
            public function leaveNode(Node $node): ?int
            {
                if ($node instanceof Class_ && $node->name?->toString() === 'First') {
                    return NodeTraverser::REMOVE_NODE;
                }

                return null;
            }
        });
        $this->assertTrue($document->isDirty());
        $rendered = $document->render();
        $this->assertStringNotContainsString('First', $rendered);
        $this->assertStringContainsString('class Second', $rendered);

        // Replacement with a non-empty statement list also marks dirty.
        $document->markClean();
        $document->traverse(new class() extends NodeVisitorAbstract {
            public function leaveNode(Node $node): ?Node
            {
                if ($node instanceof Class_) {
                    return new Nop();
                }

                return null;
            }
        });
        $this->assertTrue($document->isDirty());
    }
}
