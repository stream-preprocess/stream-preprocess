<?php

declare(strict_types=1);

namespace StreamPreprocess\PhpParserBridge;

use Closure;
use LogicException;
use PhpParser\Node;
use PhpParser\NodeTraverser;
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

    /**
     * @return list<Node\Stmt>
     */
    public function nodes(): array
    {
        if ($this->nodes === null) {
            $parser = (new ParserFactory())->createForHostVersion();
            $originalNodes = array_values($parser->parse(($this->source)()) ?? []);
            $tokens = array_values($parser->getTokens());
            $nodes = [];
            foreach ((new NodeTraverser(new CloningVisitor()))->traverse($originalNodes) as $node) {
                if (!$node instanceof Node\Stmt) {
                    throw new LogicException('Expected a statement node.');
                }
                $nodes[] = $node;
            }
            $this->originalNodes = $originalNodes;
            $this->originalTokens = $tokens;
            $this->nodes = $nodes;
        }

        return $this->nodes;
    }

    public function markDirty(): void
    {
        $this->dirty = true;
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
}
