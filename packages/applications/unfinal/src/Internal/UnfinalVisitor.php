<?php

declare(strict_types=1);

namespace StreamPreprocess\Unfinal\Internal;

use PhpParser\Node;
use PhpParser\NodeVisitorAbstract;
use StreamPreprocess\PhpParserBridge\AstDocument;

/** @internal */
final class UnfinalVisitor extends NodeVisitorAbstract
{
    public function __construct(
        private readonly AstDocument $document,
    ) {
    }

    public function enterNode(Node $node): null
    {
        if (($node instanceof Node\Stmt\Class_ || $node instanceof Node\Stmt\ClassMethod || $node instanceof Node\Stmt\ClassConst || $node instanceof Node\Stmt\Property) && ($node->flags & Node\Stmt\Class_::MODIFIER_FINAL) !== 0) {
            $node->flags &= ~Node\Stmt\Class_::MODIFIER_FINAL;
            $this->document->markDirty();
        }

        return null;
    }
}
