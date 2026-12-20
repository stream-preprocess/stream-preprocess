<?php

declare(strict_types=1);

namespace StreamPreprocess\PhpParserBridge;

use Closure;
use LogicException;
use PhpParser\Node;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor;
use PhpParser\NodeVisitor\CloningVisitor;
use PhpParser\ParserFactory;
use PhpParser\PrettyPrinter\Standard;
use PhpParser\Token;
use function array_values;
use function is_array;

final class AstDocument
{
    public const ATTRIBUTE = 'stream-preprocess.php-parser-bridge.ast';

    /** @var (Closure(): string)|null */
    private ?Closure $source;

    /** @var list<Node\Stmt>|null */
    private ?array $nodes = null;

    /** @var list<Node\Stmt> */
    private array $originalNodes = [];

    /** @var list<Token> */
    private array $originalTokens = [];

    private bool $dirty = false;

    /**
     * @param Closure(): string $source
     */
    public function __construct(
        Closure $source,
    ) {
        $this->source = $source;
    }

    public function isParsed(): bool
    {
        return $this->nodes !== null;
    }

    /**
     * @return list<Node\Stmt>
     */
    public function nodes(): array
    {
        if ($this->nodes === null) {
            $source = $this->source;
            if ($source === null) {
                throw new LogicException('AST source is no longer available.');
            }
            $parser = (new ParserFactory())->createForHostVersion();
            $originalNodes = array_values($parser->parse($source()) ?? []);
            $tokens = array_values($parser->getTokens());
            $nodes = self::assertStatementList((new NodeTraverser(new CloningVisitor()))->traverse($originalNodes));
            $this->originalNodes = $originalNodes;
            $this->originalTokens = $tokens;
            $this->nodes = $nodes;
            $this->source = null;
        }

        return $this->nodes;
    }

    /**
     * Replaces the top-level statement list and marks the document dirty.
     *
     * @param array<Node\Stmt> $nodes
     */
    public function replaceNodes(array $nodes): void
    {
        $this->nodes = self::assertStatementList($nodes);
        $this->source = null;
        $this->dirty = true;
    }

    /**
     * Traverses the document's statements with the given visitors and updates
     * the top-level statement list with the traversal result.
     *
     * Automatically marks the document dirty when any visitor signals a structural
     * mutation (such as returning a different replacement node, a node list,
     * {@see NodeVisitor::REMOVE_NODE}, or {@see NodeVisitor::REPLACE_WITH_NULL},
     * including inside nested namespaces or blocks).
     * Visitors that mutate node properties in place must still call {@see markDirty()}.
     */
    public function traverse(NodeVisitor ...$visitors): void
    {
        if ($visitors === []) {
            return;
        }
        $current = $this->nodes();
        $wrapped = [];
        foreach ($visitors as $visitor) {
            $wrapped[] = new class($visitor, $this) implements NodeVisitor {
                public function __construct(
                    private readonly NodeVisitor $inner,
                    private readonly AstDocument $document,
                ) {
                }

                public function beforeTraverse(array $nodes): ?array
                {
                    $result = $this->inner->beforeTraverse($nodes);
                    if ($result !== null && $result !== $nodes) {
                        $this->document->markDirty();
                    }

                    return $result;
                }

                public function enterNode(Node $node): int|Node|array|null
                {
                    $result = $this->inner->enterNode($node);
                    if (($result instanceof Node && $result !== $node) || is_array($result) || $result === NodeVisitor::REMOVE_NODE || $result === NodeVisitor::REPLACE_WITH_NULL) {
                        $this->document->markDirty();
                    }

                    return $result;
                }

                public function leaveNode(Node $node): int|Node|array|null
                {
                    $result = $this->inner->leaveNode($node);
                    if (($result instanceof Node && $result !== $node) || is_array($result) || $result === NodeVisitor::REMOVE_NODE || $result === NodeVisitor::REPLACE_WITH_NULL) {
                        $this->document->markDirty();
                    }

                    return $result;
                }

                public function afterTraverse(array $nodes): ?array
                {
                    $result = $this->inner->afterTraverse($nodes);
                    if ($result !== null && $result !== $nodes) {
                        $this->document->markDirty();
                    }

                    return $result;
                }
            };
        }

        $next = self::assertStatementList((new NodeTraverser(...$wrapped))->traverse($current));
        $this->nodes = $next;
    }

    public function markDirty(): void
    {
        $this->dirty = true;
    }

    public function markClean(): void
    {
        $this->dirty = false;
    }

    public function isDirty(): bool
    {
        return $this->dirty;
    }

    public function render(): string
    {
        $nodes = $this->nodes();
        $printer = new Standard();
        if ($this->originalTokens === []) {
            return $printer->prettyPrintFile($nodes);
        }

        return $printer->printFormatPreserving($nodes, $this->originalNodes, $this->originalTokens);
    }

    /**
     * @param array<mixed> $nodes
     * @return list<Node\Stmt>
     */
    private static function assertStatementList(array $nodes): array
    {
        $statements = [];
        foreach ($nodes as $node) {
            if (!$node instanceof Node\Stmt) {
                throw new LogicException('Expected a statement node.');
            }
            $statements[] = $node;
        }

        return $statements;
    }
}
