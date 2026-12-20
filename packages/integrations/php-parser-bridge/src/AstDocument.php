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

final class AstDocument
{
    public const ATTRIBUTE = 'stream-preprocess.php-parser-bridge.ast';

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
        private readonly Closure $source,
    ) {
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
            $parser = (new ParserFactory())->createForHostVersion();
            $originalNodes = array_values($parser->parse(($this->source)()) ?? []);
            $tokens = array_values($parser->getTokens());
            $nodes = self::assertStatementList((new NodeTraverser(new CloningVisitor()))->traverse($originalNodes));
            $this->originalNodes = $originalNodes;
            $this->originalTokens = $tokens;
            $this->nodes = $nodes;
        }

        return $this->nodes;
    }

    /**
     * Replaces the top-level statement list and marks the document dirty.
     *
     * @param list<Node\Stmt> $nodes
     */
    public function replaceNodes(array $nodes): void
    {
        $this->nodes = $nodes;
        $this->dirty = true;
    }

    /**
     * Traverses the document's statements with the given visitors and updates
     * the top-level statement list with the traversal result.
     *
     * Marks the document dirty automatically if the top-level statement list
     * structure changes; visitors that mutate nodes in place must still call
     * {@see markDirty()}.
     */
    public function traverse(NodeVisitor ...$visitors): void
    {
        if ($visitors === []) {
            return;
        }
        $current = $this->nodes();
        $next = self::assertStatementList((new NodeTraverser(...$visitors))->traverse($current));
        $this->nodes = $next;
        if ($next !== $current) {
            $this->dirty = true;
        }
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

        return (new Standard())->printFormatPreserving($nodes, $this->originalNodes, $this->originalTokens);
    }

    /**
     * @param array<Node> $nodes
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
