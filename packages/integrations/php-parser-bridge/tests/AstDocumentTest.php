<?php

declare(strict_types=1);

namespace StreamPreprocess\PhpParserBridge;

use LogicException;
use PhpParser\Error;
use PhpParser\Node;
use PhpParser\Node\Identifier;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt\Class_;
use PhpParser\Node\Stmt\InlineHTML;
use PhpParser\Node\Stmt\Nop;
use PhpParser\NodeVisitor;
use PhpParser\NodeVisitorAbstract;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use function array_keys;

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

    public function testReplaceNodesMarksDirtyNormalizesListAndRendersInlineHtmlCleanly(): void
    {
        $calls = 0;
        $document = new AstDocument(static function () use (&$calls): string {
            ++$calls;

            return '<?php class Original {}';
        });

        // Non-list keys are normalized to a 0-indexed list; InlineHTML renders cleanly via prettyPrintFile().
        $document->replaceNodes([
            2 => new InlineHTML('hello'),
            5 => new Class_('Replaced'),
        ]);

        $this->assertSame(0, $calls);
        $this->assertTrue($document->isParsed());
        $this->assertTrue($document->isDirty());
        $this->assertSame([0, 1], array_keys($document->nodes()));
        $this->assertSame("hello<?php \nclass Replaced\n{\n}", $document->render());

        // Replacing with an empty list renders a valid empty PHP file cleanly.
        $document->replaceNodes([]);
        $this->assertSame("<?php\n\n", $document->render());

        $document->markClean();
        $this->assertFalse($document->isDirty());
    }

    public function testTraverseHandlesNoOpReadOnlyNestedNamespaceRemovalAndNonStmtRejection(): void
    {
        $document = new AstDocument(static fn (): string => "<?php\nnamespace Foo;\nfinal class First {}\nclass Second {}\n");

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

        // Nested removal inside a Namespace_ automatically marks dirty.
        $document->traverse(new class() extends NodeVisitorAbstract {
            public function leaveNode(Node $node): ?int
            {
                if ($node instanceof Class_ && $node->name?->toString() === 'First') {
                    return NodeVisitor::REMOVE_NODE;
                }

                return null;
            }
        });
        $this->assertTrue($document->isDirty());
        $rendered = $document->render();
        $this->assertSame("<?php\nnamespace Foo;\nclass Second {}\n", $rendered);

        // NodeVisitor::REPLACE_WITH_NULL marks dirty automatically.
        $typed = new AstDocument(static fn (): string => "<?php\nfunction f(): int { return 1; }\n");
        $typed->traverse(new class() extends NodeVisitorAbstract {
            public function leaveNode(Node $node): ?int
            {
                if ($node instanceof Identifier && $node->toString() === 'int') {
                    return NodeVisitor::REPLACE_WITH_NULL;
                }

                return null;
            }
        });
        $this->assertTrue($typed->isDirty());
        $this->assertSame("<?php\nfunction f() { return 1; }\n", $typed->render());

        // Replacement with a node inside a Namespace_ also marks dirty.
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
        $this->assertStringNotContainsString('Second', $document->render());

        // Returning modified lists from beforeTraverse / afterTraverse marks dirty automatically.
        $document->markClean();
        $document->traverse(new class() extends NodeVisitorAbstract {
            public function beforeTraverse(array $nodes): array
            {
                return [new Nop(), ...$nodes];
            }
        });
        $this->assertTrue($document->isDirty());

        $document->markClean();
        $document->traverse(new class() extends NodeVisitorAbstract {
            public function afterTraverse(array $nodes): array
            {
                return [...$nodes, new Nop()];
            }
        });
        $this->assertTrue($document->isDirty());

        // Returning a non-Stmt node from afterTraverse is rejected with LogicException.
        $this->expectException(LogicException::class);
        $document->traverse(new class() extends NodeVisitorAbstract {
            public function afterTraverse(array $nodes): array
            {
                return [new String_('not a statement')];
            }
        });
    }
}
